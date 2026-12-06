<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * THE GATE'S OWN TESTS.
 * =============================================================================================
 *
 * .github/scripts/assert-known-test-outcomes.php is what makes the Feature suite a BLOCKING CI
 * gate despite its accepted failures and skips. If it is wrong in the
 * permissive direction, the project is back to `continue-on-error: true` with extra steps -- a
 * gate-shaped thing that passes whatever happens. So it is exercised here against synthetic
 * JUnit logs with known verdicts, the same way
 * tests/Unit/Dependency/ComposerLockIntegrityGuardTest.php exercises the lock guard.
 *
 * WHAT IS PROVEN, each case being a way the gate could have been vacuous:
 *   - a log matching the manifest passes;
 *   - ONE extra failure fails it (the regression case it exists for);
 *   - ONE declared failure that starts passing fails it (the case a count CANNOT catch, and the
 *     reason this is a set comparison);
 *   - an extra skip fails it (skipping to get green is forbidden);
 *   - a declared skip that stops skipping fails it;
 *   - an error fails it even when failures and skips match exactly;
 *   - a truncated log -- too few testcases -- fails it instead of passing vacuously;
 *   - a skip whose reason no longer names the recorded blocker fails it;
 *   - data-set suffixes are part of the identity, so two data sets of one method are judged
 *     separately.
 *
 * It also pins the REAL manifest against the REAL script: the committed
 * .github/known-test-outcomes.json must be valid, must declare exactly 2 failures and 1 skip
 * (it was 8 and 17; six failures were FIXED on 2026-10-17 and sixteen GATE F skips were resolved
 * on 2026-11-02, and the gate requires a resolved entry to be DELETED),
 * and a log built from it must pass. That is what stops the manifest and the checker drifting
 * apart without anything noticing.
 */
class KnownTestOutcomesCheckerTest extends TestCase
{
    private string $workspace;

    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function script(): string
    {
        return $this->repoRoot() . '/.github/scripts/assert-known-test-outcomes.php';
    }

    private function realManifestPath(): string
    {
        return $this->repoRoot() . '/.github/known-test-outcomes.json';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = sys_get_temp_dir() . '/known-outcomes-' . bin2hex(random_bytes(6));

        if (! mkdir($this->workspace, 0777, true) && ! is_dir($this->workspace)) {
            $this->fail('Could not create a scratch directory for the fixtures.');
        }
    }

    protected function tearDown(): void
    {
        foreach ((glob($this->workspace . '/*') ?: []) as $file) {
            @unlink($file);
        }

        @rmdir($this->workspace);

        parent::tearDown();
    }

    /**
     * Build a JUnit log. $cases maps "Class::name" to one of:
     *   null                      -> a passing test
     *   ['failure' => 'message']
     *   ['skipped' => 'message']
     *   ['error'   => 'message']
     * $padding adds that many passing filler cases so the minimum_testcases floor is satisfied
     * for the cases that are not about the floor.
     */
    private function junit(array $cases, int $padding = 0): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<testsuites>\n";
        $xml .= "  <testsuite name=\"Feature\">\n";

        foreach ($cases as $id => $outcome) {
            [$class, $name] = explode('::', $id, 2);

            $xml .= sprintf(
                "    <testcase name=\"%s\" class=\"%s\" assertions=\"1\" time=\"0.1\"",
                htmlspecialchars($name, ENT_QUOTES | ENT_XML1),
                htmlspecialchars($class, ENT_QUOTES | ENT_XML1)
            );

            if ($outcome === null) {
                $xml .= "/>\n";

                continue;
            }

            $tag     = array_key_first($outcome);
            $message = (string) $outcome[$tag];

            $xml .= sprintf(
                ">\n      <%s>%s</%s>\n    </testcase>\n",
                $tag,
                htmlspecialchars($message, ENT_QUOTES | ENT_XML1),
                $tag
            );
        }

        for ($i = 0; $i < $padding; $i++) {
            $xml .= sprintf(
                "    <testcase name=\"test_filler_%d\" class=\"Tests\\Feature\\Filler\" assertions=\"1\" time=\"0.01\"/>\n",
                $i
            );
        }

        $xml .= "  </testsuite>\n</testsuites>\n";

        $path = $this->workspace . '/junit-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($path, $xml);

