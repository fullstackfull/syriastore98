<?php

namespace Tests\Unit\Ci;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P02-XC-01` / `GAP-520` — IS THE COMPARISON THIS ROW ASKS FOR REACHABLE? IT WAS NOT; IT IS NOW.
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
 * ────────────────────────────────────────────────────────────────────────────────────────────────
 * `GAP-520` IS SETTLED, AND THIS FILE NOW PINS THE ANSWER RATHER THAN THE OBSTACLE.
 * ────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The two options were (a) compare `loadPerCpu` within a stated band, or (b) demote it to
 * **disclosed but not gating** — recorded in `environment`, printed in the conditions table,
 * judged by the reader. **(b) IS TAKEN**, and the deciding argument is not the one the gap row
 * leads with. It is a property of the instrument:
 *
 *     `loadPerCpu` IS ONE INSTANTANEOUS SAMPLE OF THE ONE-MINUTE LOAD AVERAGE, TAKEN AT ONE MOMENT
 *     OF A TWELVE-SCREEN RUN. It is not a property of the run.
 *
 * So a band would not fix the mismatch, it would relocate it: a whole-run comparison gated on a
 * one-instant reading attributes to that reading a precision it does not have, whichever width the
 * band is given. That is the same error as the exact comparison, made quieter. And (a) additionally
 * requires inventing a number, which the contract's own docblock rejects in terms.
 *
 * (b) loses nothing: the value is still recorded by the harness, still printed for both runs, and a
 * reader looking at `1.84` against `0.26` can see at once that one of those runs was taken on a
 * contended box — which is the field's real evidential use. What it stops is a gate that no pair of
 * real runs could ever pass refusing comparisons for a reason that is noise.
 *
 * **AND IT IS NOT A GATE WIDENED TO OBTAIN A FIGURE, which is the thing this row has twice refused
 * to do. MEASURED ON 2026-12-02, before and after:** the two runs committed THEN were still not
 * comparable, on `node` (`v22.23.4` against `v22.23.5`) and on the earlier run's absent
 * `debugbarInPage` — the sibling case asserting that verdict passed unchanged through the change.
 * Nothing became comparable that was not.
 *
 * THAT SIBLING CASE NO LONGER EXISTS, AND THE SENTENCE ABOVE IS KEPT AS THE DATED MEASUREMENT IT
 * WAS. It was a method of `PerformanceBaselineComparisonTest` called
 * `test_the_two_committed_runs_are_not_yet_comparable_and_say_why` — named here outside the
 * citation shape because the method is gone, which is what `CitedMethodsExistTest` prescribes for
 * exactly this case. On 2026-12-13 the second harness run was taken, the recorded pair
 * (2026-12-01 → 2026-12-13) became COMPARABLE, and the case was replaced by its inverse,
 * `PerformanceBaselineComparisonTest::test_the_recorded_comparison_is_comparable_and_differences_are_printed`.
 * Nothing in THIS file changed with it: every case below is driven on synthetic runs, so the
 * reachability argument it holds is independent of which pair happens to be recorded.
 *
 * WHAT THE CASES BELOW NOW HOLD: that `loadPerCpu` cannot gate, that it is still disclosed for both
 * runs including when a run never recorded it, that the five remaining fields each still refuse on
 * their own, and the positive control — two runs identical in every gating field ARE differenced,
 * so "it refuses everything" cannot satisfy the rest.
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

    /** One of the contract's two field lists, read from the contract rather than restated here. */
    private function contractKeys(string $constant, int $atLeast): array
    {
        $source = (string) file_get_contents(base_path(self::CONTRACT));

        $this->assertSame(1, preg_match('~const\s+' . $constant . '\s*=\s*\[([^\]]*)\]~', $source, $m),
            'premise: `' . $constant . '` is not declared in ' . self::CONTRACT . ' in the shape '
            . 'this file reads, so every assertion below would be about a list it invented. '
            . '`PerformanceBaselineComparisonTest` asserts that file is its only home.');

        preg_match_all("~'([^']+)'~", $m[1], $keys);

        $this->assertGreaterThanOrEqual($atLeast, count($keys[1]),
            'premise: only ' . count($keys[1]) . " {$constant} entries were parsed.");

        return $keys[1];
    }

    /** The fields that GATE a comparison. */
    private function gatingKeys(): array
    {
        return $this->contractKeys('COMPARABILITY_KEYS', 5);
    }

    /** The fields that are recorded and printed but never gate — `GAP-520`. */
    private function disclosedKeys(): array
    {
        return $this->contractKeys('DISCLOSED_KEYS', 1);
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
     * `GAP-520` — `loadPerCpu` IS DISCLOSED AND CANNOT GATE. Read from the contract.
     *
     * The two lists together must still cover the field: demoting it is not the same as dropping
     * it, and a change that deleted it outright would lose the disclosure this decision rests on.
     */
    public function test_the_load_field_is_disclosed_and_does_not_gate(): void
    {
        $gating = $this->gatingKeys();
        $disclosed = $this->disclosedKeys();

        $this->assertNotContains('loadPerCpu', $gating,
            '`loadPerCpu` is back in `COMPARABILITY_KEYS`. It is a two-decimal instantaneous sample '
            . 'of a one-minute load average, so no two real runs agree on it and the gate refuses '
            . 'every comparison -- which is GAP-520, settled in favour of disclosure.');

        $this->assertContains('loadPerCpu', $disclosed,
            '`loadPerCpu` is in neither list, so the harness records a value nothing prints. '
            . 'GAP-520 demoted the field; it did not delete it, and the disclosure IS the decision.');

        foreach (['node', 'php', 'cpus', 'method', 'debugbarInPage'] as $key) {
            $this->assertContains($key, $gating,
                "`{$key}` left the gate. Each of these moves the figures more than this phase's "
                . 'code does, and dropping one is a real weakening rather than GAP-520.');
        }
    }

    /**
     * AND ONE FURTHER RUN NOW SUFFICES, computed from the committed artefact rather than asserted.
     *
     * Before `GAP-520` this file held the opposite: `loadPerCpu` was missing from the committed
     * baseline, a field absent from EITHER run refuses the comparison, so the earliest possible
     * comparison needed TWO more runs. With the field disclosed rather than gating, the committed
     * baseline records every GATING field and `P02-XC-01`'s original "one harness run" is true
     * again — which is why its next action is corrected in the same change.
     */
    public function test_a_single_further_run_can_now_produce_a_comparison(): void
    {
        $environment = $this->committedBaseline()['environment'];

        $missing = array_values(array_filter(
            $this->gatingKeys(),
            static fn (string $key): bool => ! array_key_exists($key, $environment)
                || $environment[$key] === null
        ));

        $this->assertSame([], $missing, sprintf(
            "The committed `baseline.json` is missing these GATING fields: %s.\n\n"
            . 'A field absent from either run refuses the comparison, so one further run cannot '
            . "produce one and `P02-XC-01`'s next action is wrong again — correct the row rather "
            . 'than relaxing this case.',
            implode(', ', $missing)));
    }

    /**
     * THE CASE THAT WAS UNSATISFIABLE: two readings of the same quiet machine, one hundredth apart.
     *
     * Driven through the real comparator rather than argued, because the claim is about the tool.
     * Before `GAP-520` this answered `NOT COMPARABLE` and named `loadPerCpu`. It is now compared,
     * and both readings are still shown to the reader.
     */
    public function test_two_readings_of_the_same_quiet_machine_are_now_compared(): void
    {
        [$old, $new, $out] = $this->pair($this->syntheticRun(0.26, 100), $this->syntheticRun(0.27, 140));

        [$status, $stdout] = $this->comparator([$old, $new, $out]);

        $this->assertSame(0, $status, 'the comparator errored: ' . $stdout);

        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('**COMPARABLE.**', $written,
            'a hundredth of a load average still refuses the comparison, so GAP-520 is not actually '
            . 'implemented: `loadPerCpu` is a continuous quantity and no two real runs agree on it.');

        $this->assertStringContainsString('## Differences, per screen', $written);
        $this->assertStringContainsString('+40 ms', $written);

        /* DISCLOSED, NOT DROPPED. The whole decision is that a reader can still see the two
           readings; a comparator that compared these runs and stopped printing the load would have
           taken option (b)'s costs and none of its point. */
        $this->assertStringContainsString('`loadPerCpu`', $written,
            'the comparison no longer prints the load at all, so the reader cannot judge it -- '
            . 'which is the ONLY thing GAP-520 left the field for');
        $this->assertStringContainsString('0.26', $written);
        $this->assertStringContainsString('0.27', $written);
        $this->assertStringContainsString('not gating', $written,
            'the comparison does not say the disclosed conditions are the reader\'s to judge, so '
            . 'somebody will read the table as a gate that passed');
    }

    /**
     * A DISCLOSED FIELD THAT A RUN NEVER RECORDED IS STILL PRINTED, AND STILL DOES NOT REFUSE.
     *
     * This is exactly the committed pair's shape -- neither run records `loadPerCpu` -- and it was
     * reason 1 for the comparison being unreachable. It must now be visible and harmless.
     */
    public function test_an_unrecorded_disclosed_field_is_shown_and_refuses_nothing(): void
    {
        $withoutLoad = $this->syntheticRun(0.26, 100);
        unset($withoutLoad['environment']['loadPerCpu']);

        [$old, $new, $out] = $this->pair($withoutLoad, $this->syntheticRun(0.26, 140));

        [$status, $stdout] = $this->comparator([$old, $new, $out]);

        $this->assertSame(0, $status, $stdout);

        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('**COMPARABLE.**', $written,
            'an UNRECORDED disclosed field still refuses the comparison, which is GAP-520 reason 1 '
            . 'surviving the fix');
        $this->assertStringContainsString('unrecorded', $written,
            'the run that recorded no load is not reported as having recorded none');
    }

    /**
     * AND EVERY GATING FIELD STILL REFUSES ON ITS OWN — the half that proves this was a demotion
     * and not a gate switched off. Driven one field at a time: a gate that refused on the first
     * reason it found would pass a combined case while never checking four of them.
     */
    public function test_each_gating_field_still_refuses_on_its_own(): void
    {
        foreach ([
            'node' => 'v22.9.9',
            'php' => '8.4.0',
            'cpus' => 8,
            'method' => 'single run, no warm-up',
            'debugbarInPage' => true,
        ] as $field => $other) {
            $changed = $this->syntheticRun(0.26, 140);
            $changed['environment'][$field] = $other;

            [$old, $new, $out] = $this->pair($this->syntheticRun(0.26, 100), $changed);

            [$status, $stdout] = $this->comparator([$old, $new, $out]);

            $this->assertSame(0, $status, $stdout);

            $written = (string) file_get_contents($out);

            $this->assertStringContainsString('NOT COMPARABLE', $written,
                "two runs differing only in `{$field}` were reported as comparable");
            $this->assertStringContainsString("`{$field}` **differs**", $written);
            $this->assertStringNotContainsString('## Differences, per screen', $written);
        }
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
            . 'GAP-520 kept the value for DISCLOSURE, and two decimals is what makes `1.84` against '
            . '`0.26` readable as "one of these runs was taken on a contended box". A coarser '
            . 'recording would be a second decision about what this phase discloses, so it is '
            . 'pinned here rather than left to drift.');
    }

    /**
     * THE POSITIVE CONTROL, without which the refusal cases above are satisfied by a comparator
     * that refuses everything.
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
