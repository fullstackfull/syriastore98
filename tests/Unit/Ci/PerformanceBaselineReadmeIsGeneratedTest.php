<?php

namespace Tests\Unit\Ci;

use Tests\TestCase;

/**
 * THE PERFORMANCE BASELINE'S README MUST BE ITS DATA FILE, RENDERED — NEVER TYPED.
 * =================================================================================================
 *
 * WHAT WENT WRONG, AND IT IS WORSE THAN A STALE FIGURE. `P02-XC-01` measured the baseline's two
 * committed artefacts against each other and found them disagreeing:
 *
 *   > the README's table reports dashboard LTR TTFB 263 ms / LCP 796 ms where baseline.json records
 *   > 823 / 4224, and dashboard RTL CLS 0.0838 where baseline.json records 0.1182 — which breaks
 *   > the README's own conclusion that the dashboard is 'still inside the 0.1 good threshold'.
 *
 * So the prose did not lag the data, it CONTRADICTED it, and the contradiction carried a verdict: a
 * reader was told a screen met a threshold that the measurements say it missed. `CLAUDE.md` names
 * this shape — *a duplicated figure is only safe if something checks it* — and lists the same defect
 * in eleven docblocks carrying a stale model-caching figure and in the per-phase totals that drifted
 * twice. Nothing checked this one either.
 *
 * WHY A TEST AND NOT A CONVENTION. `render-performance-baseline-readme.cjs` now derives every figure
 * and the threshold verdict from `baseline.json`, which makes the two agree **at render time**. It
 * does nothing at all about the next person who edits the README directly, which is exactly how the
 * first version came to exist. This case is what makes that edit fail.
 *
 * IT ASSERTS BYTE EQUALITY, deliberately, by running the generator's own `--check` mode rather than
 * re-deriving the content here. A test that re-implemented the rendering would be a second copy of
 * the thing whose duplication is the defect.
 *
 * AND IT SKIPS NOTHING. `CLAUDE.md` §3: a conditionally-skipped test would break the declared
 * outcome set. If `node` is unavailable the premise case says so as a FAILURE, because a gate that
 * quietly stops running is the other way this defect comes back.
 */
final class PerformanceBaselineReadmeIsGeneratedTest extends TestCase
{
    private const DIR = 'docs/development/phase-2/evidence/performance-baseline';
    private const GENERATOR = 'docs/development/phase-2/tools/render-performance-baseline-readme.cjs';

    /** Named `generator`, not `run`: `run()` is PHPUnit's own and is final. */
    private function generator(array $args): array
    {
        $command = escapeshellcmd('node') . ' ' . escapeshellarg(base_path(self::GENERATOR));

        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    public function test_the_premise_the_artefacts_and_the_generator_are_all_present(): void
    {
        foreach ([self::GENERATOR, self::DIR . '/baseline.json', self::DIR . '/README.md'] as $file) {
            $this->assertFileExists(base_path($file),
                "PREMISE: {$file} is missing, so this gate is measuring nothing.");
        }

        $baseline = json_decode((string) file_get_contents(base_path(self::DIR . '/baseline.json')), true);

        $this->assertIsArray($baseline, 'PREMISE: baseline.json is not readable JSON.');
        $this->assertNotEmpty($baseline['screens'] ?? [],
            'PREMISE: baseline.json records no screens, so the README it renders would be empty and '
            . 'this gate would pass on two empty files agreeing with each other.');

        exec('node --version 2>&1', $out, $status);

        $this->assertSame(0, $status,
            'PREMISE: `node` is not runnable here, so the generator cannot be checked. This is '
            . 'asserted as a FAILURE rather than skipped: a gate that quietly stops running is how '
            . 'the hand-written README survived in the first place (CLAUDE.md §3 — a '
            . 'conditionally-skipped test would break the declared outcome set).');
    }

    public function test_the_committed_readme_is_exactly_what_the_generator_produces(): void
    {
        [$status, $output] = $this->generator(['--check']);

        $this->assertSame(0, $status,
            "The committed README.md is not the generator's output.\n\n" . $output . "\n\n"
            . "Every figure in that file must come from `baseline.json` at render time, because the "
            . "hand-written version disagreed with the data file about four figures and reached the "
            . "OPPOSITE conclusion about whether a screen met the 0.1 CLS threshold. Run:\n"
            . "  node " . self::GENERATOR . "\n"
            . 'and commit the result — do not edit the README.');
    }

    /**
     * THE GENERATOR'S OWN POSITIVE CONTROL. Without this, a `--check` that always exited 0 — a
     * typo, a swallowed exception, a path that silently resolved to nothing — would make the case
     * above pass forever against any README at all.
     */
    public function test_the_check_mode_really_fails_on_a_readme_that_does_not_match(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ss-baseline-readme-') . '.md';
        file_put_contents($tmp, "# not the generated file\n");

        try {
            [$status, $output] = $this->generator([base_path(self::DIR . '/baseline.json'), $tmp, '--check']);

            $this->assertSame(1, $status,
                'the generator\'s --check mode did not fail on a README that is plainly not its '
                . 'output, so a green run of the case above means nothing. Output: ' . $output);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * AND THE README MUST NOT CARRY A FIGURE THE DATA FILE DOES NOT, which is the defect stated as a
     * property rather than as a file comparison. Every number in the timing table is read back out
     * of the rendered Markdown and matched against `baseline.json` — so if the generator itself
     * ever starts inventing or rounding a value, this says so without needing a second renderer.
     */
    public function test_every_timing_the_readme_prints_appears_in_the_data_file(): void
    {
        $baseline = json_decode((string) file_get_contents(base_path(self::DIR . '/baseline.json')), true);
        $readme = (string) file_get_contents(base_path(self::DIR . '/README.md'));

        $known = [];

        foreach ($baseline['screens'] as $screen) {
            foreach (['ttfb', 'coldTtfb', 'fcp', 'lcp', 'domContentLoaded', 'load'] as $metric) {
                $known[(string) $screen[$metric]] = true;
            }
        }

        $rows = [];
        preg_match_all('/^\| `([a-z-]+)` \| (ltr|rtl) \| ([0-9,]+) \| ([0-9,]+) \| ([0-9,]+) \| ([0-9,]+) \| ([0-9,]+) \| ([0-9,]+) \|/m',
            $readme, $rows, PREG_SET_ORDER);

        $this->assertCount(count($baseline['screens']), $rows,
            'the README\'s timing table does not have one row per measured screen. It has '
            . count($rows) . ' and the data file records ' . count($baseline['screens']) . '.');

        $invented = [];

        foreach ($rows as $row) {
            foreach (array_slice($row, 3) as $cell) {
                $value = str_replace(',', '', $cell);

                if (! isset($known[$value])) {
                    $invented[] = $row[1] . ' ' . $row[2] . ' => ' . $cell;
                }
            }
        }

        $this->assertSame([], $invented, sprintf(
            "The README prints %d timing value(s) that appear nowhere in baseline.json:\n  %s\n\n"
            . 'Every figure must be read from the data file. This is the defect P02-XC-01 recorded, '
            . 'asserted as a property of the numbers rather than as a diff of the two files.',
            count($invented),
            implode("\n  ", $invented)
        ));
    }
}
