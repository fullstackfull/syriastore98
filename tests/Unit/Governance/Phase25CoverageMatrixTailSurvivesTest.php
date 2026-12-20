<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * THE PHASE 2.5 COVERAGE MATRIX HAD A GATE NOBODY COULD SATISFY WITHOUT DELETING SOMEBODY'S WORK.
 * =================================================================================================
 *
 * Measured on `4148a4b97` by lane `gap-doors` and independently by the integrator:
 * `python3 docs/development/phase-2.5/tools/build-coverage-matrix.py --check` exited **1**, and the
 * staleness was not a drifted row. `build()`'s text was a byte-exact PREFIX of the file on disk --
 * the file was the generated document plus a **29-line hand-written tail**, *"Inherited from Phase
 * 02 — the un-deferred partials, carried forward BY NAME (`P02-XC-07`, `P02-B4`)"*, appended
 * 2026-12-13. So both obvious moves were wrong: REGENERATING deleted a section whose stated purpose
 * is to stop a false closure claim, and LEAVING `--check` RED left a control nobody can satisfy,
 * which is the same as no control.
 *
 * **AND MEASURING IT IS ITS OWN TRAP:** `$?` after `python3 … --check | tail` is TAIL's status, so
 * the first reading of the exit code was 0. The pipeline hid a red gate. Measure it without one.
 *
 * -------------------------------------------------------------------------------------------
 *  WHAT THIS PINS, AND WHY EACH HALF IS HERE
 * -------------------------------------------------------------------------------------------
 *
 * The repair gives the generator a `SENTINEL` marker, emitted as the last thing `build()` produces:
 * a write re-emits the generated part and carries everything after the marker over byte-for-byte,
 * and `--check` compares only up to and including the marker. The arrangement is now EXPLICIT --
 * before this, the 29 lines survived only because nobody had run the generator since they landed.
 *
 * A TEST THAT ONLY ASSERTED `--check` EXITS 0 WOULD PASS IF THE COMPARISON WERE DELETED OUTRIGHT,
 * so every case below is paired with its opposite:
 *
 *   * a hand tail survives a regeneration BYTE-FOR-BYTE, and the generated body is still rewritten;
 *   * the MIGRATION limb carries over the tail of a file written before the marker existed -- the
 *     limb without which the very first write after the repair would have deleted those 29 lines;
 *   * `--check` is RED on a drifted GENERATED row and GREEN on an edit below the marker. Both, or
 *     the gate is either useless or unsatisfiable, which is the pair of failures being repaired;
 *   * the REFUSAL leaves the bytes alone. This one is here because the first draft of the repair
 *     DESTROYED the document it was guarding: `open(OUT, 'w').write(recompose(...))` evaluates
 *     `open()` first, so the file was truncated to 0 bytes and only then did `recompose()` refuse.
 *     The refusal printed, the exit code was 1, and the matrix was empty. `write_matrix()` exists
 *     to make that order testable rather than merely correct today.
 *
 * **THE REAL DOCUMENT IS NEVER WRITTEN BY THIS TEST.** Each case points the module's `OUT` at a
 * temporary file. A test that regenerated the matrix to check it could regenerate would leave the
 * repository dirty on a killed run, and would also be the only consumer that ever needs the
 * generator to have side effects.
 *
 * NOT `Phase03CoverageMatrixIsGeneratedTest`: that is Phase 03's different generator, with no
 * hand-maintained tail and no marker.
 */
final class Phase25CoverageMatrixTailSurvivesTest extends TestCase
{
    private const TOOL = 'docs/development/phase-2.5/tools/build-coverage-matrix.py';

    private const MATRIX = 'docs/development/phase-2.5/PHASE-2.5-COVERAGE-MATRIX.md';

    private const SENTINEL = '<!-- SS-MATRIX: GENERATED ABOVE / HAND-MAINTAINED BELOW -->';

    /** A tail nothing in the generator could produce, so finding it proves it was CARRIED. */
    private const TAIL = "## Hand-written, and it must survive\n\nA sentence the generator cannot emit: ZX-CARRIED-TAIL-9f31.\n";

