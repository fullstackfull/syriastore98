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
 * WHAT THIS CLAIMED UNTIL 2026-12-13, AND WHY THE CLAIM IS NOW THE OPPOSITE ONE. It used to say it
 * did *not* claim the two committed runs are comparable — measured then, they were not, for three
 * independent reasons, one of which (`node` v22.23.4 against v22.23.5) appeared in no prose anywhere
 * in this repository and was found by the tool enumerating rather than by anyone remembering. The
 * remaining condition was one more harness run on a machine that is not oversubscribed, and that run
 * was taken: 12 screens, 0 skipped, `loadPerCpu` **0.13** — the quietest reading this row has ever
 * recorded. The recorded pair is now **2026-12-01 against 2026-12-13**, every gating field matched,
 * and §6's comparison exists as a measurement rather than as a recorded refusal.
 *
 * WHAT IS STILL NOT CLAIMED. The comparison is not a verdict. Phase 02 set no LCP, CLS or TTFB
 * target, so nothing in the recorded file calls any difference a regression or an improvement, and
 * neither does this file.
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

    /**
     * THE EARLIER RUN OF THE RECORDED PAIR, read from git history rather than from the working tree.
     *
     * RE-POINTED 2026-12-13, when the second real run was taken and the pair that produces a
     * comparison changed. It was `4852b380d` (the 2026-11-01 run), against which every regeneration
     * answered NOT COMPARABLE for ever — `node` v22.23.4 against v22.23.5 and no `debugbarInPage`
     * recorded at all, neither of which any later run can repair. `P02-XC-01` named this move in
     * advance: *"the pair that produces a real comparison is 2026-12-01 against the new run, and the
     * gate's two hard-pinned references then have to be re-pointed at the new pair in the same
     * change."*
     *
     * A COMMIT IS THE KEY, AND THAT IS DELIBERATE WHERE THIS PROJECT OTHERWISE PREFERS A SYMBOL.
     * `CLAUDE.md` §3's rule is to cite a method rather than a line because a line drifts under any
     * insertion above it. A commit id drifts under nothing: the tree at `5808dcb7a` holds the
     * 2026-12-01 run whatever later commits do, and history is not rewritten here. What it cannot
     * be is a path in the working tree — the harness writes `baseline.json` IN PLACE, so the
     * earlier run of any pair only exists in history, and a copy somebody dropped beside it could
     * be hand-edited to agree with a hand-edited comparison.
     */
    private const EARLIER_RUN_COMMIT = '5808dcb7a';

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
            . escapeshellarg(self::EARLIER_RUN_COMMIT . ':' . self::DIR . '/baseline.json') . ' 2>&1',
            $output,
            $status
        );

        $this->assertSame(0, $status, 'the 2026-12-01 baseline could not be read from git history at '
            . self::EARLIER_RUN_COMMIT . ': ' . implode("\n", $output));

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
            . "      <(git show " . self::EARLIER_RUN_COMMIT . ':' . self::DIR . "/baseline.json) " . self::DIR . "/baseline.json\n"
            . $checkOutput);
    }

    /**
     * THE RECORDED COMPARISON IS COMPARABLE, AND §6 IS THEREFORE ANSWERED BY A MEASUREMENT.
     *
     * SUPERSEDES `test_the_two_committed_runs_are_not_yet_comparable_and_say_why`, which asserted
     * the opposite verdict and went red on 2026-12-13 exactly as `P02-XC-01` said it would: *"fails
     * at that moment by design, which is the point at which somebody reads this row and moves its
     * status deliberately rather than the comparison quietly becoming a real one nobody noticed."*
     * It was not deleted to make a red test green — the comparability it was waiting for arrived,
     * and it is replaced by the stronger claim rather than by nothing.
     *
     * IT STILL FIRES IN BOTH DIRECTIONS, which is why replacing it is not weakening it. A later run
     * on a different Node, with the debugbar in the page, or with a changed method makes the
     * recorded verdict NOT COMPARABLE again and this case goes red — the same deliberate stop, in
     * the other direction. The comparator's refusal behaviour itself is driven on synthetic runs by
     * `test_one_differing_field_refuses_the_comparison_and_is_named` and by
     * `PerformanceComparabilityIsReachableTest::test_each_gating_field_still_refuses_on_its_own`,
     * so nothing that this case stops asserting is left unasserted.
     *
     * AND IT ASSERTS THE DELTA TABLE REALLY HAS ROWS. "Comparable" with no arithmetic beneath it
     * would satisfy a verdict-only assertion while printing nothing a reader could use, which is
     * this file's own "the test cannot tell the two readings apart".
     */
    public function test_the_recorded_comparison_is_comparable_and_differences_are_printed(): void
    {
        $written = (string) file_get_contents(base_path(self::DIR . '/COMPARISON.md'));

        $this->assertStringNotContainsString('NOT COMPARABLE', $written,
            'the recorded comparison has gone back to refusing. A run was taken that is not '
            . 'comparable with the earlier one at ' . self::EARLIER_RUN_COMMIT . '; read `P02-XC-01` '
            . 'and move its status deliberately rather than regenerating past this.');

        $this->assertStringContainsString('**COMPARABLE.**', $written);

        /* Every GATING field is present in both runs and equal — named one at a time, so a reader
           of a failure learns which field stopped being matched rather than only that one did. */
        foreach (['node', 'php', 'cpus', 'method', 'debugbarInPage'] as $field) {
            $this->assertMatchesRegularExpression(
                '/^\| `' . preg_quote($field, '/') . '` \|.*\| same \|$/m',
                $written,
                "the recorded comparison no longer reports `{$field}` as matched between the two runs"
            );
        }

        /* The disclosed-but-not-gating field is still shown with its value, so the demotion cannot
           silently become a deletion (the sibling file pins the same property on synthetic runs). */
        $this->assertStringContainsString('`loadPerCpu`', $written);

        /* THE ARITHMETIC IS REALLY THERE. Rows of the per-screen table, matched on the shape the
           comparator writes them in, not merely the heading above them. */
        $this->assertSame(1, preg_match_all('/^## Differences, per screen$/m', $written));

        $deltaRows = preg_match_all('/^\| \/[a-z]+ \[(?:ltr|rtl)\] \| `[a-zA-Z]+` \|/m', $written);

        $this->assertGreaterThan(50, $deltaRows,
            'the recorded comparison says COMPARABLE and prints almost no per-screen differences, '
            . 'so the verdict is not resting on any arithmetic');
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
