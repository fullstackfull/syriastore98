<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\TestCase;

/**
 * `set-admin-preview-state.php` WAS THE ONE WRITE TOOL OF ITS FAMILY WITH NO GUARD.
 * =================================================================================================
 *
 * `P2.5-SAFETY-W` put `Tests\Support\DevFixtureDatabaseGuard` in front of every dev tool under
 * `docs/development/phase-2.5/tools/` that WRITES, because each resolved its target purely from the
 * environment and carried only a comment saying which environment to pass. Six tools call it.
 *
 * `docs/development/phase-2/tools/set-admin-preview-state.php` did not, and it is the most-called
 * write tool in the repository: thirty-odd harnesses execute it, once per combination, and it
 *
 *   - UPDATES or CREATES two `settings` rows (`cust_darklayout`, `SITE_RTL`),
 *   - WRITES `users.language` on the principal it is handed,
 *   - and calls `Cache::flush()`.
 *
 * Run with no database environment it fell through to `.env`, which on a developer's machine or a
 * server points at the real MySQL. It would then have changed a REAL user's interface language and
 * the store's dark-mode setting, flushed the application cache, and printed a success line. Its own
 * docblock is explicit that the row is "created when it is absent", so the failure mode is not even
 * limited to rows that already exist.
 *
 * The three rules are the guard's, not this file's: every environment source is checked rather than
 * the first one present (an `export` survives in `$_SERVER` alone and Laravel reads `$_SERVER`
 * first); the target must be sqlite AND a known dev fixture by filename; and the file must already
 * exist, because a tool that CREATES a database has written nowhere and will say it succeeded.
 *
 * WHAT IS ASSERTED HERE IS THE WIRING, WHICH `DevFixtureDatabaseGuardTest` CANNOT SEE. That file
 * proves the guard's LOGIC with literals against a pure function -- the only safe way to test a
 * guard whose failure mode is writing to the wrong database. Whether a given tool actually CALLS
 * it, before the application boots, is a different question, and `verify-dev-fixture-write-guard.sh`
 * answers it for the other three by driving the real executables against the real fixture. That
 * script needs `database/p2dev.sqlite` to exist and so cannot be a test.
 *
 * These cases need no fixture, because every one of them is a REFUSAL plus one positive control
 * that is allowed to fail LATER for its own reasons. `TestCase`, not `Tests\TestCase`: nothing here
 * boots the application or opens a connection in-process.
 */
final class PreviewStateToolRefusesAnUnsafeEnvironmentTest extends TestCase
{
    private const TOOL = 'docs/development/phase-2/tools/set-admin-preview-state.php';

