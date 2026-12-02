<?php

namespace Tests\Unit\Ci;

use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P02-XC-01` — THE COMPARISON HALF OF §6, AND THE GATE THAT MAKES REFUSING THE DEFAULT.
 * =================================================================================================
 *
 * §6 of the Phase 02 master execution prompt asks to *"compare actual frontend performance against
 * a measured baseline"*. The baseline existed and the comparison did not: two JSON files sat in
 * `evidence/performance-baseline/` and anything said about the difference between them was a
 * sentence somebody wrote by hand. That is not a theoretical hazard here — it is how this row's own
 * artefacts came to contradict each other, the hand-written README asserting a screen was inside
 * the CLS threshold while its data file recorded `0.1182` for it, and
 * `PerformanceBaselineReadmeIsGeneratedTest` exists because of it.
 *
 * `compare-performance-baselines.cjs` is the comparison as a tool. This file holds it to three
 * things, and the FIRST is the one that matters:
 *
 *   1. **REFUSING IS THE DEFAULT, and every reason is named rather than the first.** A per-screen
 *      delta between two runs measured differently is not a number about this phase's code, and
 *      printing it anyway is worse than printing nothing because somebody will quote it. So the
 *      comparability gate is driven in both directions on synthetic runs: one reason at a time, all
 *      reasons together, and the comparable case — which must then really print deltas, else
 *      "refuses everything" would satisfy every other case in this file.
 *   2. **THE RECORDED COMPARISON IS GENERATED**, asserted through the tool's own `--check` mode
 *      rather than by re-deriving the content here. A test that re-implemented the rendering would
 *      be a second copy of the thing whose duplication is the defect.
 *   3. **THE FIELD LIST HAS ONE HOME.** The renderer and the comparator both need it, and two
 *      copies of it is the duplicated-figure trap in the change that exists to fix a duplicated
 *      figure. Asserted by reading both sources for a re-declaration.
 *
 * AND IT SKIPS NOTHING, for the reason the sibling file gives: `CLAUDE.md` §3 says a
 * conditionally-skipped test would break the declared outcome set, and a gate that quietly stops
 * running is how the hand-written README survived. If `node` is unavailable the premise case says so
 * as a FAILURE.
 *
 * WHAT THIS DOES NOT CLAIM. It does not claim the two committed runs ARE comparable — measured, they
 * are not, for three independent reasons, one of which (`node` v22.23.4 against v22.23.5) appears in
 * no prose anywhere in this repository and was found by the tool enumerating rather than by anyone
 * remembering. Closing that is one more harness run on a machine that is not oversubscribed, which
 * is `P02-XC-01`'s remaining condition and not something a comparator can supply.
 */
final class PerformanceBaselineComparisonTest extends TestCase
{
    use StripsSourceComments;

    private const DIR = 'docs/development/phase-2/evidence/performance-baseline';

    private const COMPARATOR = 'docs/development/phase-2/tools/compare-performance-baselines.cjs';

    private const CONTRACT = 'docs/development/phase-2/tools/performance-baseline-contract.cjs';

    private const RENDERER = 'docs/development/phase-2/tools/render-performance-baseline-readme.cjs';

    /** Named `comparator`, not `run`: `run()` is PHPUnit's own and is final. */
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

    /** A minimal run with a complete environment, so a case can remove exactly one thing. */
    private function syntheticRun(array $environment = [], int $ttfb = 100): array
    {
        return [
            'measuredAt' => '2026-12-01T00:00:00.000Z',
            'commit' => 'synthetic',
            'environment' => array_merge([
                'node' => 'v22.0.0',
                'php' => '8.3.6',
                'cpus' => 4,
                'method' => 'median of 3',
                'debugbarInPage' => false,
                'loadPerCpu' => 0.5,
            ], $environment),
            'screens' => [[
                'screen' => 'dashboard',
                'url' => '/dashboard',
                'direction' => 'ltr',
                'ttfb' => $ttfb,
                'lcp' => $ttfb * 2,
                'cls' => 0.01,
            ]],
        ];
    }

    /** @return array{0: string, 1: string, 2: string} old json, new json, out md — all throwaway */
    private function writePair(array $old, array $new): array
    {
        $dir = sys_get_temp_dir() . '/p02xc01-' . bin2hex(random_bytes(6));

        mkdir($dir, 0777, true);

        $oldPath = $dir . '/old.json';
        $newPath = $dir . '/new.json';
        $outPath = $dir . '/COMPARISON.md';

        file_put_contents($oldPath, json_encode($old));
        file_put_contents($newPath, json_encode($new));

        return [$oldPath, $newPath, $outPath];
    }

    public function test_the_premise_node_runs_and_every_artefact_is_present(): void
    {
        $output = [];
        $status = 0;
        exec(escapeshellcmd('node') . ' --version 2>&1', $output, $status);

        $this->assertSame(0, $status,
            '`node` did not run, so every case in this file would measure nothing. This is a FAILURE '
            . 'and not a skip: CLAUDE.md §3 records that a conditionally-skipped test would break the '
            . 'declared outcome set, and a gate that quietly stops running is how the hand-written '
            . 'README survived in the first place.');

        foreach ([self::COMPARATOR, self::CONTRACT, self::RENDERER, self::DIR . '/baseline.json', self::DIR . '/COMPARISON.md'] as $file) {
            $this->assertFileExists(base_path($file));
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The comparability gate — refusing, one reason at a time
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * EACH GATING FIELD ON ITS OWN REFUSES THE COMPARISON, AND IS NAMED IN THE REFUSAL.
     *
     * Driven one field at a time rather than all together, because a gate that refuses on the FIRST
     * reason it finds would pass a single combined case while hiding four fields it never checked.
     *
     * `loadPerCpu` IS NO LONGER IN THIS LIST, and it is not an omission: `GAP-520` demoted it to
     * disclosed-but-not-gating on 2026-12-02, because it is an instantaneous two-decimal load
     * average compared for exact equality and no two real runs ever agreed on it. The case
     * immediately below pins the other direction, so the demotion cannot quietly become a deletion.
     */
    public function test_one_differing_field_refuses_the_comparison_and_is_named(): void
    {
        foreach ([
            'node' => 'v22.9.9',
            'php' => '8.4.0',
            'cpus' => 8,
            'method' => 'single run, no warm-up',
            'debugbarInPage' => true,
        ] as $field => $otherValue) {
            [$old, $new, $out] = $this->writePair(
                $this->syntheticRun(),
                $this->syntheticRun([$field => $otherValue])
            );

            [$status, $stdout] = $this->comparator([$old, $new, $out]);

            $this->assertSame(0, $status, "the comparator errored on a differing `{$field}`: {$stdout}");

            $written = (string) file_get_contents($out);

            $this->assertStringContainsString('NOT COMPARABLE', $written,
                "two runs differing only in `{$field}` were reported as comparable, so a difference "
                . 'between them would be quoted as evidence about this phase');

            $this->assertStringContainsString("`{$field}` **differs**", $written,
                "the refusal did not name `{$field}` as the reason, so a reader cannot tell what to fix");

            $this->assertStringNotContainsString('## Differences, per screen', $written,
                "per-screen deltas were printed for two runs that differ in `{$field}`");
        }
    }

    /**
     * AND A DISCLOSED FIELD DIFFERING REFUSES NOTHING, WHILE STILL BEING PRINTED — `GAP-520`.
     *
     * The other half of the case above. Without it, "the field was deleted from the contract" would
     * satisfy that one, and the disclosure the decision rests on would be gone.
     */
    public function test_a_disclosed_field_differing_refuses_nothing_and_is_still_printed(): void
    {
        /* READ FROM THE CONTRACT, not restated: `test_the_comparability_contract_has_exactly_one
           _declaration` exists because a second copy of a field list is how the renderer and the
           comparator came to disagree, and a test is no exception to that. */
        $source = (string) file_get_contents(base_path(self::CONTRACT));

        $this->assertSame(1, preg_match('~const\s+DISCLOSED_KEYS\s*=\s*\[([^\]]*)\]~', $source, $m),
            'premise: `DISCLOSED_KEYS` is not declared in ' . self::CONTRACT . ', so GAP-520 is not '
            . 'implemented in the shape this case reads');

        preg_match_all("~'([^']+)'~", $m[1], $keys);

        $this->assertSame(['loadPerCpu'], $keys[1],
            'the disclosed-field list is no longer exactly `loadPerCpu`; a new entry needs its own '
            . 'argument for why it discloses rather than gates');

        foreach (['loadPerCpu' => 3.2] as $field => $otherValue) {
            [$old, $new, $out] = $this->writePair(
                $this->syntheticRun(),
                $this->syntheticRun([$field => $otherValue])
            );

            [$status, $stdout] = $this->comparator([$old, $new, $out]);

            $this->assertSame(0, $status, "the comparator errored on a differing `{$field}`: {$stdout}");

            $written = (string) file_get_contents($out);

            $this->assertStringContainsString('**COMPARABLE.**', $written,
                "`{$field}` still refuses the comparison. GAP-520 settled that it discloses: it is "
                . 'an instantaneous two-decimal load average compared for exact equality, so the '
                . 'gate was unsatisfiable by any pair of real runs.');

            $this->assertStringContainsString('not gating', $written,
                'the comparison does not tell the reader these conditions are theirs to judge');

            $this->assertStringContainsString("`{$field}`", $written,
                "`{$field}` is not printed at all, so the demotion became a deletion and a reader "
                . 'cannot see that one run was measured on a contended box');

            $this->assertStringContainsString('3.2', $written,
                'the differing value itself is not shown, so the disclosure says nothing');

            $this->assertStringContainsString('## Differences, per screen', $written,
                'the per-screen deltas were withheld although the gate passed');
        }
    }

    /**
     * AN ABSENT FIELD IS REPORTED AS UNRECORDED, NOT AS A DIFFERENCE — and `false` is not absent.
     *
     * The second half is the trap: `debugbarInPage: false` is the most informative value that field
     * takes, and a falsy test would have called a fully recorded run unrecorded and refused every
     * comparison for ever.
     */
    public function test_an_absent_field_is_unrecorded_and_a_false_value_is_not(): void
    {
        [$old, $new, $out] = $this->writePair(
            $this->syntheticRun(['debugbarInPage' => null]),
            $this->syntheticRun()
        );

        [, $stdout] = $this->comparator([$old, $new, $out]);
        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('NOT COMPARABLE', $written, $stdout);
        $this->assertStringContainsString('records no `debugbarInPage`', $written,
            'an absent field was not reported as unrecorded');

        [$old2, $new2, $out2] = $this->writePair($this->syntheticRun(), $this->syntheticRun());

        $this->comparator([$old2, $new2, $out2]);
        $written2 = (string) file_get_contents($out2);

        $this->assertStringNotContainsString('NOT COMPARABLE', $written2,
            '`debugbarInPage: false` was treated as absent, which would refuse every comparison a '
            . 'correctly measured pair of runs could ever produce');
    }

    /**
     * AND THE COMPARABLE CASE REALLY PRINTS DELTAS — without which "refuses everything" would
     * satisfy every case above.
     */
    public function test_two_comparable_runs_are_differenced_per_screen(): void
    {
        [$old, $new, $out] = $this->writePair(
            $this->syntheticRun([], 100),
            $this->syntheticRun([], 140)
        );

        [$status, $stdout] = $this->comparator([$old, $new, $out]);

        $this->assertSame(0, $status, $stdout);

        $written = (string) file_get_contents($out);

        $this->assertStringContainsString('**COMPARABLE.**', $written, 'two identical environments were refused');
        $this->assertStringContainsString('## Differences, per screen', $written);
        $this->assertStringContainsString('`ttfb`', $written);
        $this->assertStringContainsString('+40 ms', $written, 'the TTFB delta of +40 ms is not in the table');
        $this->assertStringContainsString('+80 ms', $written, 'the derived LCP delta of +80 ms is not in the table');
    }

    /**
     * NO VERDICT ON A DIFFERENCE, EVER.
     *
     * Phase 02 has never set an LCP, CLS or TTFB target — checked against `P03-E-02`, which DOES
     * have targets and is the row this one is confused with — and §6 asks for a baseline and a
     * comparison, not a budget. So a +40 ms TTFB is a number and not a regression, for the reason
     * `SaasPlatformOperations` gives about operational figures: a number with a verdict attached
     * gets quoted back as the platform's policy.
     */
    public function test_a_difference_is_never_called_a_regression_or_an_improvement(): void
    {
        [$old, $new, $out] = $this->writePair($this->syntheticRun([], 100), $this->syntheticRun([], 400));

        $this->comparator([$old, $new, $out]);

        /*
         * SCOPED TO THE DELTA ROWS, AND THE FIRST VERSION OF THIS CASE WAS NOT — it read the whole
         * document and went red on the comparator's own sentence *"nothing here is called a
         * regression"*. That is `CLAUDE.md` section 3's census-satisfied-by-prose-about-the-thing-it-
         * measures, landing inside the change that quotes the rule, which is the second time this
         * lane has managed that in one day. The disclaimer legitimately has to name what it is not
         * doing; a verdict would land in a TABLE ROW, so that is what is read. The rule the file
         * states for stylesheets is the same one: scope the search to the block.
         */
        $rows = array_values(array_filter(
            preg_split('/\R/', (string) file_get_contents($out)) ?: [],
            static fn (string $line): bool => str_starts_with(trim($line), '| /')
        ));

        $this->assertNotSame([], $rows,
            'premise: no per-screen delta row was found, so the assertion below reads nothing — which '
            . 'is how this case would pass against a comparator that printed verdicts and no table');

        $table = strtolower(implode("\n", $rows));

        foreach (['regression', 'improvement', 'improved', 'degraded', 'slower', 'faster', 'worse', 'better'] as $verdict) {
            $this->assertStringNotContainsString($verdict, $table,
                "a per-screen delta row called a difference '{$verdict}'. Phase 02 set no performance "
                . 'target, so a verdict here is a budget nobody approved.');
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The recorded comparison, and the single home of the field list
     * ---------------------------------------------------------------------------------------------
     */

    /** The committed `COMPARISON.md` is what the tool produces from the two runs it names. */
    public function test_the_recorded_comparison_is_generated_and_not_hand_edited(): void
    {
        $earlier = sys_get_temp_dir() . '/p02xc01-earlier-' . bin2hex(random_bytes(5)) . '.json';

        /*
         * THE EARLIER RUN COMES FROM GIT HISTORY, which is where `P02-XC-01`'s next action says it
         * lives: *"compare against this `baseline.json` from git history"*. Extracted by `git show`
         * at the commit that superseded it, so this case cannot be satisfied by a copy somebody
         * edited into the working tree.
         */
        $output = [];
        $status = 0;
        exec(
            'cd ' . escapeshellarg(base_path()) . ' && git show '
            . escapeshellarg('4852b380d:' . self::DIR . '/baseline.json') . ' 2>&1',
            $output,
            $status
        );

        $this->assertSame(0, $status, 'the 2026-11-01 baseline could not be read from git history: ' . implode("\n", $output));

        file_put_contents($earlier, implode("\n", $output));

        [$checkStatus, $checkOutput] = $this->comparator([
            $earlier,
            base_path(self::DIR . '/baseline.json'),
            base_path(self::DIR . '/COMPARISON.md'),
            '--check',
        ]);

        unlink($earlier);

        $this->assertSame(0, $checkStatus,
            "COMPARISON.md is not what the comparator produces from the two baselines it names. Do not "
            . "hand-edit it; regenerate it:\n"
            . "  node docs/development/phase-2/tools/compare-performance-baselines.cjs \\\n"
            . "      <(git show 4852b380d:" . self::DIR . "/baseline.json) " . self::DIR . "/baseline.json\n"
            . $checkOutput);
    }

    /**
     * THE RECORDED COMPARISON STILL SAYS "NOT COMPARABLE", and that is asserted rather than assumed.
     *
     * If a later run makes the two comparable, this case fails — which is the right moment for
     * somebody to read `P02-XC-01` and move its status, rather than the comparison quietly becoming
     * a real one that nobody noticed.
     */
    public function test_the_two_committed_runs_are_not_yet_comparable_and_say_why(): void
    {
        $written = (string) file_get_contents(base_path(self::DIR . '/COMPARISON.md'));

        $this->assertStringContainsString('NOT COMPARABLE', $written);

        foreach ([
            '`node` **differs**' => 'the Node version difference between the two runs',
            'records no `debugbarInPage`' => 'the 2026-11-01 run recording no debugbar field',
            '`loadPerCpu`' => 'the load field neither run records',
        ] as $needle => $what) {
            $this->assertStringContainsString($needle, $written,
                "the recorded comparison no longer names {$what}. If a new run closed it, regenerate "
                . 'this file and move `P02-XC-01` deliberately.');
        }
    }

    /**
     * ONE HOME FOR THE FIELD LIST. Neither the renderer nor the comparator may re-declare it.
     *
     * Comments stripped, because both files DISCUSS the list at length and a census that read prose
     * would be satisfied by the paragraph explaining why the list is shared — `CLAUDE.md` records
     * eight occasions on which a census was satisfied by prose about the thing it measures.
     */
    public function test_the_comparability_contract_has_exactly_one_declaration(): void
    {
        $declaring = [];

        foreach ([self::CONTRACT, self::RENDERER, self::COMPARATOR] as $file) {
            $code = $this->sourceWithoutComments($file);

            if (preg_match('/const\s+COMPARABILITY_KEYS\s*=\s*\[/', $code) === 1) {
                $declaring[] = $file;
            }

            if ($file !== self::CONTRACT) {
                $this->assertStringContainsString("require('./performance-baseline-contract.cjs')", $code,
                    "{$file} does not read the shared contract, so it carries its own idea of which "
                    . 'fields make two runs comparable');
            }
        }

        $this->assertSame(
            [self::CONTRACT],
            $declaring,
            'COMPARABILITY_KEYS is declared in more than one file. Two copies of the list that decides '
            . 'whether a performance comparison is evidence is the duplicated-figure trap, inside the '
            . 'change that exists to fix a duplicated figure.'
        );
    }
}
