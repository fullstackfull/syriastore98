<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * `P2.5-G-03`, THE LAST OPEN HALF — EVERY EVIDENCE TREE IN THE REPOSITORY IS COVERED BY A RATCHET.
 * =================================================================================================
 *
 * The requirement is that **"0 findings" is evidenced, not attested**: a directory that vouches for
 * a set of surfaces must carry the machine-readable `measurements.json` the run wrote beside them.
 *
 * Two ratchets enforce it going forward, each over its own declared subject:
 *
 *   - `EvidenceDirectoriesRecordWhatTheyVouchForTest` — `docs/development/phase-2.5/evidence`;
 *   - `EvidenceRecordsAcrossPhasesTest`              — the `phase-2`…`phase-6` evidence trees.
 *
 * BOTH LISTS ARE HAND-MAINTAINED, AND THAT IS THE RESIDUAL THIS FILE CLOSES. The disposition
 * (`docs/development/phase-2.5/PHASE-2.5-G-03-EVIDENCE-RECORD-DISPOSITION-2026-12-03.md` §5) said
 * of the second population *"nothing stops the 30th"*, and the cross-phase ratchet stopped the 30th
 * — for five named roots. Nothing was ever asked of the roots NOT on either list, and nothing
 * notices when a new tree appears: the set of ratcheted roots is itself unguarded, which is one
 * level further out than the hole the ratchets close, and exactly the shape `CLAUDE.md` records as
 * *"a census that hunts for something dangerous is always short by the one nobody thought of"*.
 *
 * WHAT ASKING FOUND, measured 2026-12-13 over every evidence tree git tracks. There are **ten**, of
 * which the two ratchets cover six. Of the other four:
 *
 *     docs/design-system/evidence       14 directories hold captures, NONE has a record
 *     docs/development/evidence          0  (Markdown classification write-ups only)
 *     docs/development/phase-1/evidence  0  (MySQL roster reports and logs only)
 *     evidence                           0  (HTML/JSON/log harness output, no captures)
 *
 * So the uncovered population is one tree of **14** record-less directories that no document had
 * enumerated and no test had declared — the design-system waves of 2026-11-04…11-06, whose renders
 * are as gone as the phase trees' and whose records therefore cannot be produced after the fact
 * either (re-running today would describe different pages, which is why no historical record in
 * this project is ever overwritten). They are grandfathered BY NAME below, in both directions, and
 * a fifteenth cannot join them quietly.
 *
 * ONE OF THE FOURTEEN IS NOT EMPTY-HANDED AND THE READER IS TOLD SO RATHER THAN LEFT TO INFER IT.
 * `typography-2026-11-04` carries `before-matrix.json` and `after-matrix.json` — a machine-readable
 * record under a different NAME. The census counts `measurements.json` because that is what the
 * requirement says, so that directory reads as record-less here; it is the same distinction the
 * disposition drew for the ten phase directories holding some other `.json`, and the same
 * conclusion: worth a reader's attention, not a reason to change what the requirement asks for.
 *
 * THE THREE CAPTURE-FREE TREES ARE DECLARED TOO, not skipped. A tree holding no captures satisfies
 * the requirement vacuously, so leaving it undeclared would mean the day it starts holding captures
 * nothing asks the question of it — the vacuous-pass shape this project reddens elsewhere.
 *
 * THE ROOT SET IS DISCOVERED, NOT LISTED. `git ls-files` is the allowlist: it is derived from what
 * the repository actually tracks, so it cannot go stale as directories are added, and it excludes
 * `vendor/` and `node_modules/` without a denylist of trees to forget. Nothing is filtered out of
 * it — not even `packages/`, which holds no evidence tree today; if a vendored one ever appears,
 * this test fires and a human declares it rather than a silent exclusion deciding for them.
 */
final class EveryEvidenceTreeIsRatchetedTest extends TestCase
{
    /** The tree this file ratchets: covered by neither sibling, measured 2026-12-13. */
    private const DESIGN_SYSTEM_ROOT = 'docs/design-system/evidence';

