<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;

/**
 * THE MUTATION DRIVER MUST REFUSE TO MUTATE OVER AN ALREADY-RED TEST, AND A PERFECT SCORE IS THE
 * SIGNATURE OF THE DEFECT.
 * =================================================================================================
 *
 * `tests/Support/bin/mutate.py`'s shared `run()` reads a NON-ZERO EXIT AS CAUGHT. A test that can
 * never pass is also failing while mutated, so until 2026-12-16 a roster over a broken test printed
 * `ALL CAUGHT` and exited 0 — a number with no measurement behind it, and the number is the thing
 * that gets quoted into a commit message and an evidence document. 266 of the 287 harnesses in
 * `tests/Support/bin/` call that runner, so all 266 inherited the gap.
 *
 * MEASURED, NOT ARGUED, AND MEASURED TWICE. `mutate-p03-arabic-typeface.py` reported all 13 of its
 * mutations CAUGHT while its case was red on correct source: a `{...}`-delimited pattern held a
 * bare `}` in a character class, so `preg_match()` raised *Unknown modifier* and returned false,
 * which `assertMatchesRegularExpression` read as "no match". That lane wrote the gap down in its own
 * docstring — *"EVERY battery in this repository inherits that gap"* — and declined to patch the
 * shared runner because it could not verify the cross-lane effect. And the pre-change driver was
 * then run straight out of git against a stub test that fails on clean source: `CAUGHT`,
 * `ALL CAUGHT`, exit 0.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS IS A BEHAVIOURAL PROBE AND NOT A SOURCE SCAN
 * -------------------------------------------------------------------------------------------------
 *
 * A regex looking for `baseline` in `mutate.py` would be satisfied by *this* docblock, by the
 * driver's own docstring, and by the six harnesses that discuss their private baselines in prose.
 * `CLAUDE.md` §3 records that hazard eight times in three syntaxes — and it bit the probe's first
 * draft in a fourth place: a field asking `'ALL CAUGHT' in output` answered TRUE for the refusals,
 * because the baseline's header prints the words *"already red reports ALL CAUGHT and measures
 * nothing"*. Every verdict field is now keyed on a LINE the driver prints on its own.
 *
 * So `tests/Support/bin/probe-mutate-baseline.py` IMPORTS the driver and RUNS it, five times,
 * against a stub runner whose exit code each scenario chooses. Nothing in the repository is
 * touched: the subject is a scratch file in a temporary directory, and every scenario asserts it is
 * byte-identical afterwards.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ASSERTION THAT CARRIES THE WHOLE THING: `test_invocations`
 * -------------------------------------------------------------------------------------------------
 *
 * In the red-baseline scenario the stub runs EXACTLY ONCE — the baseline's own run — which is how
 * this test knows the mutation was never applied, rather than applied and reverted quietly. An exit
 * code alone could not tell those apart, and "nothing was written" is half of what makes the refusal
 * safe. The other half is `subject_unchanged`, asserted in all five.
 *
 * REMOVAL CHECK (the project's TDD rule, which is stricter than the vendored skill's): the baseline
 * call was deleted from `run()` and this class re-run — **4 failed, 2 passed (15 assertions)**
 * against 6 passed (24). Red: the red-baseline refusal (exit 1 where 2 belongs), the vacuous
 * premise (the same), the Blade ordering (one clear instead of two, none before the first run), and
 * — PREDICTED WRONGLY BY THE FIRST DRAFT OF THIS SENTENCE, WHICH SAID THE POSITIVE CASES WOULD STAY
 * GREEN — the *green*-baseline case too, because its `test_invocations` is 2 and without a baseline
 * it is 1. That is the removal check correcting the prose written beside it, which is the whole
 * reason for running it rather than reasoning about it.
 *
 * Green through the removal: the premise case, and the DECLARED-SURVIVOR case, whose observable
 * behaviour really is unchanged by the baseline. That is the point — a ratchet that reddens on
 * everything says nothing about what it guards.
 */
class MutationDriverTakesACleanSourceBaselineTest extends TestCase
{
    private const PROBE = 'tests/Support/bin/probe-mutate-baseline.py';

    /** Computed, not `base_path()`: this is a plain TestCase and boots no container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<string, array<string, mixed>> scenario name => its measured fields */
    private function scenarios(): array
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $command = sprintf(
            'cd %s && python3 -I %s --json 2>&1',
            escapeshellarg($this->root()),
            escapeshellarg(self::PROBE)
        );

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        $decoded = json_decode(implode("\n", $output), true);

