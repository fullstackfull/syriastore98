#!/usr/bin/env python3
"""
GAP-392, THE RETRO-VALIDATION LIMB -- the mutation group for the report-only sweep.

The sweep's whole value is its number, and a broken detector reports a reassuring zero. So every
row here is a revert of something this change added, and each is named for the sentence it is
evidence for. A mutation that SURVIVES means the test that should have caught it is decoration.

THE READ-ONLY HANDLE -- "this instrument writes nothing", enforced rather than promised

  1. THE VERB WHITELIST OPENED     -- `update` added to PERMITTED_VERBS. The one control between the
     instrument and a write it was not authorised to make.
  2. THE STACKED STATEMENT         -- the second-statement refusal removed, so `SELECT 1; DELETE ...`
     rides in behind a permitted verb.
  3. THE LEADING COMMENT           -- comment normalisation removed, so `/* SELECT */ UPDATE ...`
     begins with the letters of a permitted verb and is an UPDATE.
  4. THE FILE WRITE                -- the INTO OUTFILE refusal removed. A SELECT by verb that writes.
  5. THE PRAGMA ARGUMENT           -- the setting-form refusal removed, so `PRAGMA query_only = 0`
     UNDOES the driver latch through the guard that is supposed to protect it.
  6. THE PRAGMA NAME WHITELIST     -- removed, so every settable pragma is admitted.
  7. THE EXPLAIN NARROWING         -- `guardExplain` no longer called, so `EXPLAIN ANALYZE UPDATE`
     -- which EXECUTES on servers that support it -- is admitted.
  8. THE DRIVER LATCH              -- the SQLite latch not applied. The statement guard then becomes
     the ONLY control, and a caller reflecting past it can write. This is the mutation that tells
     advisory apart from enforced.

THE DETECTOR -- the sweep is correct about what it finds, in both directions

  9. THE UNDECIDABLE FOLDED IN     -- a value PCRE gave up on counted as markup. The owner's markup
     figure then carries rows nothing measured.
 10. THE UNDECIDABLE SHAPE         -- an undecidable value labelled "not a handler finding", i.e.
     filed in the bucket that reads as reassuring.
 11. THE REPEATER UNWRAP           -- `checkRepeater`'s `'contains an entry that '` prefix no longer
     stripped, so every finding inside JSON is counted `other` and the markup figure is short by it.
 12. THE CONCATENATED IDENTIFIER    -- `sweepCorpus()`'s table-name check removed. It is the one
     place this sweep builds SQL by concatenation, and CLAUDE.md §1 records a census keyed on
     `'literal' . $var` missing fourteen of fifteen dynamic raw-SQL sites after a live cross-tenant
     injection had been found among them. THIS ROW REPLACED ONE THAT WAS NOT A REVERT AT ALL: it
     used to remove a `try`/`catch` round `validate()`, written for an over-ceiling value -- and
     the mutation reported SURVIVED because `checkValue()` returns a byte-count reason several
     steps before `canonicalise()` throws, so the catch never ran on any input. The catch has been
     deleted rather than the row re-pointed at it: a control no test can drive is not a control.
 13. THE SHAPE ORDER               -- round 0 attributed to shape 1. Every pre-existing handler then
     reads as a GAP-392 finding, which is a number against a shape nothing measured.
 14. THE SHAPE DERIVATION          -- round 1 reported as shape 2. The two shapes the owner's row
     records stop being told apart while the total stays identical.
 15. THE SWALLOWED THROWABLE       -- a row that cannot be judged dropped silently. The sweep then
     reports a SMALLER number for the wrong reason, which is the direction that matters.
 16. THE REACH DEFAULT             -- a setting no raw-print site names reported as printed on the
     storefront. Over-reporting reach is how a report turns into noise the owner cannot act on.

THE REPORT -- a person can act on it, and it does not read as more than it is

 17. THE FINDINGS DENOMINATOR      -- "printing N of M" reduced to a bare list, i.e. a sample
     presented as a total. Four completeness claims in this project have failed exactly this way.
 18. THE UNCLASSIFIED SECTION      -- printed only when non-empty, so its absence reads as a clean
     bill of health.

FOUR OF THESE SURVIVED THE FIRST BATTERY AND ALL FOUR WERE REAL, which is what the harness is for.
Three were test gaps and are closed by the cases named in each row below: a refusal asserted without
its REASON (3), a control no case reached because an earlier one always fired first (6), and a
report section whose heading nothing asserted (18). The fourth (12) was a defect in the MUTATION --
it caught a parent class of the exception it meant to stop catching, so it reverted nothing and
reported SURVIVED. A survivor is a finding about the evidence, never a reason to delete the row.

THE CLAIM THE LIMB CORRECTS

 19. THE HANDOFF                   -- the replacement wording removed from the sweep's own docblock.
     The disposition the sentence belongs in is the `J43` disposition-`M` lane's file, not this
     one's: the edit was made here, reverted on the integrator's instruction, and handed over. So
     what this lane can prove is that the handoff is still written down -- a handoff nobody can
     find is a handoff that does not happen.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

HANDLE = 'tests/Support/Security/ReadOnlyPdoConnection.php'
SWEEP = 'tests/Support/Security/ThemeSettingRetroSweep.php'
TEST = 'tests/Unit/Security/ThemeSettingRetroSweepTest.php'

REFUSES = 'test_the_read_only_handle_refuses_every_write'
COMMENTED = 'test_a_write_hidden_behind_a_comment_is_refused_naming_that_write'
LATCHED = 'test_the_driver_is_latched_so_even_a_reflection_bypass_cannot_write'
UNDECIDABLE = 'test_a_value_the_engine_cannot_judge_is_reported_as_undecidable_not_as_clean'
KNOWN_BAD = 'test_a_known_bad_stored_value_is_reported_with_the_rule_that_refuses_it'
IDENTIFIER = 'test_the_sweeps_one_concatenated_identifier_is_checked_before_it_is_used'
SHAPE = 'test_a_handler_finding_is_attributed_to_the_shape_that_explains_it'
HOSTILE = 'test_the_sweep_reports_a_row_it_could_not_judge_instead_of_dropping_it'
REACH = 'test_a_setting_no_raw_print_site_names_is_not_claimed_to_be_reachable'
RENDER = 'test_the_rendered_report_states_counts_blind_spots_and_what_it_could_not_classify'
HANDOFF = 'test_the_time_bound_this_limb_establishes_is_recorded_with_its_handoff'

MUTATIONS = [
    Mutation(
        name='1. the verb whitelist admits UPDATE',
        path=HANDLE,
        old="public const PERMITTED_VERBS = ['select', 'show', 'explain', 'pragma', 'describe', 'desc'];",
        new="public const PERMITTED_VERBS = ['select', 'show', 'explain', 'pragma', 'describe', 'desc', 'update'];",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='2. the stacked-statement refusal removed',
        path=HANDLE,
        old="""        if (preg_match('/;\\s*\\S/', self::withoutStringLiterals($normalised))) {""",
        new="""        if (false && preg_match('/;\\s*\\S/', self::withoutStringLiterals($normalised))) {""",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='3. leading SQL comments no longer stripped before the verb is read',
        path=HANDLE,
        old="        $normalised = self::withoutLeadingComments($sql);",
        new="        $normalised = $sql;",
        test_file=TEST,
        # RE-POINTED TWICE, and the second time was still the harness doing its job. The filter
        # first named the write-statement provider, which refuses these inputs anyway -- under
        # "it begins with no SQL verb at all" -- so the mutation reported SURVIVED. The new
        # provider asserts the refusal NAMES the hidden verb, which is the only assertion that
        # can tell normalisation from a string that happens not to start with a letter; but a
        # mutation is only as good as the filter it runs, and pointing it at the old test again
        # would have reported a second false survival against a gap that was already closed.
        filter=COMMENTED,
    ),
    Mutation(
        name='4. the SELECT ... INTO OUTFILE refusal removed',
        path=HANDLE,
        old="""        if (preg_match('/\\binto\\s+(?:outfile|dumpfile)\\b/i', self::withoutStringLiterals($normalised))) {""",
        new="""        if (false && preg_match('/\\binto\\s+(?:outfile|dumpfile)\\b/i', self::withoutStringLiterals($normalised))) {""",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='5. a PRAGMA may carry a setting argument again (PRAGMA query_only = 0 undoes the latch)',
        path=HANDLE,
        old="""        if ($argument !== '') {
            throw new \\RuntimeException(self::VIOLATION
                . "`PRAGMA {$name}` was given an argument (`{$argument}`), which SETS it rather than "
                . 'reading it -- and `PRAGMA query_only = 0` would undo the driver latch');
        }""",
        new="""        if (false) {
            throw new \\RuntimeException(self::VIOLATION . 'unreachable');
        }""",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='6. the read-only pragma NAME whitelist removed',
        path=HANDLE,
        old="        if (! in_array($name, self::READ_ONLY_PRAGMAS, true)) {",
        new="        if (false) {",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='7. EXPLAIN no longer narrowed to what is itself a read',
        path=HANDLE,
        old="""        if (in_array($verb, ['explain', 'describe', 'desc'], true)) {
            self::guardExplain($normalised, $verb, $depth);
        }""",
        new="""        if (false) {
            self::guardExplain($normalised, $verb, $depth);
        }""",
        test_file=TEST,
        filter=REFUSES,
    ),
    Mutation(
        name='8. the DRIVER latch is not applied, so the statement guard is the only control',
        path=HANDLE,
        old="            $this->pdo->exec('PRAGMA query_only = 1');",
        new="            $this->pdo->exec('SELECT 1');",
        test_file=TEST,
        filter=LATCHED,
    ),
    Mutation(
        name='9. a value the engine gave up on is counted as markup',
        path=SWEEP,
        old="""        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::KIND_UNDECIDABLE;
        }""",
        new="""        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::KIND_MARKUP;
        }""",
        test_file=TEST,
        filter=UNDECIDABLE,
    ),
    Mutation(
        name='10. an undecidable value is filed under "not a handler finding"',
        path=SWEEP,
        old="""        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::SHAPE_UNDECIDABLE;
        }""",
        new="""        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::SHAPE_NOT_A_HANDLER;
        }""",
        test_file=TEST,
        filter=UNDECIDABLE,
    ),
    Mutation(
        name="11. the repeater's wrapped reason is no longer unwrapped, so JSON findings count `other`",
        path=SWEEP,
        old="""        $inner = str_starts_with($reason, self::REPEATER_PREFIX)
            ? substr($reason, strlen(self::REPEATER_PREFIX))
            : $reason;

        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::KIND_UNDECIDABLE;
        }""",
        new="""        $inner = $reason;

        if ($inner === ThemeSettingValidator::ENGINE_GAVE_UP) {
            return self::KIND_UNDECIDABLE;
        }""",
        test_file=TEST,
        filter=KNOWN_BAD,
    ),
    Mutation(
        # REPLACED, not re-pointed. See item 12 of the header: the row this one stands in for
        # mutated a `try`/`catch` that no input reached, so it could only ever report SURVIVED.
        # It was re-pointed once (from `\LogicException`, which InvalidArgumentException EXTENDS,
        # to `\DomainException`, which does not catch it) and survived again -- which is when the
        # catch itself turned out to be the problem rather than the mutation.
        name='12. the one concatenated identifier in the sweep is no longer checked',
        path=SWEEP,
        old="        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {",
        new="        if (false) {",
        test_file=TEST,
        filter=IDENTIFIER,
    ),
    Mutation(
        name='13. a pre-GAP-392 handler is attributed to shape 1',
        path=SWEEP,
        old="""        if ($round0 === 1) {
            return self::SHAPE_PRE_EXISTING;
        }""",
        new="""        if ($round0 === 1) {
            return self::SHAPE_SEPARATOR;
        }""",
        test_file=TEST,
        filter=SHAPE,
    ),
    Mutation(
        name='14. shape 1 is reported as shape 2, so the two stop being told apart',
        path=SWEEP,
        old="""        if ($round1 === 1) {
            return self::SHAPE_SEPARATOR;
        }""",
        new="""        if ($round1 === 1) {
            return self::SHAPE_TAG_INTERNALS;
        }""",
        test_file=TEST,
        filter=SHAPE,
    ),
    Mutation(
        name='15. a row that cannot be judged is dropped silently',
        path=SWEEP,
        old="""                $report['errors'][] = sprintf('row %s could not be judged: %s',
                    isset($id) ? (string) $id : '(id unreadable)', $e->getMessage());""",
        new="""                $report['rows'] = $report['rows'];""",
        test_file=TEST,
        filter=HOSTILE,
    ),
    Mutation(
        name='16. a setting no raw-print site names is reported as printed on the storefront',
        path=SWEEP,
        old="        return self::REACH_NOT_FOUND;\n    }",
        new="        return self::REACH_STOREFRONT_NAMED;\n    }",
        test_file=TEST,
        filter=REACH,
    ),
    Mutation(
        name='17. the findings section drops its denominator (a sample presented as a total)',
        path=SWEEP,
        old="""        $out[] = sprintf('FINDINGS -- printing %d of %d', min($findingLimit, count($findings)), count($findings));""",
        new="""        $out[] = 'FINDINGS';""",
        test_file=TEST,
        filter=RENDER,
    ),
    Mutation(
        name='18. the unclassified section is printed only when it is non-empty',
        path=SWEEP,
        old="""        if ($errors === []) {
            $out[] = '  (no row raised while being judged)';
        } else {""",
        new="""        if ($errors === []) {
            array_pop($out);
        } elseif (true) {""",
        test_file=TEST,
        filter=RENDER,
    ),
    Mutation(
        # RE-POINTED AT THIS LANE'S OWN FILE. It used to mutate
        # `UnescapedOutputCensusTest::DISPOSITIONS`, which this branch no longer edits -- that
        # census belongs to the J43 disposition-M lane and the edit was handed over instead.
        name="19. the sweep's docblock loses the replacement wording it is handing over",
        path=SWEEP,
        old=" *     refused at the writer for writes made since the validator landed",
        new=" *     (the replacement wording)",
        test_file=TEST,
        filter=HANDOFF,
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