    /**
     * Every directory under `docs/design-system/evidence` that holds captures and carries no
     * machine-readable `measurements.json`, measured 2026-12-13. All fourteen are `noRecord`; none
     * under-records. The renders behind them are gone, so the record cannot be written after the
     * fact — they are grandfathered by name, and a fifteenth cannot join quietly.
     *
     * `design-j-2026-11-05` is deliberately ABSENT: it holds a README and no captures, so it
     * vouches for nothing and the census does not count it.
     *
     * @var list<string>
     */
    private const DESIGN_SYSTEM_NO_RECORD = [
        'design-b-2026-11-04',
        'design-c-2026-11-04',
        'design-d-2026-11-04',
        'design-e-2026-11-05',
        'design-f-2026-11-05',
        'design-g-2026-11-05',
        'design-i-2026-11-05',
        'design-k-2026-11-05',
        'focus-2026-11-06',
        'typography-2026-11-04',
        'wave-22-2026-11-05',
        'wave-28-2026-11-05',
        'wave-29-2026-11-06',
        'wave-30-2026-11-06',
    ];

    /**
     * Evidence trees that hold NO capture-bearing directory at all, measured 2026-12-13, and so
     * satisfy the requirement vacuously. They are declared rather than skipped: the day one starts
     * holding captures, the question has to be asked of it.
     *
     * @var list<string>
     */
    private const CAPTURE_FREE_TREES = [
        'docs/development/evidence',
        'docs/development/phase-1/evidence',
        'evidence',
        // The customer app's API reading notes, imported with the template: text only.
        'mobile/white-label/docs/integration/evidence',
    ];

    /** The Phase-2.5 tree, which the census takes as its DEFAULT root and the sibling ratchet owns. */
    private const PHASE_25_ROOT = 'docs/development/phase-2.5/evidence';

    /**
     * Run the completeness census and decode it. `$root` null means the script's own default, which
     * is how the Phase-2.5 ratchet drives it.
     *
     * @return array{total:int, complete:array<string,mixed>, under:array<string,mixed>, noRecord:array<string,mixed>, unreadable:array<string,mixed>}
     */
    private function census(?string $root): array
    {
        $script = base_path('tests/Support/bin/census-evidence-record-completeness.php');

        $this->assertFileExists($script);

        $command = 'php ' . escapeshellarg($script) . ' --json';

        if ($root !== null) {
            $command .= ' --root ' . escapeshellarg(base_path($root));
        }

        $decoded = json_decode((string) shell_exec($command), true);

        $this->assertIsArray($decoded, 'The census returned no JSON for ' . ($root ?? 'its default root')
            . ', so every assertion against it would be vacuous.');

        return $decoded + ['total' => 0, 'complete' => [], 'under' => [], 'noRecord' => [], 'unreadable' => []];
    }

    /**
     * Every evidence tree the repository TRACKS, discovered rather than listed.
     *
     * @return list<string> repository-relative roots, e.g. `docs/design-system/evidence`
     */
    private function trackedEvidenceRoots(): array
    {
        $raw = shell_exec('cd ' . escapeshellarg(base_path()) . ' && git ls-files 2>/dev/null');
        $paths = preg_split('/\R/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $this->assertGreaterThan(1000, count($paths), 'git ls-files returned ' . count($paths)
            . ' tracked paths. Every assertion about which evidence trees exist would then be made '
            . 'against an empty universe, which passes for the wrong reason.');

        $roots = [];

        foreach ($paths as $path) {
            if (preg_match('#^(.*?(?:^|/)evidence)/#', $path, $m) === 1) {
                $roots[$m[1]] = true;
            }
        }

        $roots = array_keys($roots);
        sort($roots);

        return $roots;
    }