        $this->assertIsArray($decoded, sprintf(
            "the probe did not answer JSON, so this test measured nothing — which is the failure "
            . "mode it exists to catch, arriving in the instrument. Output:\n%s",
            implode("\n", array_slice($output, 0, 30))
        ));

        $this->assertSame(0, $exit, 'the probe itself must exit 0; it reports, it does not judge.');

        $keyed = [];

        foreach ($decoded['scenarios'] ?? [] as $scenario) {
            $keyed[$scenario['name']] = $scenario;
        }

        return $cached = $keyed;
    }

    /** PREMISE: the probe is present, runs, and drove every scenario this class asserts. */
    public function test_premise_the_probe_runs_and_reports_every_scenario(): void
    {
        $this->assertFileExists($this->root() . '/' . self::PROBE,
            'the probe this ratchet stands on is gone. Restore it rather than deleting the test.');

        $this->assertSame([
            'green_baseline_mutation_caught',
            'red_baseline_refuses',
            'declared_survivor_still_exits_zero',
            'vacuous_baseline_refuses',
            'blade_roster_clears_views_first',
        ], array_keys($this->scenarios()), 'the probe no longer drives the five scenarios this '
            . 'class asserts. A scenario removed from the probe is an assertion removed from CI.');
    }

    /**
     * THE POSITIVE DIRECTION. A roster over a working test behaves exactly as it always did.
     *
     * Without this case the ratchet could be satisfied by a driver that refuses EVERYTHING, which
     * would be a worse instrument than the one with no baseline at all: 266 harnesses would print a
     * refusal and nobody would be able to measure anything.
     */
    public function test_a_green_baseline_still_produces_the_ordinary_roster(): void
    {
        $scenario = $this->scenarios()['green_baseline_mutation_caught'];

        $this->assertSame(0, $scenario['exit'], 'a roster over a green test must still exit 0.');
        $this->assertTrue($scenario['prints_a_verdict'], 'the per-mutation verdict line is gone.');
        $this->assertTrue($scenario['says_all_caught'], 'the roster summary is gone.');
        $this->assertFalse($scenario['says_baseline_not_green'],
            'the driver refused a GREEN baseline, which would make every harness unusable.');

        $this->assertSame(2, $scenario['test_invocations'], sprintf(
            'the stub ran %d times. One baseline run plus one mutated run is two; more than that '
            . 'means the baseline is being re-run per mutation instead of per distinct '
            . '(test_file, filter) premise, which doubles every roster for nothing.',
            $scenario['test_invocations']
        ));
    }

    /**
     * THE NEGATIVE DIRECTION, AND THE REASON THIS FILE EXISTS.
     *
     * A test that is red on correct source must stop the run dead: exit 2, no roster, and NOTHING
     * written. Under the pre-change driver this same scenario printed `CAUGHT` and `ALL CAUGHT` and
     * exited 0.
     */
    public function test_a_red_baseline_is_refused_and_no_mutation_is_applied(): void
    {
        $scenario = $this->scenarios()['red_baseline_refuses'];

        $this->assertSame(2, $scenario['exit'], sprintf(
            'the driver exited %d over a test that is RED ON CORRECT SOURCE. Exit 2 means "no '
            . 'measurement was taken"; 0 or 1 would put a red baseline in the same bucket as a '
            . 'real roster result, and the whole defect is that the two are indistinguishable in '
            . "the log.",
            $scenario['exit']
        ));

        $this->assertSame(1, $scenario['test_invocations'], sprintf(
            'the stub ran %d times, so the driver applied the mutation anyway. The refusal is only '
            . 'safe if nothing is written: one invocation is the baseline and nothing else.',
            $scenario['test_invocations']
        ));

        $this->assertTrue($scenario['subject_unchanged'],
            'the subject file was left modified by a run that refused to measure anything.');

        $this->assertTrue($scenario['says_baseline_not_green'],
            'the refusal must SAY so loudly and name the premise; a silent non-zero exit is read '
            . 'as a survivor and gets "fixed" by re-pointing an anchor.');

        $this->assertFalse($scenario['prints_a_verdict'], sprintf(
            'the driver printed a per-mutation verdict under a red baseline. %s',
            'That verdict is the lie: a test that cannot pass is also failing while mutated, so '
            . 'every line would read CAUGHT and the roster would be quoted as proof.'
        ));

        $this->assertFalse($scenario['says_all_caught'],
            'the driver printed ALL CAUGHT under a red baseline — a perfect score over no '
            . 'measurement, which is exactly the reading this ratchet exists to make impossible.');
    }

    /**
     * THE FOURTH WAY A RUN LIES IS PRESERVED. `mutate-s-front-locale-outage.py` keeps two measured
     * equivalent mutants and exits 0 with them; the shared runner's `expected='survives'` is the
     * same mechanism for the 95 rosters that declare one. A baseline must not disturb it: a
     * declared survivor's test is green on clean source AND green while mutated, which is the point.
     */
    public function test_a_declared_survivor_still_passes_through_the_baseline(): void
    {
        $scenario = $this->scenarios()['declared_survivor_still_exits_zero'];

        $this->assertSame(0, $scenario['exit'],
            'a roster whose only mutation is a DECLARED survivor must still exit 0. Breaking this '
            . 'would turn every recorded equivalence argument into a failing run.');

        $this->assertTrue($scenario['says_all_as_declared'],
            'the declared-survivor summary is gone, so a real survivor would again be filed in the '
            . 'same line as the by-design ones.');

        $this->assertFalse($scenario['says_baseline_not_green'],
            'the baseline refused a run whose test is green on clean source.');
    }

    /**
     * GREEN HAS TO MEAN "A TEST RAN AND PASSED", NOT "THE PROCESS EXITED 0".
     *
     * PHPUnit exits 0 over an empty `--filter` selection — the second way a run lies — so a dead
     * filter would otherwise sail through the baseline and be reported later as a survivor, where
     * it reads like a broken anchor and gets re-pointed instead of investigated. Asking it here
     * costs nothing and answers before anything is written.
     */
    public function test_a_premise_that_selects_no_test_is_not_a_green_baseline(): void
    {
        $scenario = $this->scenarios()['vacuous_baseline_refuses'];

        $this->assertSame(2, $scenario['exit'], sprintf(
            'the driver exited %d over a premise where NO TEST RAN. An empty selection exits 0, so '
            . 'treating exit 0 as green makes a dead filter look like a measured premise.',
            $scenario['exit']
        ));

        $this->assertTrue($scenario['says_no_test_ran'],
            'the refusal must say that no test ran, not merely that the baseline failed — the two '
            . 'have different repairs.');

        $this->assertSame(1, $scenario['test_invocations'],
            'nothing may be mutated once a premise is found to measure nothing.');
    }

    /**
     * THE COMPILED-BLADE HAZARD, WHICH THE BASELINE COULD HAVE WALKED STRAIGHT INTO.
     *
     * `CLAUDE.md` §1 records that Blade recompiles only when the source mtime is NEWER, and that a
     * restored file carrying an older mtime leaves the compiled MUTANT live — a reverted mutation
     * stayed live and failed a test against correct source, and the other direction reads as CAUGHT
     * when the test never saw the mutation. `run()` has always restored the mtime and cleared the
     * views after a Blade mutation. A baseline run BEFORE any mutation inherits the other half of
     * the problem: an interrupted earlier run, or a hand mutation, can leave the compiled mutant in
     * place, and the baseline would then grade source that is not on disk. So the clear happens
     * first, and the probe asserts the ORDER rather than the mere fact.
     */
    public function test_a_blade_roster_clears_compiled_views_before_the_baseline_runs(): void
    {
        $scenario = $this->scenarios()['blade_roster_clears_views_first'];

        $this->assertTrue($scenario['view_clear_before_first_test'], sprintf(
            'no `php artisan view:clear` was recorded before the first baseline run of a roster '
            . 'that mutates a .blade.php file (%d clears in total). The baseline would then be '
            . 'graded against whatever is in storage/framework/views, which an interrupted earlier '
            . 'run can leave holding the mutant.',
            $scenario['view_clears']
        ));

        $this->assertSame(2, $scenario['view_clears'],
            'two clears are expected: one before the baseline and the long-standing one in the '
            . "revert's `finally`. Losing the second would reintroduce the stale-compiled-view "
            . 'false reading of 2026-11-21 for the NEXT roster to run.');

        $this->assertSame(0, $this->scenarios()['green_baseline_mutation_caught']['view_clears'],
            'a roster that touches no view must not pay for a view:clear — 266 harnesses call this '
            . 'runner and most mutate PHP.');
    }
}