    /** Computed, not `base_path()`: a plain TestCase boots no container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Drive the generator's own functions against a fixture `OUT`.
     *
     * The driver is written to a temp directory at run time rather than committed under
     * `tests/Support/bin/`, because that directory is walked by `audit-harness-anchors.py` and a
     * non-harness script there has to be DECLARED unreadable in
     * `MutationHarnessAnchorsResolveTest` — a real cost for a six-line helper.
     *
     * @return array{0:int,1:string,2:string} exit code, stdout+stderr, the fixture's bytes after
     */
    private function drive(string $scenario, string $fixtureContents): array
    {
        $dir = sys_get_temp_dir() . '/ss-matrix-tail-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0o700, true), 'premise: the fixture directory was created.');

        $out = $dir . '/matrix.md';
        $driver = $dir . '/drive.py';

        try {
            if ($fixtureContents !== '') {
                file_put_contents($out, $fixtureContents);
            }

            file_put_contents($driver, <<<'PY'
                import importlib.util, os, sys
                tool, out, scenario = sys.argv[1], sys.argv[2], sys.argv[3]
                spec = importlib.util.spec_from_file_location('matrixtool', tool)
                m = importlib.util.module_from_spec(spec)
                spec.loader.exec_module(m)
                m.OUT = out
                text, _, _ = m.build()
                disk = open(out, encoding='utf-8').read() if os.path.exists(out) else None

                if scenario == 'generated':
                    sys.stdout.write(text)
                elif scenario == 'write':
                    m.write_matrix(text, disk)
                elif scenario == 'stale':
                    here = m.generated_section(disk) if disk is not None else None
                    print('STALE' if here != m.generated_section(text) else 'CURRENT')
                else:
                    sys.exit('unknown scenario ' + scenario)
                PY);

            $command = sprintf(
                'cd %s && python3 %s %s %s %s 2>&1',
                escapeshellarg($this->root()),
                escapeshellarg($driver),
                escapeshellarg($this->root() . '/' . self::TOOL),
                escapeshellarg($out),
                escapeshellarg($scenario)
            );

            $output = [];
            $exit = 0;
            exec($command, $output, $exit);

            return [$exit, implode("\n", $output), is_file($out) ? (string) file_get_contents($out) : ''];
        } finally {
            foreach (glob($dir . '/*') ?: [] as $entry) {
                if (is_dir($entry)) {
                    foreach (glob($entry . '/*') ?: [] as $nested) { unlink($nested); }
                    rmdir($entry);

                    continue;
                }
                unlink($entry);
            }
            rmdir($dir);
        }
    }

    /** The text `build()` produces now, with the marker, fetched once per case that needs it. */
    private function generated(): string
    {
        [$exit, $text] = $this->drive('generated', '');

        $this->assertSame(0, $exit, "premise: the generator did not run.\n" . $text);
        $this->assertStringContainsString(self::SENTINEL, $text,
            'premise: `build()` no longer emits the marker, so there is no boundary to preserve '
            . 'and every case below would be measuring a document with no hand-maintained half.');

        return $text;
    }

    // =============================================================================================

    /**
     * THE PREMISE, AND IT IS THE ONE THE WHOLE REPAIR RESTS ON: the committed matrix carries the
     * marker and the section the marker exists to protect.
     */
    #[Test]
    public function test_premise_the_committed_matrix_carries_the_marker_and_the_inherited_section(): void
    {
        $matrix = (string) file_get_contents($this->root() . '/' . self::MATRIX);

        $this->assertStringContainsString(self::SENTINEL, $matrix,
            'the committed matrix has lost its generated/hand-maintained marker. Re-run the '
            . 'generator once to install it; do not delete this assertion.');
        $this->assertStringContainsString('## Inherited from Phase 02', $matrix,
            'the hand-maintained section this marker exists to protect is GONE from the matrix. It '
            . 'carries the un-deferred Phase 02 partials by name so closure cannot be claimed on '
            . 'them — restore it from git rather than relaxing this test.');

        $tail = substr($matrix, strpos($matrix, self::SENTINEL) + strlen(self::SENTINEL));

        $this->assertStringContainsString('## Inherited from Phase 02', $tail,
            'the inherited section is ABOVE the marker, where a regeneration overwrites it. '
            . 'Everything hand-maintained belongs below.');
    }