    private string $tmp = '';

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            exec('rm -rf ' . escapeshellarg($this->tmp));
        }

        parent::tearDown();
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function tmpDir(): string
    {
        if ($this->tmp === '') {
            $this->tmp = sys_get_temp_dir() . '/ss-preview-state-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($this->tmp, 0775, true);
        }

        return $this->tmp;
    }

    /**
     * @param array<string,string|null> $env null UNSETS the variable, so "no environment at all" is
     *                                       expressible rather than approximated
     * @return array{0:int,1:string}
     */
    private function tool(array $env, array $args = ['1', 'dark', 'rtl', 'ar', 'merchant@example.test']): array
    {
        $command = 'env';

        foreach ($env as $name => $value) {
            $command .= $value === null
                ? ' -u ' . escapeshellarg($name)
                : ' ' . escapeshellarg($name . '=' . $value);
        }

        $command .= ' ' . escapeshellcmd('php') . ' ' . escapeshellarg($this->root() . '/' . self::TOOL);

        foreach ($args as $a) {
            $command .= ' ' . escapeshellarg($a);
        }

        $output = [];
        $status = 0;
        exec($command . ' 2>&1', $output, $status);

        return [$status, implode("\n", $output)];
    }

    private function assertRefused(array $env, string $fragment, ?array $args = null): string
    {
        [$status, $out] = $args === null ? $this->tool($env) : $this->tool($env, $args);

        $this->assertNotSame(0, $status, "the tool exited 0; it did not refuse:\n" . $out);
        $this->assertStringContainsString($fragment, $out);

        return $out;
    }

    public function test_the_premise_php_runs_and_the_tool_is_where_this_file_says(): void
    {
        $output = [];
        $status = 0;
        exec(escapeshellcmd('php') . ' --version 2>&1', $output, $status);

        $this->assertSame(0, $status, '`php` did not run, so every case in this file would measure nothing.');
        $this->assertFileExists($this->root() . '/' . self::TOOL);
    }

    // -------------------------------------------------------------------------------------------
    // RULE 3a -- an empty environment is REFUSED rather than allowed to reach .env
    // -------------------------------------------------------------------------------------------

    public function test_it_refuses_when_no_environment_source_names_a_database(): void
    {
        $this->assertRefused(
            ['DB_CONNECTION' => null, 'DB_DATABASE' => null],
            'no environment source names a database'
        );
    }

    // -------------------------------------------------------------------------------------------
    // RULE 1 + 2 -- every source must say something safe, and the filename must be a known fixture
    // -------------------------------------------------------------------------------------------

    public function test_it_refuses_a_real_database_connection(): void
    {
        $fixture = $this->tmpDir() . '/p2dev.sqlite';
        touch($fixture);

        $this->assertRefused(
            ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => $fixture],
            "not 'sqlite'"
        );
    }

    public function test_it_refuses_a_sqlite_file_that_is_not_a_known_dev_fixture(): void
    {
        $other = $this->tmpDir() . '/database.sqlite';
        touch($other);

        $this->assertRefused(
            ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $other],
            'is not a known development fixture'
        );
    }

    // -------------------------------------------------------------------------------------------
    // RULE 3b -- the fixture must ALREADY exist; this tool does not create a database
    // -------------------------------------------------------------------------------------------

    public function test_it_refuses_a_fixture_path_that_does_not_exist_and_creates_nothing(): void
    {
        $absent = $this->tmpDir() . '/p2dev.sqlite';

        $this->assertRefused(
            ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $absent],
            'which does not exist'
        );

        $this->assertFileDoesNotExist($absent, 'the tool CREATED the database it refused to use');
    }

    // -------------------------------------------------------------------------------------------
    // It refuses BEFORE the application boots, which is what makes the refusal write-free
    // -------------------------------------------------------------------------------------------

    public function test_the_refusal_happens_before_the_application_boots(): void
    {
        $out = $this->assertRefused(
            ['DB_CONNECTION' => null, 'DB_DATABASE' => null],
            'no environment source names a database'
        );

        // The tool's own success line, and the usage banner it prints for bad arguments, both come
        // from after the guard. Neither may appear: the guard runs first, so nothing was written
        // and nothing was even looked up.
        $this->assertStringNotContainsString('users.language=', $out);
        $this->assertStringNotContainsString('cust_darklayout=', $out);
        $this->assertStringNotContainsString('no user ', $out);
    }

    // -------------------------------------------------------------------------------------------
    // POSITIVE CONTROL. Without it a guard that refused EVERYTHING would satisfy every case above,
    // and thirty harnesses would be silently dead rather than safe.
    // -------------------------------------------------------------------------------------------

    public function test_the_documented_environment_gets_past_the_guard(): void
    {
        // A fixture that EXISTS and is named correctly. It is an empty file, so the tool is
        // expected to fail afterwards on a missing `users` table -- that failure is downstream of
        // the guard and is the proof that the guard let it through.
        $fixture = $this->tmpDir() . '/p2dev.sqlite';
        touch($fixture);

        [, $out] = $this->tool([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $fixture,
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ]);

        $this->assertStringNotContainsString(
            'REFUSING TO WRITE',
            $out,
            'the guard refuses the DOCUMENTED environment too, so every harness that drives this tool is dead'
        );
    }

    /**
     * A FAILURE AFTER THE BOOT MUST BE A NON-ZERO EXIT, and it was not.
     *
     * MEASURED 2026-12-01: `no such table: users` printed a Symfony error block and exited **0**,
     * because `HandleExceptions::bootstrap()` installs a handler that RENDERS a fatal and leaves
     * the status alone. So `execFileSync` returned normally and every caller treated a tool that
     * had written nothing as a tool that had set the theme, direction and language -- and then
     * measured whatever state the fixture happened to be in, under the label it had asked for.
     */
    public function test_a_failure_after_the_boot_is_a_non_zero_exit(): void
    {
        $fixture = $this->tmpDir() . '/p2dev.sqlite';
        touch($fixture);                      // named correctly, present, and EMPTY: no `users`

        [$status, $out] = $this->tool([
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $fixture,
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ]);

        $this->assertNotSame(
            0,
            $status,
            "the tool exited 0 having written nothing; a caller's execFileSync does not throw:\n" . $out
        );
        $this->assertStringContainsString('nothing is guaranteed to have been written', $out);
    }
}
