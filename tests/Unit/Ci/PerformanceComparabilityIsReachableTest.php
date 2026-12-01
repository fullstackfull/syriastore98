<?php

namespace Tests\Unit\Ci;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P02-XC-01` — IS THE COMPARISON THIS ROW ASKS FOR ACTUALLY REACHABLE? MEASURED, AND NO.
 * =================================================================================================
 *
 * The row's `Next action` is: *"One harness run on a quiet machine — every comparability field
 * recorded, `loadPerCpu` included — then `compare-performance-baselines.cjs` against the committed
 * `baseline.json` and regenerate `COMPARISON.md`."*
 *
 * **THAT INSTRUCTION CANNOT PRODUCE A COMPARISON, FOR TWO INDEPENDENT REASONS, AND BOTH ARE
 * PROPERTIES OF COMMITTED ARTEFACTS RATHER THAN OF THE MACHINE.** Nobody had run it, so nobody had
 * found out; the suite's own comparable case is driven on synthetic runs that are handed the SAME
 * `loadPerCpu`, which is the one input that cannot occur in practice.
 *
 *   1. **THE COMMITTED BASELINE RECORDS NO `loadPerCpu` AT ALL.** `comparability()` reports an
 *      absent field as *missing* in that run, and missing in either run refuses the comparison. So
 *      the next run is refused against it however quiet the machine is: the earliest possible
 *      comparison is between two runs that BOTH record the field, i.e. **two more runs, not one**.
 *      The row's own second pass recorded `loadPerCpu`'s absence from both runs as a reason the
 *      CURRENT comparison fails; what it did not notice is that the same fact makes the NEXT one
 *      fail too.
 *
 *   2. **`loadPerCpu` IS A TWO-DECIMAL LOAD AVERAGE COMPARED FOR EXACT EQUALITY.** The harness
 *      records `Number((os.loadavg()[0] / os.cpus().length).toFixed(2))` and the contract compares
 *      every field with `JSON.stringify(left) !== JSON.stringify(right)`. Measured in this
 *      container: five samples 1.5 s apart gave **three distinct values** (1.9, 1.84, 1.88). Two
 *      independent harness runs agreeing to 1/100 of a load average is a lottery, so the gate is
 *      effectively unsatisfiable — and `0.26` against `0.27`, two readings of the same quiet
 *      machine, is reported `NOT COMPARABLE` below.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE DOES AND DOES NOT DO.
 *
 * It does **not** change the contract. The field's presence there is deliberate and argued — *"two
 * runs taken under different load are reported as not comparable instead of being differenced"* —
 * and the argument is sound; it is the **comparator** (exact equality on a continuous quantity)
 * that cannot deliver it. Picking a band, or demoting the field to disclosed-but-not-gating, is a
 * change to what this phase means by "comparable", so it is recorded as **GAP-520** with both
 * options rather than decided here. A lane that quietly widened the gate to get a figure would be
 * manufacturing the comparison this row has twice refused to manufacture.
 *
 * It **does** stop the obstacle being rediscovered by surprise at the end of a 12-screen run on a
 * quiet machine, and it pins the positive control: two runs identical in every contract field ARE
 * differenced, so "it refuses everything" cannot satisfy the cases below.
 *
 * AND IT SKIPS NOTHING. `CLAUDE.md` §3: a conditionally-skipped test would break the declared
 * outcome set, and a gate that quietly stops running is how the hand-written README survived. If
 * `node` is unavailable the premise case fails.
 */
final class PerformanceComparabilityIsReachableTest extends TestCase
{
    use StripsSourceComments;

    private const DIR = 'docs/development/phase-2/evidence/performance-baseline';

    private const COMPARATOR = 'docs/development/phase-2/tools/compare-performance-baselines.cjs';

    private const CONTRACT = 'docs/development/phase-2/tools/performance-baseline-contract.cjs';

    private const HARNESS = 'docs/development/phase-2/tools/measure-performance-baseline.cjs';

    /** The contract's field list, read from the contract rather than restated here. */
    private function comparabilityKeys(): array
    {
        $source = (string) file_get_contents(base_path(self::CONTRACT));

        $this->assertSame(1, preg_match('~const\s+COMPARABILITY_KEYS\s*=\s*\[([^\]]*)\]~', $source, $m),
            'premise: `COMPARABILITY_KEYS` is not declared in ' . self::CONTRACT . ' in the shape '
            . 'this file reads, so every assertion below would be about a list it invented. '
            . '`PerformanceBaselineComparisonTest` asserts that file is its only home.');

        preg_match_all("~'([^']+)'~", $m[1], $keys);

        $this->assertGreaterThanOrEqual(5, count($keys[1]),
            'premise: only ' . count($keys[1]) . ' comparability fields were parsed.');

        return $keys[1];
    }

    private function committedBaseline(): array
    {
        $path = base_path(self::DIR . '/baseline.json');

        $this->assertFileExists($path);

        $run = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($run);
        $this->assertIsArray($run['environment'] ?? null, 'premise: the committed run records no '
            . 'environment block at all, so there is nothing to compare on');

        return $run;
    }

    /** @return array{0: int, 1: string} */
    private function comparator(array $args): array
    {
        $command = escapeshellcmd('node') . ' ' . escapeshellarg(base_path(self::COMPARATOR));

        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }

        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /** A complete, contract-satisfying run, so a case can change exactly one field. */
    /* Named `syntheticRun`, not `run`: `TestCase::run()` is final and overriding it is a FATAL,
       which this file hit on its first execution -- the sibling `PerformanceBaselineComparisonTest`
       carries the same note for the same reason, and I reproduced the mistake it records. */
    private function syntheticRun(float $loadPerCpu, int $ttfb = 100): array
    {
        return [
            'measuredAt' => '2026-12-01T00:00:00.000Z',
            'commit' => 'synthetic',
            'environment' => [
                'node' => 'v22.23.5',
                'php' => '8.3.6',
                'cpus' => 4,
                'method' => 'median of 3',
                'debugbarInPage' => false,
                'loadPerCpu' => $loadPerCpu,
            ],
            'screens' => [[
                'screen' => 'dashboard', 'url' => '/dashboard', 'direction' => 'ltr',
                'ttfb' => $ttfb, 'lcp' => $ttfb * 2, 'cls' => 0.01,
            ]],
        ];
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function pair(array $old, array $new): array
    {
        $dir = sys_get_temp_dir() . '/p02xc01-reach-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);

        file_put_contents($dir . '/old.json', json_encode($old));
        file_put_contents($dir . '/new.json', json_encode($new));

        return [$dir . '/old.json', $dir . '/new.json', $dir . '/COMPARISON.md'];
    }

    /* --------------------------------------------------------------------------------------- */

    public function test_the_premise_node_runs_and_the_artefacts_are_present(): void
    {
        $output = [];
        $status = 0;
        exec(escapeshellcmd('node') . ' --version 2>&1', $output, $status);

        $this->assertSame(0, $status, '`node` did not run, so every case here measures nothing. A '
            . 'FAILURE and not a skip, per CLAUDE.md §3.');

        foreach ([self::COMPARATOR, self::CONTRACT, self::HARNESS, self::DIR . '/baseline.json'] as $file) {
            $this->assertFileExists(base_path($file));
        }
    }

    /**
     * REASON 1 — HOW MANY MORE RUNS A COMPARISON NEEDS, computed from the committed artefact.
     *
     * This case FAILS when the committed baseline starts recording every field, which is the right
     * moment for somebody to read `P02-XC-01` and correct its next action deliberately: at that
     * point one further run really is enough and the instruction becomes true.
     */
    public function test_a_single_further_run_cannot_produce_a_comparison(): void
    {
        $environment = $this->committedBaseline()['environment'];

        $missing = array_values(array_filter(
            $this->comparabilityKeys(),
            static fn (string $key): bool => ! array_key_exists($key, $environment)
                || $environment[$key] === null
        ));

        $this->assertSame(['loadPerCpu'], $missing, sprintf(
            "The committed `baseline.json` is missing these contract fields: %s.\n\n"
            . "`P02-XC-01`'s next action says ONE harness run then compare against this file. A "
            . "field absent from EITHER run refuses the comparison (`comparability()` reports it as "
            . "missing, not as a difference), so that run is refused however quiet the machine is, "
            . "and the earliest possible comparison is between two runs that both record "
            . "everything — TWO more runs.\n\n"
            . 'If this list is now empty the obstacle is gone: one run suffices, and the row\'s '
            . 'next action should be corrected in the same change rather than this case relaxed.',
            $missing === [] ? '(none)' : implode(', ', $missing)));
    }

    /**
     * REASON 2 — THE FIELD IS CONTINUOUS AND THE COMPARISON IS EXACT.
     *
     * Two readings of the same quiet machine, one hundredth apart, are refused. Driven through the
     * real comparator rather than argued, because the claim is about the tool.
     */
    public function test_two_readings_of_the_same_quiet_machine_are_refused(): void
    {
        [$old, $new, $out] = $this->pair($this->syntheticRun(0.26), $this->syntheticRun(0.27));

        [$status, $stdout] = $this->comparator([$old, $new, $out]);

        $this->assertSame(0, $status, 'the comparator errored: ' . $stdout);

        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('NOT COMPARABLE', $written,
            'a hundredth of a load average no longer refuses the comparison. If the contract now '
            . 'compares `loadPerCpu` within a band, or no longer gates on it, that is the GAP-520 '
            . 'decision being taken — record it on `P02-XC-01` and update this case to the new rule '
            . 'rather than deleting it.');

        $this->assertStringContainsString('`loadPerCpu` **differs**', $written,
            'the refusal does not name the field, so a reader cannot tell what to fix');

        $this->assertStringNotContainsString('## Differences, per screen', $written,
            'per-screen deltas were printed for two runs the gate refused');
    }

    /**
     * AND THE FIELD REALLY IS RECORDED AS A TWO-DECIMAL LOAD AVERAGE, which is what makes the case
     * above a statement about every future pair of runs rather than about one synthetic pair.
     *
     * Read from the harness's source with comments stripped: `CLAUDE.md` records eight censuses
     * satisfied — or broken — by prose about the thing they measure, and that file discusses
     * `loadPerCpu` at length in exactly the paragraph that would match.
     */
    public function test_the_harness_records_the_load_as_a_two_decimal_average(): void
    {
        $source = $this->sourceWithoutComments(self::HARNESS);

        $this->assertMatchesRegularExpression(
            '~loadPerCpu:\s*Number\(\(require\(\'os\'\)\.loadavg\(\)\[0\]\s*/\s*require\(\'os\'\)\.cpus\(\)\.length\)\.toFixed\(2\)\)~',
            $source,
            'the harness no longer records `loadPerCpu` as a two-decimal one-minute load average. '
            . 'If it now records something two runs CAN agree on — a bucket, a boolean "was this '
            . 'machine oversubscribed" — then GAP-520 is closed and this file should say so.');
    }

    /**
     * THE POSITIVE CONTROL, without which every case above is satisfied by a comparator that
     * refuses everything.
     */
    public function test_two_runs_identical_in_every_contract_field_are_differenced(): void
    {
        [$old, $new, $out] = $this->pair($this->syntheticRun(0.26, 100), $this->syntheticRun(0.26, 140));

        [$status, $stdout] = $this->comparator([$old, $new, $out]);

        $this->assertSame(0, $status, $stdout);

        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('**COMPARABLE.**', $written,
            'two runs identical in every contract field were refused, so the gate is not merely '
            . 'hard to satisfy — it is closed, and nothing this row asks for is possible');
        $this->assertStringContainsString('## Differences, per screen', $written);
        $this->assertStringContainsString('+40 ms', $written);
    }
}
