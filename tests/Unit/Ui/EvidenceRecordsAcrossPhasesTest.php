<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-G-03`, GOING FORWARD ACROSS PHASES 02–06 — THE RESIDUAL THE PHASE-2.5 RATCHET LEFT OPEN.
 * =================================================================================================
 *
 * The requirement is that **"0 findings" is evidenced, not attested**: an evidence directory that
 * vouches for a set of surfaces must carry a machine-readable `measurements.json` recording them.
 *
 * `EvidenceDirectoriesRecordWhatTheyVouchForTest` enforces that for Phase 2.5's evidence tree, and
 * its default root is **deliberately** `phase-2.5/evidence` — the disposition
 * (`docs/development/phase-2.5/PHASE-2.5-G-03-EVIDENCE-RECORD-DISPOSITION-2026-12-03.md` §5) is
 * explicit that widening that default would redefine that ratchet's declared subject silently. So
 * the other phases' evidence trees were measured and ENUMERATED there, but **not ratcheted**: the
 * disposition's own `Next action (2)` says so in terms — *"the directories enumerated in its §5 are
 * exempted historically but are NOT ratcheted going forward … nothing stops the 30th. That is
 * engineering, needs no owner decision, and belongs to whoever owns those phases' evidence."*
 *
 * THIS FILE IS THAT RATCHET, FOR THE FIVE ROOTS THE PHASE-2.5 ONE DELIBERATELY DOES NOT COVER:
 * `phase-2`, `phase-3`, `phase-4`, `phase-5`, `phase-6`. It is a SEPARATE file for the same reason
 * the disposition keeps the default root narrow — so neither ratchet's declared subject moves when
 * the other changes.
 *
 * WHAT IT CLAIMS, AND WHAT IT DOES NOT. It does not assert the historical directories are
 * acceptable; their disposition is the phase's, and the renders behind them are gone (re-running
 * would describe different pages, which is exactly why Phase 2.5's own record was left alone rather
 * than overwritten). It asserts only that the record-less set in these five roots is **exactly the
 * historical one measured 2026-12-09**, so a directory added from here on cannot join it silently —
 * which is the one part engineering can guarantee, and the whole of the open residual.
 *
 * BOTH DIRECTIONS, because a grandfather list nobody prunes is how an exemption outlives its reason:
 *   - a NEW record-less or under-recording directory in any of the five roots fails
 *     (test_no_new_directory_across_phases_02_to_06_lacks_a_record);
 *   - a declared one that has since GAINED a record fails too, and must be removed from the list
 *     (test_every_declared_directory_across_phases_still_lacks_a_record).
 *
 * The reader is the same instrument the Phase-2.5 ratchet uses —
 * `tests/Support/bin/census-evidence-record-completeness.php`, driven once per root with `--root`,
 * the argument the disposition records being added for exactly this measurement.
 */
final class EvidenceRecordsAcrossPhasesTest extends TestCase
{
    /**
     * Per phase-evidence root, the directories that hold captures and carry NO machine-readable
     * `measurements.json`, measured 2026-12-09 at this head. All are `noRecord`; none under-records
     * (the four under-recorders are all in the Phase-2.5 tree the sibling ratchet owns). The renders
     * behind them are gone, so the record cannot be produced after the fact — they are grandfathered
     * by NAME, and a 31st cannot join quietly.
     *
     * @var array<string, list<string>>
     */
    private const HISTORICAL_NO_RECORD = [
        'docs/development/phase-2/evidence' => [
            'f184',
            'p2-03-1',
            'p2-05-3',
            'p2-05-4',
            'p2-05-5',
            'p2-05-6',
            'p2-05-7',
            'p2-06-11',
            'p2-06-12',
        ],
        'docs/development/phase-3/evidence' => [
            'gap104-site-content-2026-11-26',
            'm1-storefront-baseline-2026-11-12',
            'm2b-stylique-2026-11-12',
            'm2c-techzonix-2026-11-12',
            'm2e-all-stores-2026-11-12',
            'm7-platform-2026-11-15',
            'p03-a03-product-checkout-shots-2026-12-01',
            'p03-a03-themes-product-checkout-2026-12-01',
            'p03-b02-theme-editor-shell',
            'storefront-baseline-2026-11-12',
            'storefront-baseline-2026-11-12b',
        ],
        'docs/development/phase-4/evidence' => [
            'journey-2026-12-01',
        ],
        'docs/development/phase-5/evidence' => [
            'p05-16-four-combinations-2026-11-26',
            'p5-11-stat-hint-2026-11-17',
            'p5-r8-four-combinations-2026-11-24',
        ],
        'docs/development/phase-6/evidence' => [
            'd25-p0516-shared-chrome-2026-11-30',
            'gap-179-superadmin-ux',
            'gap-179-superadmin-ux-slice-2',
            'gap-179-superadmin-ux-slice-3',
            'nav-004-operator-navigation',
            'ops001-rails-contrast-2026-12-05',
        ],
    ];

    /** The total this test vouches for, so the premise fails if the corpus collapses. */
    private const HISTORICAL_TOTAL = 30;

    /**
     * Run the completeness census against one root and decode it.
     *
     * @return array{total:int, complete:array<string,mixed>, under:array<string,mixed>, noRecord:array<string,mixed>, unreadable:array<string,mixed>}
     */
    private function census(string $root): array
    {
        $script = base_path('tests/Support/bin/census-evidence-record-completeness.php');

        $this->assertFileExists($script);

        $raw = shell_exec(
            'php ' . escapeshellarg($script) . ' --root ' . escapeshellarg(base_path($root)) . ' --json'
        );
        $decoded = json_decode((string) $raw, true);

        $this->assertIsArray($decoded, 'The census returned no JSON for ' . $root
            . ', so every assertion against it would be vacuous.');

        return $decoded + ['total' => 0, 'complete' => [], 'under' => [], 'noRecord' => [], 'unreadable' => []];
    }

    /**
     * THE PREMISE. Each assertion below compares against a list read out of a shell command, and a
     * census that found nothing would satisfy the "no new offenders" direction perfectly. So assert
     * the universe was actually read before trusting any verdict.
     */
    #[Test]
    public function test_premise_the_census_still_reads_every_phase_evidence_tree(): void
    {
        $seen = 0;

        foreach (self::HISTORICAL_NO_RECORD as $root => $declared) {
            $census = $this->census($root);
            $seen += (int) $census['total'];

            $this->assertGreaterThanOrEqual(
                count($declared),
                (int) $census['total'],
                $root . ' now reports ' . $census['total'] . ' capture-holding directories, fewer '
                . 'than the ' . count($declared) . ' this test was measured against. Either '
                . 'directories were removed or the reader stopped recognising them — and in the '
                . 'second case this ratchet is guarding nothing.'
            );

            $this->assertSame([], array_keys($census['unreadable']),
                'A record shape the census cannot read under ' . $root . ' is a finding about the '
                . 'CENSUS, not the directory: it would be counted as zero and read as under-'
                . 'recording. Add the shape to the reader rather than letting it skew this ratchet.');
        }

        $this->assertGreaterThanOrEqual(self::HISTORICAL_TOTAL, $seen,
            'Across the five phase roots the census saw ' . $seen . ' capture-holding directories, '
            . 'below the ' . self::HISTORICAL_TOTAL . ' measured 2026-12-09; the corpus has '
            . 'collapsed and this file would pass having read almost nothing.');
    }

    /**
     * FORWARD DIRECTION — a NEW offender fails. A directory added to any of these five phase trees
     * that holds captures but records none of them (or fewer than it vouches for) is the P2.5-G-03
     * defect: "0 findings" attested rather than evidenced.
     */
    #[Test]
    public function test_no_new_directory_across_phases_02_to_06_lacks_a_record(): void
    {
        $newNone = [];
        $newUnder = [];

        foreach (self::HISTORICAL_NO_RECORD as $root => $declared) {
            $census = $this->census($root);

            foreach (array_diff(array_keys($census['noRecord']), $declared) as $dir) {
                $newNone[] = $root . '/' . $dir;
            }

            // No root currently has an under-recorder; any that appears is a new offender outright.
            foreach (array_keys($census['under']) as $dir) {
                $newUnder[] = $root . '/' . $dir;
            }
        }

        sort($newNone);
        sort($newUnder);

        $this->assertSame([], $newNone, implode("\n", array_merge(
            ['An evidence directory in a Phase 02–06 tree holds captures and no machine-readable '
                . 'measurements.json, so its findings can only be ATTESTED. Write the record in the '
                . 'same run as the captures. If the captures come from tooling that cannot write one '
                . '(e.g. the Flutter repo\'s harness), add the directory to HISTORICAL_NO_RECORD '
                . 'with that reason — never leave it silent:'],
            $newNone
        )));

        $this->assertSame([], $newUnder, implode("\n", array_merge(
            ['An evidence directory in a Phase 02–06 tree vouches for more surfaces than its own '
                . 'measurements.json records. Re-run its harness UNFILTERED rather than declaring it '
                . '— a filtered re-run is what caused the original P2.5-G-03 defect:'],
            $newUnder
        )));
    }

    /**
     * REVERSE DIRECTION — a declared directory that has since GAINED a record (good) must be pruned
     * from HISTORICAL_NO_RECORD, or a grandfather list outlives its reason.
     */
    #[Test]
    public function test_every_declared_directory_across_phases_still_lacks_a_record(): void
    {
        $fixed = [];

        foreach (self::HISTORICAL_NO_RECORD as $root => $declared) {
            $census = $this->census($root);
            $stillMissing = array_keys($census['noRecord']);

            foreach (array_diff($declared, $stillMissing) as $dir) {
                $fixed[] = $root . '/' . $dir;
            }
        }

        sort($fixed);

        $this->assertSame([], $fixed,
            'These directories are declared as having no record and now have one (or were removed). '
            . 'Delete them from HISTORICAL_NO_RECORD in the same change — a declaration nobody prunes '
            . 'is how an exemption outlives its reason: ' . implode(', ', $fixed));
    }

    /**
     * THE LIST IS INTERNALLY CONSISTENT: its own total matches HISTORICAL_TOTAL, so the premise's
     * collapse floor cannot quietly drift away from the enumerated set it is meant to guard.
     */
    #[Test]
    public function test_the_declared_total_matches_the_enumerated_set(): void
    {
        $counted = array_sum(array_map('count', self::HISTORICAL_NO_RECORD));

        $this->assertSame(self::HISTORICAL_TOTAL, $counted,
            'HISTORICAL_NO_RECORD enumerates ' . $counted . ' directories but HISTORICAL_TOTAL says '
            . self::HISTORICAL_TOTAL . '. Keep the two in step so the premise floor guards the real '
            . 'set.');
    }
}