    /**
     * THE PREMISE. Each assertion below compares against a list read out of a shell command, and a
     * census that found nothing would satisfy the "no new offender" direction perfectly.
     */
    #[Test]
    public function test_premise_the_census_still_reads_the_design_system_tree(): void
    {
        $census = $this->census(self::DESIGN_SYSTEM_ROOT);

        $this->assertGreaterThanOrEqual(
            count(self::DESIGN_SYSTEM_NO_RECORD),
            (int) $census['total'],
            self::DESIGN_SYSTEM_ROOT . ' now reports ' . $census['total'] . ' capture-holding '
            . 'directories, fewer than the ' . count(self::DESIGN_SYSTEM_NO_RECORD) . ' measured on '
            . '2026-12-13. Either directories were removed or the reader has stopped recognising '
            . 'them, and in the second case this file is guarding nothing.'
        );

        $this->assertSame([], array_keys($census['unreadable']),
            'A record shape the census cannot read is a finding about the CENSUS, not the '
            . 'directory: it is counted as zero, so the directory reads as record-less. Add the '
            . 'shape to the reader rather than letting it skew this ratchet.');
    }

    /**
     * FORWARD DIRECTION — a NEW offender in the design-system tree fails. A directory that holds
     * captures and records none of them is the `P2.5-G-03` defect: "0 findings" attested rather
     * than evidenced.
     */
    #[Test]
    public function test_no_new_directory_in_the_design_system_tree_lacks_a_record(): void
    {
        $census = $this->census(self::DESIGN_SYSTEM_ROOT);

        $newNone = array_values(array_diff(
            array_keys($census['noRecord']),
            self::DESIGN_SYSTEM_NO_RECORD
        ));
        $newUnder = array_keys($census['under']);

        sort($newNone);
        sort($newUnder);

        $this->assertSame([], $newNone, implode("\n", array_merge(
            ['A directory under ' . self::DESIGN_SYSTEM_ROOT . ' holds captures and no '
                . 'machine-readable measurements.json, so its findings can only be ATTESTED. Write '
                . 'the record in the same run that takes the captures. If the harness genuinely '
                . 'cannot write one, add the directory to DESIGN_SYSTEM_NO_RECORD with that reason '
                . '— never leave it silent:'],
            $newNone
        )));

        $this->assertSame([], $newUnder, implode("\n", array_merge(
            ['A directory under ' . self::DESIGN_SYSTEM_ROOT . ' vouches for more surfaces than its '
                . 'own measurements.json records. Re-run its harness UNFILTERED rather than '
                . 'declaring it — a filtered re-run is what caused the original P2.5-G-03 defect:'],
            $newUnder
        )));
    }

    /**
     * REVERSE DIRECTION — a declared directory that has since GAINED a record must be pruned, or a
     * grandfather list outlives its reason.
     */
    #[Test]
    public function test_every_declared_design_system_directory_still_lacks_a_record(): void
    {
        $census = $this->census(self::DESIGN_SYSTEM_ROOT);

        $fixed = array_values(array_diff(
            self::DESIGN_SYSTEM_NO_RECORD,
            array_keys($census['noRecord'])
        ));

        sort($fixed);

        $this->assertSame([], $fixed,
            'These directories are declared as having no record and now have one (or were removed). '
            . 'Delete them from DESIGN_SYSTEM_NO_RECORD in the same change — a declaration nobody '
            . 'prunes is how an exemption outlives its reason: ' . implode(', ', $fixed));
    }

    /**
     * THE VACUOUS PASSES ARE DECLARED, SO THEY CANNOT STOP BEING VACUOUS IN SILENCE. A tree with no
     * captures satisfies the requirement by holding nothing to evidence; the day it holds something,
     * this fires and the tree gets ratcheted rather than grandfathered.
     */
    #[Test]
    public function test_the_trees_declared_as_capture_free_still_hold_no_captures(): void
    {
        $nowHoldingCaptures = [];

        foreach (self::CAPTURE_FREE_TREES as $root) {
            $census = $this->census($root);

            if ((int) $census['total'] !== 0) {
                $nowHoldingCaptures[] = $root . ' (' . $census['total'] . ' capture-holding '
                    . 'directories, ' . count($census['noRecord']) . ' of them with no record)';
            }
        }

        $this->assertSame([], $nowHoldingCaptures, implode("\n", array_merge(
            ['An evidence tree declared as holding NO captures now holds some, so the requirement is '
                . 'no longer satisfied vacuously there and nothing is asking the question of it. '
                . 'Give the tree a ratchet of its own — or, if the new captures carry their own '
                . 'measurements.json, say so here and keep the tree declared:'],
            $nowHoldingCaptures
        )));
    }