    /** A hand tail survives a regeneration byte-for-byte, and the generated body is still rewritten. */
    #[Test]
    public function test_a_hand_written_tail_survives_a_regeneration_byte_for_byte(): void
    {
        $generated = $this->generated();

        /* A fixture whose GENERATED half is stale — one row's state altered — so this case also
           proves the body really is re-emitted rather than the file left alone. */
        $stale = str_replace('**REDESIGNED AND VERIFIED**', '**PREMIUM VERIFIED**', $generated);
        $this->assertNotSame($generated, $stale, 'premise: the fixture was not made stale.');

        [$exit, $said, $after] = $this->drive('write', $stale . "\n" . self::TAIL);

        $this->assertSame(0, $exit, "the generator refused to write a file carrying its marker.\n" . $said);
        $this->assertStringEndsWith(self::TAIL, $after,
            'the hand-maintained tail did not survive the regeneration. That is the defect this '
            . 'whole arrangement exists to prevent: a 29-line control was one `python3` away from '
            . 'being deleted.');
        $this->assertSame($generated, substr($after, 0, strlen($generated)),
            'the generated half was NOT rewritten, so preserving the tail has cost the generator '
            . 'its job. Both halves, or neither is worth anything.');
    }

    /**
     * THE MIGRATION LIMB. A file written BEFORE the marker existed keeps its tail on the first
     * write — without this, the repair's own first run would have deleted the 29 lines.
     */
    #[Test]
    public function test_a_file_written_before_the_marker_keeps_its_tail_on_the_first_write(): void
    {
        $generated = $this->generated();
        $body = explode(self::SENTINEL, $generated)[0];

        /* How the matrix really looked on 2026-12-13: the generated body, then the tail, no marker
           and no explanatory block. The body ends where the MARKER BLOCK begins, not where the
           marker does — splitting at the marker leaves the note in the prefix and the migration
           never matches, which is how the first draft of this repair refused the only file it was
           written for. */
        $preMarker = substr($body, 0, strrpos($body, '<!--')) . self::TAIL;

        [$exit, $said, $after] = $this->drive('write', $preMarker);

        $this->assertSame(0, $exit,
            "the generator refused a pre-marker file, so the migration limb does not reach the one\n"
            . "shape it exists for and the first write would lose the tail.\n" . $said);
        $this->assertStringEndsWith(self::TAIL, $after, 'the pre-marker tail was lost.');
        $this->assertStringContainsString(self::SENTINEL, $after,
            'the marker was not installed, so the next regeneration faces the same problem.');
    }

    /** Red on a drifted generated row, green on an edit below the marker. Both, or it is no gate. */
    #[Test]
    public function test_the_check_is_red_on_a_drifted_row_and_green_on_an_edit_below_the_marker(): void
    {
        $generated = $this->generated();

        [, $verdict] = $this->drive('stale', $generated . "\n" . self::TAIL . "\nAnother hand-written line.\n");
        $this->assertSame('CURRENT', $verdict,
            'editing BELOW the marker made the gate stale, which is the unsatisfiable half of the '
            . 'defect: the only way to go green would be to delete the hand-written section.');

        $drifted = str_replace('**REDESIGNED AND VERIFIED**', '**PREMIUM VERIFIED**', $generated);
        [, $verdict] = $this->drive('stale', $drifted . "\n" . self::TAIL);
        $this->assertSame('STALE', $verdict,
            'a GENERATED row drifted and the gate stayed green, so the comparison is gone and '
            . 'every other case here would pass over a matrix that says anything at all.');

        [, $verdict] = $this->drive('stale', '');
        $this->assertSame('STALE', $verdict,
            'a missing matrix read as current.');
    }

    /**
     * THE REFUSAL LEAVES THE BYTES ALONE, which the first draft of this repair did not: it
     * truncated the file to 0 bytes and then announced that it would not touch it.
     */
    #[Test]
    public function test_a_file_it_cannot_parse_is_refused_without_being_truncated(): void
    {
        $fixture = "Not this generator's output at all.\n\n" . self::TAIL;

        [$exit, $said, $after] = $this->drive('write', $fixture);

        $this->assertNotSame(0, $exit,
            'a file with no marker whose body is not this generator\'s output was WRITTEN. Where '
            . 'the hand-maintained part cannot be located, refusing is the only safe answer.');
        $this->assertStringContainsString(self::SENTINEL, $said,
            'the refusal does not tell the reader which line to paste, so the only way out of it '
            . 'is to guess or to delete.');
        $this->assertSame($fixture, $after,
            'THE REFUSAL DESTROYED THE FILE. `open(OUT, "w")` evaluates before `recompose()` can '
            . 'refuse, so the obvious one-liner truncates the document it is guarding — measured '
            . 'on the real matrix, 0 bytes, exit 1, refusal printed. Compose first, open second.');
    }
}