        return $path;
    }

    private function manifest(
        array $failures,
        array $skips,
        int $floor = 10,
        bool $requireReasonLog = false
    ): string {
        $path = $this->workspace . '/manifest-' . bin2hex(random_bytes(4)) . '.json';

        file_put_contents($path, json_encode([
            'minimum_testcases'  => $floor,
            'require_reason_log' => $requireReasonLog,
            'expected_failures'  => $failures,
            'expected_skips'     => $skips,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * A TeamCity log carrying skip reasons, in the shape PHPUnit 11 emits: a testStarted line
     * whose locationHint holds the FQCN, then testIgnored with the message. $skips maps
     * "Class::name" to the reason text.
     */
    private function teamcity(array $skips): string
    {
        $escape = static fn (string $v): string => str_replace(
            ['|', "'", "\n", "\r", '[', ']'],
            ['||', "|'", '|n', '|r', '|[', '|]'],
            $v
        );

        $lines = [];

        foreach ($skips as $id => $reason) {
            [$class, $name] = explode('::', $id, 2);

            $lines[] = sprintf(
                "##teamcity[testStarted name='%s' locationHint='php_qn:///tmp/X.php::\\%s::%s' flowId='1']",
                $escape($name),
                $class,
                $escape($name)
            );
            $lines[] = sprintf(
                "##teamcity[testIgnored name='%s' message='%s' duration='1' flowId='1']",
                $escape($name),
                $escape((string) $reason)
            );
            $lines[] = sprintf("##teamcity[testFinished name='%s' duration='1' flowId='1']", $escape($name));
        }

        $path = $this->workspace . '/teamcity-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }

    /** @return array{0:int,1:string} exit code and combined output */
    private function invoke(string $junit, string $manifest, ?string $teamcity = null): array
    {
        $command = sprintf(
            '%s %s %s %s%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->script()),
            escapeshellarg($junit),
            escapeshellarg($manifest),
            $teamcity === null ? '' : ' ' . escapeshellarg($teamcity)
        );

        $output = [];
        $code   = 0;
        exec($command, $output, $code);

        return [$code, implode("\n", $output)];
    }

    // -----------------------------------------------------------------------------------------
    // THE BASELINE: a log that matches passes.
    // -----------------------------------------------------------------------------------------
    public function test_a_log_matching_the_manifest_passes(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known defect at Foo.php:1']],
            ['Tests\Feature\B::test_two' => ['blocked_on' => 'store_wallets']]
        );

        $junit = $this->junit([
            'Tests\Feature\A::test_one' => ['failure' => 'boom'],
            'Tests\Feature\B::test_two' => ['skipped' => 'BLOCKED: store_wallets has no migration'],
            'Tests\Feature\C::test_ok'  => null,
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(0, $code, "A matching log must pass. Output:\n" . $output);
        $this->assertStringContainsString('matches the manifest exactly', $output);
    }

    // -----------------------------------------------------------------------------------------
    // ADDITIVE CHANGE MUST NOT REDDEN THE GATE.
    //
    // WHY THIS IS A TEST AND NOT A COMMENT. In the cycle this was written for, four agents were
    // adding tests and three were adding new 403 denials to the same branch. The gate has to stay
    // EXACT on failures and skips -- a new failure or a new skip must still redden it -- while
    // being completely indifferent to new PASSING tests. If those two properties were ever in
    // tension, the pressure would be to relax the exact half, and the project has already lost
    // this argument once: `continue-on-error` on the Feature suite was exactly that relaxation.
    //
    // The property holds because minimum_testcases is a FLOOR, compared with `<`, and because
    // every other comparison in the script is a set operation keyed on test identity. The counts
    // the script prints -- "failures observed : 8 (manifest declares 8)" -- are NOTICES. They
    // are never compared. These two tests pin that.
    // -----------------------------------------------------------------------------------------
    public function test_adding_hundreds_of_passing_tests_does_not_change_the_verdict(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known defect at Foo.php:1']],
            ['Tests\Feature\B::test_two' => ['blocked_on' => 'store_wallets']],
            floor: 1000
        );

        $cases = [
            'Tests\Feature\A::test_one' => ['failure' => 'boom'],
            'Tests\Feature\B::test_two' => ['skipped' => 'BLOCKED: store_wallets has no migration'],
        ];

        [$atFloor, $atFloorOut] = $this->invoke($this->junit($cases, padding: 998), $manifest);
        [$wayOver, $wayOverOut] = $this->invoke($this->junit($cases, padding: 2500), $manifest);

        $this->assertSame(0, $atFloor, "Exactly at the floor must pass. Output:\n" . $atFloorOut);
        $this->assertSame(
            0,
            $wayOver,
            "1502 extra PASSING tests must not change anything: the floor is a minimum and every "
            . "other comparison is keyed on test identity. If this ever fails, someone has turned "
            . "a count into an assertion and adding a test now breaks the build. Output:\n" . $wayOverOut
        );
    }

    /**
     * THE OTHER HALF, in the same breath, so neither can be loosened alone: the same log that
     * passes with 1502 extra PASSING tests must FAIL the moment one of them fails or skips. The
     * floor's leniency buys nothing for a new red.
     */
    public function test_but_one_new_failure_or_skip_among_them_still_reddens_the_gate(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known defect at Foo.php:1']],
            ['Tests\Feature\B::test_two' => ['blocked_on' => 'store_wallets']],
            floor: 1000
        );

        $base = [
            'Tests\Feature\A::test_one' => ['failure' => 'boom'],
            'Tests\Feature\B::test_two' => ['skipped' => 'BLOCKED: store_wallets has no migration'],
        ];

        [$failureCode, $failureOut] = $this->invoke(
            $this->junit($base + ['Tests\Feature\New\DenialTest::test_a_403_is_returned' => ['failure' => 'expected 403, got 200']], padding: 2500),
            $manifest
        );

        $this->assertSame(1, $failureCode, "Output:\n" . $failureOut);
        $this->assertStringContainsString('NEW FAILURE, not in the manifest', $failureOut);
        $this->assertStringContainsString('Tests\Feature\New\DenialTest::test_a_403_is_returned', $failureOut);

        [$skipCode, $skipOut] = $this->invoke(
            $this->junit($base + ['Tests\Feature\New\DenialTest::test_a_403_is_returned' => ['skipped' => 'no table']], padding: 2500),
            $manifest
        );

        $this->assertSame(1, $skipCode, "Output:\n" . $skipOut);
        $this->assertStringContainsString('NEW SKIP, not in the manifest', $skipOut);
    }

    // -----------------------------------------------------------------------------------------
    // THE REGRESSION CASE.
    // -----------------------------------------------------------------------------------------
    public function test_one_undeclared_failure_fails_the_gate(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known']],
            []
        );

        $junit = $this->junit([
            'Tests\Feature\A::test_one' => ['failure' => 'boom'],
            'Tests\Feature\Z::test_new' => ['failure' => 'a brand new regression'],
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "An undeclared failure must fail the gate. Output:\n" . $output);
        $this->assertStringContainsString('NEW FAILURE', $output);
        $this->assertStringContainsString('Tests\Feature\Z::test_new', $output);
        // And the known one must NOT be reported as new.
        $this->assertStringNotContainsString('NEW FAILURE, not in the manifest: Tests\Feature\A::test_one', $output);
    }

    /**
     * THE CASE A COUNT CANNOT CATCH, and the reason the gate compares sets.
     *
     * One declared failure is fixed and one new failure appears. The TOTAL IS STILL ONE, so a
     * "fail unless failures == N" gate would pass this and let a regression through behind a
     * repair. The set comparison reports both halves.
     */
    public function test_a_fixed_known_failure_swapped_for_a_new_one_is_caught_although_the_count_is_unchanged(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known defect at Foo.php:1']],
            []
        );

        $junit = $this->junit([
            'Tests\Feature\A::test_one' => null,                                 // fixed
            'Tests\Feature\Z::test_new' => ['failure' => 'new regression'],      // appeared
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('DECLARED FAILURE NO LONGER FAILS', $output);
        $this->assertStringContainsString('Tests\Feature\A::test_one', $output);
        $this->assertStringContainsString('NEW FAILURE', $output);
        $this->assertStringContainsString('Tests\Feature\Z::test_new', $output);
    }

    public function test_a_known_failure_that_starts_passing_fails_the_gate_on_its_own(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known defect at Foo.php:1']],
            []
        );

        $junit = $this->junit(['Tests\Feature\A::test_one' => null], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('DECLARED FAILURE NO LONGER FAILS', $output);
    }

    // -----------------------------------------------------------------------------------------
    // SKIPS.
    // -----------------------------------------------------------------------------------------
    public function test_an_undeclared_skip_fails_the_gate(): void
    {
        $manifest = $this->manifest([], []);

        $junit = $this->junit([
            'Tests\Feature\S::test_skipped' => ['skipped' => 'not today'],
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('NEW SKIP', $output);
        $this->assertStringContainsString('A skipped test is NOT a passed test', $output);
    }

    public function test_a_declared_skip_that_stops_skipping_fails_the_gate(): void
    {
        $manifest = $this->manifest(
            [],
            ['Tests\Feature\S::test_skipped' => ['blocked_on' => 'store_wallets']]
        );

        $junit = $this->junit(['Tests\Feature\S::test_skipped' => null], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('DECLARED SKIP NO LONGER SKIPS', $output);
    }

    public function test_a_skip_whose_reason_no_longer_names_the_recorded_blocker_fails_the_gate(): void
    {
        $manifest = $this->manifest(
            [],
            ['Tests\Feature\S::test_skipped' => ['blocked_on' => 'store_wallets']]
        );

        // Still skipped, under the same name. A set comparison on names alone would accept this
        // and the project would be tolerating something new without any count moving.
        $junit = $this->junit([
            'Tests\Feature\S::test_skipped' => ['skipped' => ''],
        ], padding: 20);

        $teamcity = $this->teamcity([
            'Tests\Feature\S::test_skipped' => 'flaky on CI, revisit later',
        ]);

        [$code, $output] = $this->invoke($junit, $manifest, $teamcity);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('SKIP REASON CHANGED', $output);
        $this->assertStringContainsString('store_wallets', $output);
    }

    public function test_a_skip_whose_reason_still_names_the_recorded_blocker_passes(): void
    {
        $manifest = $this->manifest(
            [],
            ['Tests\Feature\S::test_skipped' => ['blocked_on' => 'store_wallets']]
        );

        $junit = $this->junit(['Tests\Feature\S::test_skipped' => ['skipped' => '']], padding: 20);

        $teamcity = $this->teamcity([
            'Tests\Feature\S::test_skipped' => 'BLOCKED: `store_wallets` is declared by no migration',
        ]);

        [$code, $output] = $this->invoke($junit, $manifest, $teamcity);

        $this->assertSame(0, $code, "Output:\n" . $output);
        $this->assertStringContainsString('skip reasons parsed  : 1', $output);
    }

    /**
     * THE REASON CHECK MUST NOT BE SILENTLY DISABLE-ABLE.
     *
     * The reasons live in a SECOND log, so forgetting --log-teamcity in the workflow would take
     * half the gate offline while CI stayed green. With require_reason_log set, that is a hard
     * failure.
     */
    public function test_a_manifest_requiring_the_reason_log_fails_when_it_is_not_supplied(): void
    {
        $manifest = $this->manifest(
            [],
            ['Tests\Feature\S::test_skipped' => ['blocked_on' => 'store_wallets']],
            requireReasonLog: true
        );

        $junit = $this->junit(['Tests\Feature\S::test_skipped' => ['skipped' => '']], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('require_reason_log', $output);
    }

    public function test_a_missing_teamcity_log_file_fails(): void
    {
        $manifest = $this->manifest([], [], requireReasonLog: true);

        $junit = $this->junit([], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest, $this->workspace . '/no-such-teamcity.txt');

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('TeamCity log not found', $output);
    }

    /**
     * A TeamCity log the parser cannot read at all must not pass as "all reasons verified".
     * This is the vacuity trap the reason check could most easily fall into: zero reasons parsed
     * means zero mismatches found.
     */
    public function test_an_unparseable_teamcity_log_fails_rather_than_verifying_nothing(): void
    {
        $manifest = $this->manifest(
            [],
            ['Tests\Feature\S::test_skipped' => ['blocked_on' => 'store_wallets']],
            requireReasonLog: true
        );

        $junit = $this->junit(['Tests\Feature\S::test_skipped' => ['skipped' => '']], padding: 20);

        $path = $this->workspace . '/garbage-teamcity.txt';
        file_put_contents($path, "this is not a teamcity log at all\nnor is this line\n");

        [$code, $output] = $this->invoke($junit, $manifest, $path);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('Parsed zero skips', $output);
    }

    // -----------------------------------------------------------------------------------------
    // ERRORS AND VACUITY.
    // -----------------------------------------------------------------------------------------
    public function test_an_error_fails_the_gate_even_when_failures_and_skips_match(): void
    {
        $manifest = $this->manifest(
            ['Tests\Feature\A::test_one' => ['cause' => 'known']],
            ['Tests\Feature\B::test_two' => ['blocked_on' => 'store_wallets']]
        );

        $junit = $this->junit([
            'Tests\Feature\A::test_one' => ['failure' => 'boom'],
            'Tests\Feature\B::test_two' => ['skipped' => 'store_wallets has no migration'],
            'Tests\Feature\E::test_err' => ['error' => 'Class "Foo" not found'],
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('ERRORED', $output);
        $this->assertStringContainsString('zero-errors baseline', $output);
    }

    public function test_a_truncated_log_fails_instead_of_passing_vacuously(): void
    {
        // Nothing failed and nothing skipped, so every set comparison is satisfied. Without the
        // floor this would be a GREEN gate over a run that never happened.
        $manifest = $this->manifest([], [], floor: 500);

        $junit = $this->junit(['Tests\Feature\A::test_one' => null], padding: 2);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('testcases are in the JUnit log', $output);
        $this->assertStringContainsString('Refusing to pass', $output);
    }

    public function test_a_missing_log_fails(): void
    {
        $manifest = $this->manifest([], []);

        [$code, $output] = $this->invoke($this->workspace . '/does-not-exist.xml', $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('JUnit log not found', $output);
    }

    public function test_an_unparseable_log_fails(): void
    {
        $manifest = $this->manifest([], []);

        $path = $this->workspace . '/truncated.xml';
        file_put_contents($path, "<?xml version=\"1.0\"?>\n<testsuites><testsuite><testcas");

        [$code, $output] = $this->invoke($path, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('could not be parsed as XML', $output);
    }

    public function test_a_missing_manifest_fails(): void
    {
        $junit = $this->junit([], padding: 20);

        [$code, $output] = $this->invoke($junit, $this->workspace . '/no-manifest.json');

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('Manifest not found', $output);
    }

    // -----------------------------------------------------------------------------------------
    // DATA SETS ARE PART OF THE IDENTITY.
    // -----------------------------------------------------------------------------------------
    public function test_two_data_sets_of_one_method_are_judged_separately(): void
    {
        $manifest = $this->manifest(
            [],
            [
                'Tests\Feature\T::test_rows with data set "wallets"' => ['blocked_on' => 'store_wallets'],
            ]
        );

        $junit = $this->junit([
            'Tests\Feature\T::test_rows with data set "wallets"' => ['skipped' => 'store_wallets has no migration'],
            // The SAME method, a different data set, newly skipped and not declared.
            'Tests\Feature\T::test_rows with data set "orders"'   => ['skipped' => 'cannot be bothered'],
        ], padding: 20);

        [$code, $output] = $this->invoke($junit, $manifest);

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('with data set "orders"', $output);
        $this->assertStringNotContainsString('NEW SKIP, not in the manifest: Tests\Feature\T::test_rows with data set "wallets"', $output);
    }

    public function test_nested_testsuites_are_walked(): void
    {
        // PHPUnit nests <testsuite> per directory and per class. A checker that only looked one
        // level deep would see nothing in a real log and pass vacuously.
        $path = $this->workspace . '/nested.xml';
        $filler = '';
        for ($i = 0; $i < 20; $i++) {
            $filler .= sprintf('<testcase name="f%d" class="Tests\F" assertions="1" time="0.01"/>', $i);
        }

        file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<testsuites>
  <testsuite name="Feature">
    <testsuite name="Tests\\Feature\\Deep">
      <testsuite name="Tests\\Feature\\Deep\\DeeperTest">
        <testcase name="test_buried" class="Tests\\Feature\\Deep\\DeeperTest" assertions="1" time="0.1">
          <failure>buried failure</failure>
        </testcase>
      </testsuite>
    </testsuite>
    {$filler}
  </testsuite>
</testsuites>
XML);

        [$code, $output] = $this->invoke($path, $this->manifest([], []));

        $this->assertSame(1, $code, "A failure nested three levels down must still be seen. Output:\n" . $output);
        $this->assertStringContainsString('Tests\Feature\Deep\DeeperTest::test_buried', $output);
    }

    // -----------------------------------------------------------------------------------------
    // THE COMMITTED MANIFEST ITSELF.
    // -----------------------------------------------------------------------------------------
    public function test_the_committed_manifest_is_valid_and_declares_the_recorded_counts(): void
    {
        $this->assertFileExists($this->realManifestPath());

        $manifest = json_decode((string) file_get_contents($this->realManifestPath()), true);

        $this->assertIsArray($manifest, 'The committed manifest is not valid JSON: ' . json_last_error_msg());

        // -------------------------------------------------------------------------------------
        // THE SET, BY NAME -- NOT THE COUNT.
        //
        // This used to be assertCount(8) and assertCount(17). Two problems with a count, and the
        // second one matters in a cycle where four agents are adding tests and three are adding
        // new 403 denials at once:
        //
        //   * A COUNT IS WEAKER. Eight is still eight when one accepted failure is quietly
        //     retired and a different one is parked in its place. That is the precise scenario
        //     assert-known-test-outcomes.php compares names to catch, and the test covering the
        //     committed manifest was checking it with the one method that cannot see it.
        //   * A COUNT CANNOT SAY WHAT TO DO. "no longer declares exactly 8" tells the agent who
        //     tripped it nothing about which entry moved. The names below make the diff the
        //     failure message.
        //
        // ADDING PASSING TESTS CANNOT TRIP THIS. These lists describe the manifest file, not the
        // run: a new test that passes is in neither list and changes neither. What trips it is a
        // change to the ACCEPTED-OUTCOME RECORD itself, which is exactly when a human should be
        // looking -- and the gate stays EXACT, so a new failure or a new skip still reddens CI.
        //
        // IF YOU ARE HERE BECAUSE THIS TEST WENT RED: the manifest and these lists disagree. Fix
        // whichever is wrong, in the SAME commit, and do not delete an entry to get green. An
        // entry leaving expected_failures means the underlying defect was fixed; prove that, do
        // not assume it.
        // -------------------------------------------------------------------------------------
        // SIX ENTRIES REMOVED 2026-10-17, and the proof this list demands was produced before
        // they went. NEW-ADDON-SCHEMA-02 is fixed in app/Providers/PackageServiceProvider.php,
        // which registers each addon's real on-disk migration directory from the loader, so the
        // six stranded LandingPage migrations run and `owner_menu_settings` exists. The six
        // guest-screen tests were then measured passing -- twice, once in a targeted run and
        // once in the full Feature suite -- and the suite's declared failures fell 8 -> 2 with
        // the skip set unchanged. The fix is in app/, NOT in guard-protected packages/workdo/,
        // which is what the deleted entries recorded as the blocker.
        //
        // ONE MORE ENTRY REMOVED 2026-11-20, and the proof this list demands was produced before
        // it went. ProfileTest::test_profile_page_is_displayed named the required fix in its own
        // manifest entry -- a null-store guard at HomeController.php:610 and :612 -- and
        // `getThemeUrl()` now returns null for a null or slug-less store, which covers both
        // branches by returning before either is reached. Measured BOTH ways, because "it passes
        // now" is a weaker claim than "this fix is why": with the guard the test passes, with it
        // reverted it fails. The nine other files that reference the defect were run too (109
        // passed) and the only test that reddened was the one designed to --
        // AddonMigrationStrandingTest::test_the_profile_page_failure_is_not_this_bug, which
        // asserted the 500 persisted and which its own failure message said to retire if it ever
        // went green. It is retired in the same commit, and the behaviour is covered positively by
        // ProfileTest and by tests/Feature/Ui/StorelessChromeRendersTest.
        //
        // WHY IT WAS FIXED NOW rather than earlier: P5-7 added the platform operator's
        // cross-tenant screen, the first surface designed to work for a principal who resolves no
        // store. Every earlier screen could route around the defect, and StoreFinanceController
        // did exactly that while recording twice that the shared chrome was a 500 for a storeless
        // principal and that fixing it was not finance's to do.
        //
        // AND THE LAST ONE REMOVED 2026-11-26, with the proof this list demands produced before it
        // went. RegistrationTest::test_new_users_can_register was the seeder fixture gap that
        // exposed silent role-assignment tolerance, and its own `owner` field named the decision
        // the fix had to make: 'a null guard plus a decision about what to do when the role is
        // absent (the half-provisioned row should not survive)'. GAP-014 made it. The admin-role
        // lookup moved ABOVE the first write in RegisteredUserController::store, so a missing role
        // refuses the registration instead of committing a merchant with a store, a session and no
        // permissions -- measured before the change as 302, authenticated, users +1, stores +1,
        // store_wallets +1, role_user 0. Measured BOTH ways: with the fix the test passes, with it
        // reverted it fails. The three other files that drive POST /register or describe this entry
        // were run and corrected in the same change.
        //
        // THE FAILURE SET IS NOW EMPTY, AND THAT IS A RATCHET POSITION, NOT AN INVITATION. An
        // empty list means the next red test is a REGRESSION until somebody proves otherwise --
        // which is exactly what the manifest's own README says and what this assertion enforces in
        // both directions. THE SKIP SET IS NOW EMPTY TOO, as of 2026-12-06 -- see below.
        $expectedFailureIds = [];

        // GATE F CLOSED ON 2026-11-02, so SIXTEEN of the seventeen entries that used to be in
        // this list are gone. They are deleted from this list and from the manifest in the same
        // commit, which is what the gate requires rather than permits: it asserts the declared set
        // in BOTH directions, so a listed skip that stops skipping fails CI until the entry is
        // removed. Deleting them is the opposite of rebaselining.
        //
        // What closed them: all 15 SCHEMA-01 tables and all 3 columns now have migrations whose
        // structure was MEASURED from information_schema on a restored copy of the production dump
        // and recorded in docs/GATE-F-VERIFIED-SCHEMA.md section 2. The seven financial skips
        // became nine real tests in FinancialSurfaceCoverageTest (22 tests, 120 assertions, 0
        // skips), and the nine conditional ones now run.
        //
        // AND THE SEVENTEENTH WENT ON 2026-12-06, with the proof this list demands produced
        // before it went -- so BOTH SETS ARE NOW EMPTY. The entry was
        // CustomerAccountBoundaryTest::test_an_anonymous_visitor_is_not_gated_out_of_newsletter_signup,
        // recorded as blocked on the undeclared COLUMN `newsletters.user_id`, whose type "was
        // never measured" and whose remedy the entry gave as measuring it on a restored
        // production copy. `P01-LEDGER-MIG-04` MEASURED THAT THE REMEDY WAS AIMED AT THE WRONG
        // THING, which is why no GATE F guess was needed to close it: `newsletters` ALREADY
        // declares `customer_id` and `store_id`; `NewsletterController::store()` -- the endpoint
        // the storefront themes actually post to -- already writes both; `NewsletterDataTable`
        // and `NewsletterExport` read only those columns; and `user_id` occurred NOWHERE in the
        // codebase except the one assignment in `AccountProfileController::add_newsletter`, which
        // is the line that made the insert fail. That assignment now writes `customer_id` (0 for
        // an anonymous visitor, as a guest order does) and `store_id` when the shopper's row
        // names one. So the column was never needed, nothing was declared on a guess, and the
        // skip is deleted here and from the manifest in the same commit -- which this gate
        // requires rather than permits.
        //
        // Measured BOTH ways, because "it passes now" is the weaker claim: with the fix the test
        // passes (CustomerAccountBoundaryTest, 51 passed) and with the assignment reverted to
        // `user_id` it fails on the insert. `NewsletterSubscribeGuardTest` was re-pointed to the
        // declared columns in the same change and its own premise test now asserts that `user_id`
        // stays UNDECLARED -- so a future migration that quietly adds the column reddens a test
        // instead of passing silently.
        $expectedSkipIds = [];

        $declaredFailures = array_keys($manifest['expected_failures']);
        $declaredSkips    = array_keys($manifest['expected_skips']);

        sort($expectedFailureIds);
        sort($declaredFailures);
        sort($expectedSkipIds);
        sort($declaredSkips);

        $this->assertSame(
            $expectedFailureIds,
            $declaredFailures,
            "The committed manifest's accepted-failure SET is not the recorded one.\n"
            . "  ADDED to the manifest    : " . implode(', ', array_diff($declaredFailures, $expectedFailureIds)) . "\n"
            . "  REMOVED from the manifest: " . implode(', ', array_diff($expectedFailureIds, $declaredFailures)) . "\n"
            . 'The MEASURED Feature baseline is now 0 failures / 0 errors / 0 skips -- 8 '
            . 'failures and 17 skips originally: '
            . 'the six NEW-ADDON-SCHEMA-02 page renders were fixed in '
            . 'app/Providers/PackageServiceProvider.php and their entries deleted, leaving two '
            . 'real defects in app/. If an entry genuinely belongs here now, add it to BOTH this list '
            . 'and the manifest in the same commit, with the file:line of its cause. If one was '
            . 'fixed, delete it from both -- and the gate will then fail if the test still fails, '
            . 'which is the point.'
        );

        $this->assertSame(
            $expectedSkipIds,
            $declaredSkips,
            "The committed manifest's accepted-skip SET is not the recorded one.\n"
            . "  ADDED to the manifest    : " . implode(', ', array_diff($declaredSkips, $expectedSkipIds)) . "\n"
            . "  REMOVED from the manifest: " . implode(', ', array_diff($expectedSkipIds, $declaredSkips)) . "\n"
            . 'NO entry remains. Sixteen were GATE F and were deleted on 2026-11-02 when the '
            . 'fifteen tables gained measured migrations; the seventeenth was the '
            . 'newsletters.user_id skip, deleted on 2026-12-06 when P01-LEDGER-MIG-04 made the '
            . 'handler write the columns the table already declares. An EMPTY set is a ratchet '
            . 'position, not an invitation: a skipped test is NOT a passed test, and a NEW skip '
            . 'is not something to park here to get green.'
        );

        // Every entry must carry its evidence. A bare name in this file would be an accepted
        // failure with no recorded reason, which is how a parking lot starts.
        foreach ($manifest['expected_failures'] as $id => $entry) {
            $this->assertIsArray($entry, "Failure entry {$id} must be an object.");
            $this->assertArrayHasKey('cause', $entry, "Failure entry {$id} has no 'cause'.");
            $this->assertArrayHasKey('owner', $entry, "Failure entry {$id} has no 'owner'.");
            $this->assertNotSame('', trim((string) $entry['cause']), "Failure entry {$id} has an empty cause.");
        }

        foreach ($manifest['expected_skips'] as $id => $entry) {
            $this->assertIsArray($entry, "Skip entry {$id} must be an object.");
            $this->assertArrayHasKey('blocked_on', $entry, "Skip entry {$id} has no 'blocked_on'.");
            $this->assertNotSame('', trim((string) $entry['blocked_on']), "Skip entry {$id} names no blocker.");
        }
    }

    public function test_the_committed_manifest_requires_the_reason_log(): void
    {
        $manifest = json_decode((string) file_get_contents($this->realManifestPath()), true);

        $this->assertTrue(
            (bool) ($manifest['require_reason_log'] ?? false),
            'The committed manifest no longer requires the TeamCity reason log, so the CI gate '
            . 'would check only WHICH tests skip and not WHY -- and would say so in a notice '
            . 'nobody reads instead of failing. Set require_reason_log back to true.'
        );
    }

    public function test_the_real_script_accepts_a_log_built_from_the_real_manifest(): void
    {
        $manifest = json_decode((string) file_get_contents($this->realManifestPath()), true);

        $cases    = [];
        $reasons  = [];

        foreach (array_keys($manifest['expected_failures']) as $id) {
            $cases[$id] = ['failure' => 'synthesised failure for the gate self-test'];
        }

        foreach ($manifest['expected_skips'] as $id => $entry) {
            $cases[$id] = ['skipped' => ''];
            // Include the recorded blocker so the reason check is exercised against the real
            // tokens, not a placeholder.
            $reasons[$id] = 'BLOCKED: ' . $entry['blocked_on'] . ' is declared by no migration';
        }

        $junit = $this->junit($cases, padding: (int) $manifest['minimum_testcases']);

        [$code, $output] = $this->invoke(
            $junit,
            $this->realManifestPath(),
            $this->teamcity($reasons)
        );

        $this->assertSame(
            0,
            $code,
            "The committed manifest and the committed script disagree, which would make the CI "
            . "gate fail for a reason unrelated to the suite. Output:\n" . $output
        );
    }

    /**
     * And the real manifest must reject a log where one declared skip has been retargeted. Run
     * over every skip entry so no recorded blocker token is a dead letter.
     */
    #[DataProvider('committedSkipIds')]
    public function test_the_real_manifest_rejects_a_retargeted_skip(string $retargeted): void
    {
        $manifest = json_decode((string) file_get_contents($this->realManifestPath()), true);

        if ($retargeted === '') {
            // The sentinel set -- see committedSkipIds(). There is no declared skip to retarget,
            // so the premise is asserted directly instead of the case vanishing.
            $this->assertSame(
                [],
                array_keys($manifest['expected_skips'] ?? []),
                'The manifest declares a skip again, so the sentinel data set should not have '
                . 'been produced. Re-read committedSkipIds().'
            );

            return;
        }

        $cases   = [];
        $reasons = [];

        foreach (array_keys($manifest['expected_failures']) as $id) {
            $cases[$id] = ['failure' => 'synthesised'];
        }

        foreach ($manifest['expected_skips'] as $id => $entry) {
            $cases[$id]   = ['skipped' => ''];
            $reasons[$id] = $id === $retargeted
                ? 'temporarily disabled, will look at it later'
                : 'BLOCKED: ' . $entry['blocked_on'];
        }

        $junit = $this->junit($cases, padding: (int) $manifest['minimum_testcases']);

        [$code, $output] = $this->invoke($junit, $this->realManifestPath(), $this->teamcity($reasons));

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('SKIP REASON CHANGED', $output);
        $this->assertStringContainsString($retargeted, $output);
    }

    /**
     * THE SAME SENTINEL AS committedFailureIds(), AND FOR THE SAME MEASURED REASON.
     *
     * `expected_skips` became EMPTY on 2026-12-06 when its last entry was deleted for passing,
     * which this gate requires. PHPUnit treats a provider that returns no sets as an ERROR, so
     * emptying the manifest ERRORED the very test that proves the manifest is right -- measured:
     * *"The data provider specified for ...::test_the_real_manifest_rejects_a_retargeted_skip is
     * invalid / Empty data set provided by data provider"*. A conditional skip is the worse
     * alternative: this suite's declared outcome set is asserted in both directions, so a new
     * skip would itself have to be declared, i.e. closing one accepted skip by opening another.
     *
     * The sentinel makes the empty case ASSERT its own premise. The moment a skip is declared
     * again the real ids are yielded and the retargeting check resumes with no further edit.
     */
    public static function committedSkipIds(): array
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/.github/known-test-outcomes.json'),
            true
        );

        $sets = [];

        foreach (array_keys($manifest['expected_skips'] ?? []) as $id) {
            $sets[$id] = [$id];
        }

        if ($sets === []) {
            $sets['(the manifest declares no skips)'] = [''];
        }

        return $sets;
    }

    /**
     * And the complement: the real manifest must REJECT a log that is missing any single one of
     * its declared failures. Run across every entry so no single row can be a dead letter.
     */
    #[DataProvider('committedFailureIds')]
    public function test_the_real_manifest_rejects_a_log_missing_one_declared_failure(string $missing): void
    {
        $manifest = json_decode((string) file_get_contents($this->realManifestPath()), true);

        if ($missing === '') {
            // The sentinel set -- see committedFailureIds(). There is nothing to remove from the
            // log, so the premise is asserted directly instead.
            $this->assertSame(
                [],
                array_keys($manifest['expected_failures'] ?? []),
                'The manifest declares a failure again, so the sentinel data set should not have '
                . 'been produced. Re-read committedFailureIds().'
            );

            return;
        }

        $cases   = [];
        $reasons = [];

        foreach (array_keys($manifest['expected_failures']) as $id) {
            $cases[$id] = $id === $missing ? null : ['failure' => 'synthesised'];
        }

        // Every skip is correct and its reason names the recorded blocker, so the ONLY thing
        // wrong with this log is the one missing failure -- which is what makes the assertion
        // below attributable rather than merely true.
        foreach ($manifest['expected_skips'] as $id => $entry) {
            $cases[$id]   = ['skipped' => ''];
            $reasons[$id] = 'BLOCKED: ' . $entry['blocked_on'];
        }

        $junit = $this->junit($cases, padding: (int) $manifest['minimum_testcases']);

        [$code, $output] = $this->invoke($junit, $this->realManifestPath(), $this->teamcity($reasons));

        $this->assertSame(1, $code, "Output:\n" . $output);
        $this->assertStringContainsString('DECLARED FAILURE NO LONGER FAILS', $output);
        $this->assertStringContainsString($missing, $output);
        $this->assertStringNotContainsString('SKIP REASON CHANGED', $output);
        $this->assertStringNotContainsString('NEW FAILURE', $output);
    }

    /**
     * THE SENTINEL EXISTS BECAUSE AN EMPTY PROVIDER IS AN ERROR, NOT A PASS.
     *
     * `expected_failures` became EMPTY on 2026-11-26 when its last entry was deleted for passing,
     * which this gate requires. PHPUnit treats a data provider that returns no sets as an ERROR,
     * and this suite's zero-errors property is enforced unconditionally -- so an empty manifest
     * would have broken the run that proves the manifest is right. A conditional skip was the
     * other option and is worse: CLAUDE.md records that the declared outcome set is asserted in
     * both directions, so a new skip would have had to be declared too.
     *
     * The sentinel makes the empty case ASSERT its own premise instead of vanishing: the case
     * below checks that the manifest really declares no failures. The moment one is declared
     * again, the real ids are yielded and the complement check resumes with no further edit.
     */
    public static function committedFailureIds(): array
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/.github/known-test-outcomes.json'),
            true
        );

        $sets = [];

        foreach (array_keys($manifest['expected_failures'] ?? []) as $id) {
            $sets[$id] = [$id];
        }

        if ($sets === []) {
            $sets['(the manifest declares no failures)'] = [''];
        }

        return $sets;
    }
}