    /**
     * THE RESIDUAL ITSELF: no evidence tree in the repository is covered by nothing.
     *
     * Every tracked `evidence` root must be accounted for — by one of the two sibling ratchets, by
     * this file's design-system list, or by this file's capture-free declaration. A new tree is a
     * RED TEST naming itself, which is the whole of what was missing: `docs/design-system/evidence`
     * sat uncovered for five weeks and no instrument in the project could say so.
     */
    #[Test]
    public function test_every_evidence_tree_in_the_repository_is_covered_by_a_ratchet(): void
    {
        /*
         * The cross-phase ratchet's roots are READ from it rather than copied, so the two files
         * cannot disagree: a root added or removed there changes what this test considers covered,
         * with no second list to update. `CLAUDE.md`'s rule — a duplicated figure is only safe if
         * something checks it — applied to a list of roots.
         */
        $acrossPhases = new ReflectionClass(EvidenceRecordsAcrossPhasesTest::class);
        $phaseRoots = array_keys($acrossPhases->getConstant('HISTORICAL_NO_RECORD') ?: []);

        $this->assertNotEmpty($phaseRoots, 'EvidenceRecordsAcrossPhasesTest::HISTORICAL_NO_RECORD '
            . 'reads as empty, so this test would consider no phase tree covered and the sibling '
            . 'ratchet would be asserting nothing either.');

        $covered = array_merge(
            [self::PHASE_25_ROOT, self::DESIGN_SYSTEM_ROOT],
            $phaseRoots,
            self::CAPTURE_FREE_TREES
        );

        $uncovered = array_values(array_diff($this->trackedEvidenceRoots(), $covered));
        sort($uncovered);

        $this->assertSame([], $uncovered, implode("\n", array_merge(
            ['An evidence tree is tracked that no ratchet covers, so nothing asks whether its '
                . 'directories evidence their findings or merely attest them (P2.5-G-03). Either '
                . 'declare it here — in CAPTURE_FREE_TREES if it holds no captures — or give it a '
                . 'ratchet. Do not delete this assertion: the tree it found had been uncovered for '
                . 'five weeks:'],
            $uncovered
        )));
    }

    /**
     * THE PHASE-2.5 ROOT REALLY IS WHAT THE SIBLING RATCHET DRIVES. That ratchet runs the census
     * with no `--root`, so the claim "the Phase-2.5 tree is covered" rests on the census's DEFAULT
     * being that tree — which is a line in a shell script nothing was checking. Proved by comparing
     * the default run against an explicit one rather than by quoting the path twice.
     */
    #[Test]
    public function test_the_census_default_root_is_the_tree_the_phase_25_ratchet_claims(): void
    {
        $explicit = $this->census(self::PHASE_25_ROOT);

        $this->assertGreaterThan(0, (int) $explicit['total'], self::PHASE_25_ROOT . ' reads as '
            . 'holding no capture directories, so comparing the default run against it would '
            . 'compare two empty answers.');

        $this->assertSame($explicit, $this->census(null),
            'The census\'s default root is no longer ' . self::PHASE_25_ROOT . '. '
            . 'EvidenceDirectoriesRecordWhatTheyVouchForTest drives it with no --root, so it is now '
            . 'ratcheting a different tree than every document says it does — and this file would '
            . 'be counting the Phase-2.5 tree as covered when it is not.');
    }
}
