<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P05-06` RESIDUAL — THE SCREEN AUDIT MUST NOT WRITE INTO ANOTHER CHECKOUT'S FIXTURE.
 * =================================================================================================
 *
 * `docs/development/phase-2.5/tools/audit-merchant-screens.cjs` is the instrument that computes the
 * compositing contrast figures `P05-06` and `P05-16` cite. It had two properties that together made
 * it unusable from a git worktree, and the second one is the dangerous half:
 *
 *   1. `const REPO = '/home/user/syriastore98'` — a CONSTANT. Every path it derives (the preview
 *      state tool it executes, and the `DB_DATABASE` it hands that tool) pointed at ONE checkout
 *      whichever checkout the harness was started from.
 *
 *   2. `set-admin-preview-state.php` rewrites the principal's theme, direction and language and
 *      flushes the cache, ONCE PER COMBINATION, in the middle of the run. So a run started from a
 *      parallel worktree did not merely measure the wrong tree: it mutated the shared fixture that
 *      every other concurrent lane reads, four times, and then "restored" it to light/ltr/en.
 *
 * Both halves were recorded in prose — `measure-shared-chrome.cjs`'s docblock names the hard-coded
 * constant explicitly — and prose is what this project's own directive says is not a control.
 *
 * WHAT IS ASSERTED HERE, and why each case is executable rather than a source match. The harness is
 * driven for real, through `--check`, which runs the whole preflight and prints what it resolved
 * WITHOUT launching a browser. That is what makes the refusals testable in an environment with no
 * Playwright, no dev server and no fixture — which is every environment this suite runs in.
 *
 * `--check` DELIBERATELY DOES NOT TAKE THE LOCK. A mode that acquired it would make the check
 * itself the thing that blocks the next harness, and two `--check` runs racing would report each
 * other. It reports whether the lock is free; only a real run holds it.
 *
 * THE LOCK IS NEVER STOLEN, not even when the recorded pid is dead. A crashed run leaves the
 * fixture in whatever theme/direction/language it was mid-way through, so "the holder is gone"
 * does NOT mean "the fixture is in its default state". The refusal names the path and prints the
 * one command that clears it, and a human decides.
 *
 * This class extends PHPUnit's `TestCase`, not `Tests\TestCase`: it boots no application and opens
 * no database connection. Nothing here can reach a real fixture even if it is wrong — every case
 * drives a throwaway tree under the system temporary directory.
 */
final class MerchantScreenAuditIsRunnableFromAWorktreeTest extends TestCase
{
    use StripsSourceComments;

    private const HARNESS = 'docs/development/phase-2.5/tools/audit-merchant-screens.cjs';

    private string $fake = '';

    protected function tearDown(): void
    {
        if ($this->fake !== '' && is_dir($this->fake)) {
            exec('rm -rf ' . escapeshellarg($this->fake));
        }

        parent::tearDown();
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array{0:int,1:string} exit status, combined output */
    private function audit(array $args): array
    {
        $command = escapeshellcmd('node') . ' ' . escapeshellarg($this->root() . '/' . self::HARNESS);

        foreach ($args as $a) {
            $command .= ' ' . escapeshellarg($a);
        }

        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    /**
     * A tree with the two things the harness needs and nothing else: the state tool it executes and
     * the sqlite fixture it would point that tool at. Both are EMPTY files — the preflight asks
     * whether they are there, and a test that needed a real fixture could not run here at all.
     */
    private function fakeRepo(bool $withTool = true, bool $withFixture = true): string
    {
        $this->fake = sys_get_temp_dir() . '/ss-audit-preflight-' . getmypid() . '-' . bin2hex(random_bytes(4));

        mkdir($this->fake . '/docs/development/phase-2/tools', 0775, true);
        mkdir($this->fake . '/database', 0775, true);

        if ($withTool) {
            file_put_contents($this->fake . '/docs/development/phase-2/tools/set-admin-preview-state.php', "<?php\n");
        }

        if ($withFixture) {
            file_put_contents($this->fake . '/database/p2dev.sqlite', 'not a real database');
        }

        return $this->fake;
    }

    // -------------------------------------------------------------------------------------------
    // Premise. CLAUDE.md §3: a conditionally-skipped test would break the declared outcome set, so
    // an absent `node` is a FAILURE here rather than a skip.
    // -------------------------------------------------------------------------------------------

    public function test_the_premise_node_runs_and_the_harness_is_where_this_file_says(): void
    {
        $output = [];
        $status = 0;
        exec(escapeshellcmd('node') . ' --version 2>&1', $output, $status);

        $this->assertSame(0, $status, '`node` did not run, so every case in this file would measure nothing.');
        $this->assertMatchesRegularExpression('/^v\d+\./', trim($output[0] ?? ''));
        $this->assertFileExists($this->root() . '/' . self::HARNESS);
    }

    // -------------------------------------------------------------------------------------------
    // 1 -- the repository root is a PARAMETER
    // -------------------------------------------------------------------------------------------

    public function test_the_repository_root_is_a_parameter_and_a_complete_tree_passes_the_preflight(): void
    {
        $repo = $this->fakeRepo();

        [$status, $out] = $this->audit(['--check', '--repo', $repo]);

        $this->assertSame(0, $status, "the preflight refused a complete tree:\n" . $out);
        $this->assertStringContainsString($repo . '/database/p2dev.sqlite', $out);
        $this->assertStringContainsString($repo . '/docs/development/phase-2/tools/set-admin-preview-state.php', $out);
    }

    public function test_it_defaults_to_the_repository_it_lives_in_rather_than_one_checkout(): void
    {
        // No --repo. The default must be resolved from the harness's OWN location, so the paths it
        // reports belong to THIS checkout -- which is the whole of the worktree fix. A hard-coded
        // constant prints another tree's paths here and the assertion discriminates.
        [, $out] = $this->audit(['--check']);

        $this->assertStringContainsString($this->root() . '/database/p2dev.sqlite', $out);
    }

    // -------------------------------------------------------------------------------------------
    // 2 -- it refuses rather than measuring the wrong thing
    // -------------------------------------------------------------------------------------------

    public function test_it_refuses_a_tree_whose_dev_fixture_is_absent_and_will_not_create_one(): void
    {
        $repo = $this->fakeRepo(withFixture: false);

        [$status, $out] = $this->audit(['--check', '--repo', $repo]);

        $this->assertNotSame(0, $status, "a tree with no fixture was accepted:\n" . $out);
        $this->assertStringContainsString($repo . '/database/p2dev.sqlite', $out);
        $this->assertFileDoesNotExist(
            $repo . '/database/p2dev.sqlite',
            'the preflight CREATED the database it was asked about; an empty fixture measures nothing and reports success'
        );
    }

    public function test_it_refuses_a_tree_with_no_preview_state_tool(): void
    {
        $repo = $this->fakeRepo(withTool: false);

        [$status, $out] = $this->audit(['--check', '--repo', $repo]);

        $this->assertNotSame(0, $status, "a tree with no state tool was accepted:\n" . $out);
        // The REFUSAL must name it, not merely the resolved-paths block above -- which prints the
        // tool's path on every run and made an earlier version of this assertion vacuous.
        $this->assertStringContainsString(
            'the preview state tool is absent: ' . $repo . '/docs/development/phase-2/tools/set-admin-preview-state.php',
            $out
        );
    }

    /**
     * AN IGNORED FLAG IS THE MECHANISM BY WHICH THIS FILE'S OWN FIRST RED RUN REACHED A BROWSER.
     *
     * `--check` handed to the version that did not know it was dropped on the floor, so the run
     * fell through to its defaults: it launched Chromium, drove the dev server on 127.0.0.1:8899
     * and executed `set-admin-preview-state.php` against another checkout. Measured, from inside
     * the attempt to demonstrate this test failing. The same shape swallows `--path` for `--paths`.
     */
    public function test_an_unrecognised_flag_is_refused_rather_than_run_with_the_defaults(): void
    {
        [$status, $out] = $this->audit(['--check', '--path', '/analytics']);

        $this->assertNotSame(0, $status, "an unknown flag was ignored and the run proceeded:\n" . $out);
        $this->assertStringContainsString('--path', $out);
        $this->assertStringContainsString('unrecognised flag', $out);
    }

    // -------------------------------------------------------------------------------------------
    // 3 -- the shared fixture is serialised, and a lock is never stolen
    // -------------------------------------------------------------------------------------------

    public function test_it_refuses_while_another_harness_holds_the_preview_state_lock(): void
    {
        $repo = $this->fakeRepo();
        $lock = $repo . '/database/p2dev.sqlite.lock';

        // A LIVE pid: this very process. `process.kill(pid, 0)` finds it, so the holder is current
        // rather than stale, and the refusal must say so.
        file_put_contents($lock, json_encode([
            'pid' => getmypid(),
            'repo' => $repo,
            'email' => 'merchant@example.test',
            'startedAt' => date('c'),
        ]));

        [$status, $out] = $this->audit(['--check', '--repo', $repo]);

        $this->assertNotSame(0, $status, "the harness ignored a held lock:\n" . $out);
        $this->assertStringContainsString($lock, $out);
        $this->assertStringContainsString((string) getmypid(), $out);
    }

    public function test_a_stale_lock_is_reported_as_stale_rather_than_silently_stolen(): void
    {
        $repo = $this->fakeRepo();
        $lock = $repo . '/database/p2dev.sqlite.lock';

        // A pid that cannot be running: above every /proc/sys/kernel/pid_max this project will meet.
        file_put_contents($lock, json_encode(['pid' => 2147483646, 'repo' => $repo]));

        [$status, $out] = $this->audit(['--check', '--repo', $repo]);

        $this->assertNotSame(0, $status, "a stale lock was stolen rather than reported:\n" . $out);
        $this->assertStringContainsString('stale', strtolower($out));
        $this->assertStringContainsString($lock, $out);
        $this->assertFileExists($lock, 'the harness DELETED a lock it did not take; a crashed run leaves the fixture mid-combination');
    }

    // -------------------------------------------------------------------------------------------
    // 4 -- a refusal writes nothing
    // -------------------------------------------------------------------------------------------

    public function test_no_refusal_writes_to_the_fixture_it_refused_to_use(): void
    {
        $repo = $this->fakeRepo();
        $fixture = $repo . '/database/p2dev.sqlite';
        $before = hash_file('sha256', $fixture);

        file_put_contents($repo . '/database/p2dev.sqlite.lock', json_encode(['pid' => getmypid()]));
        $this->audit(['--check', '--repo', $repo]);
        $this->audit(['--check', '--repo', $repo . '/nowhere']);

        $this->assertSame($before, hash_file('sha256', $fixture), 'a refusal wrote to the fixture');
    }

    // -------------------------------------------------------------------------------------------
    // 5 -- the refusal cannot depend on the browser being installed
    // -------------------------------------------------------------------------------------------

    public function test_playwright_is_required_lazily_so_a_refusal_runs_without_it(): void
    {
        $source = $this->sourceWithoutComments(self::HARNESS);

        $this->assertStringContainsString("require('playwright')", $source, 'the harness no longer loads Playwright at all');

        $lines = array_values(array_filter(
            explode("\n", $source),
            static fn (string $l): bool => str_contains($l, "require('playwright')")
        ));

        $this->assertNotSame([], $lines);

        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression(
                '/^\s+/',
                $line,
                'Playwright is required at the top level, so every refusal in this file needs a browser installed '
                . 'to be printed: ' . trim($line)
            );
        }
    }
}
