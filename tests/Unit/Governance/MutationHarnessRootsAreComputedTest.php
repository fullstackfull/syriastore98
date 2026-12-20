<?php

namespace Tests\Unit\Governance;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * TEN MUTATION HARNESSES WERE DEAD INSTRUMENTS, AND NOTHING COULD SEE IT.
 * =================================================================================================
 *
 * Measured 2026-12-16 over `tests/Support/bin/` and `tests/Support/Security/bin/`: ten scripts
 * assigned their repository root to the absolute path of a worktree — `/home/user/wt/int-khalti`,
 * `/home/user/wt/b-inv003`, `/home/user/wt/b-entitle`, `/home/user/wt/s-front`,
 * `/home/user/wt/l9-rec4` — and **all five of those directories had been deleted**. Each script used
 * the value only as `cwd=` and as the left half of an `os.path.join(...)`, so it could not run
 * anywhere at all: not in the main checkout, not in a new worktree, not in CI.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THAT IS WORSE THAN A FAILING HARNESS, AND WHY IT NEEDS A RATCHET RATHER THAN A SWEEP
 * -------------------------------------------------------------------------------------------------
 *
 * A harness is not registered anywhere, no suite executes it, and the documents that cite its score
 * go on citing it. `mutate-gap289-panel-switch-authority.py` is named as evidence in three of them.
 * So the failure is silent in both directions: the instrument cannot report, and the record cannot
 * tell that it did not.
 *
 * CLAUDE.md §3 records the identical class on the MySQL roster, and the lesson there is the sharp
 * one: four harnesses "printed a skip or a precondition banner against a running server", and a
 * reader concluded the container had no MySQL — *"the truth was that the script could not use the
 * one it had"*. The roster's repair was not to rewrite the rows but to make every harness measure
 * something and assert the zero. This test is that assertion for the harness directory.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE INSTRUMENT IS PYTHON'S OWN PARSER, NOT A REGEX, AND THE FIXTURE CASE PROVES IT RUNS
 * -------------------------------------------------------------------------------------------------
 *
 * A regex anchored on `^ROOT = '/` would be satisfied — or broken — by prose about the thing it
 * measures: this very docblock names five of the dead literals, and the auditing script's own
 * docstring names them too. CLAUDE.md §3 records that hazard **eight times, in three syntaxes**.
 * `tests/Support/bin/audit-harness-roots.py` therefore walks `ast.parse`'s module body, where a
 * docstring is a string and a comment does not exist.
 *
 * And because a census that finds nothing is indistinguishable from a census that cannot run,
 * `test_the_auditor_reports_a_root_it_is_shown()` hands the script a fixture directory containing
 * exactly the pattern and requires it to be named. Without that case, a typo in the auditor would
 * read as a clean repository forever.
 */
class MutationHarnessRootsAreComputedTest extends TestCase
{
    use StripsSourceComments;

    /** The two directories the project keeps executable evidence in. */
    private const DIRECTORIES = [
        'tests/Support/bin',
        'tests/Support/Security/bin',
    ];

    private const AUDITOR = 'tests/Support/bin/audit-harness-roots.py';

    /** Computed, not `base_path()`: this is a plain TestCase and boots no container. */
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array{0: int, 1: array<int, array<string, mixed>>, 2: int} [exit, offenders, scanned] */
    private function audit(array $directories): array
    {
        $command = sprintf(
            'cd %s && python3 -I %s --json %s 2>&1',
            escapeshellarg($this->root()),
            escapeshellarg(self::AUDITOR),
            implode(' ', array_map('escapeshellarg', $directories))
        );

        $output = [];
        $exit = 0;
        exec($command, $output, $exit);

        $decoded = json_decode(implode("\n", $output), true);

        $this->assertIsArray($decoded, sprintf(
            "the auditor did not answer JSON, so this test measured nothing. Output:\n%s",
            implode("\n", array_slice($output, 0, 20))
        ));

        return [$exit, $decoded['offenders'] ?? [], (int) ($decoded['scanned'] ?? 0)];
    }

    /** PREMISE: the auditor exists and python3 can run it. */
    public function test_premise_the_auditor_is_present_and_runs(): void
    {
        $this->assertFileExists($this->root() . '/' . self::AUDITOR,
            'the auditor this ratchet depends on is gone. Restore it rather than deleting the test.');

        [, , $scanned] = $this->audit(self::DIRECTORIES);

        $this->assertGreaterThan(40, $scanned, sprintf(
            'the auditor scanned only %d scripts. The harness directories hold far more, so either '
            . 'a path moved or the walk is broken — and a broken walk reports a clean repository.',
            $scanned
        ));
    }

    /**
     * THE INSTRUMENT CASE. A census that cannot fail is this project's named failure mode, so the
     * auditor is shown a file carrying exactly the dead pattern and must name it.
     */
    public function test_the_auditor_reports_a_root_it_is_shown(): void
    {
        $dir = sys_get_temp_dir() . '/harness-root-fixture-' . bin2hex(random_bytes(6));

        $this->assertTrue(mkdir($dir, 0o700, true), 'premise: the fixture directory was created.');

        try {
            /* The offender, and two controls that must NOT be reported: a computed root, and the
               same literal sitting in a docstring and a comment, which is the prose hazard. */
            file_put_contents($dir . '/offender.py',
                "import os\nROOT = '/home/user/wt/gone'\n");

            file_put_contents($dir . '/computed.py',
                "import os\nROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))\n");

            file_put_contents($dir . '/prose.py',
                "\"\"\"This harness used to read ROOT = '/home/user/wt/gone', which is why it died.\"\"\"\n"
                . "import os\n"
                . "# ROOT = '/home/user/wt/gone'\n"
                . "ROOT = os.path.dirname(os.path.abspath(__file__))\n");

            [$exit, $offenders, $scanned] = $this->audit([$dir]);

            $this->assertSame(3, $scanned, 'premise: all three fixture files were scanned.');
            $this->assertSame(1, $exit, 'the auditor must exit non-zero when it finds an offender.');

            $files = array_map(static fn (array $o): string => basename((string) $o['file']), $offenders);

            $this->assertSame(['offender.py'], $files, sprintf(
                "the auditor named %s. It must name the assignment and NEITHER control — 'computed.py' "
                . 'would be a false positive on the shape every live harness uses, and \'prose.py\' '
                . 'would be the comment-census hazard CLAUDE.md §3 records eight times.',
                json_encode($files)
            ));

            $this->assertSame('/home/user/wt/gone', $offenders[0]['literal'],
                'the auditor must report the literal, so a reader can see which worktree died.');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($dir);
        }
    }

    /**
     * THE RATCHET. Zero, in both directories, and the message says what to write instead.
     *
     * The repair is never to delete the harness: it is the only record that a defect was measured
     * rather than argued. Compute the root from `__file__` as every live harness does.
     */
    public function test_no_harness_pins_its_repository_root_to_an_absolute_path(): void
    {
        [$exit, $offenders] = $this->audit(self::DIRECTORIES);

        $named = array_map(
            static fn (array $o): string => sprintf('%s:%d (%s = %s)',
                $o['file'], $o['line'], $o['name'], $o['literal']),
            $offenders
        );

        $this->assertSame([], $named, sprintf(
            "a harness pins its repository root to an absolute path, so it cannot run anywhere once "
            . "that directory is gone — and nothing else would ever say so:\n  %s\n\n"
            . 'Replace the literal with '
            . "ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "
            . "'..', '..', '..')) and keep every assertion as it stands.",
            implode("\n  ", $named)
        ));

        $this->assertSame(0, $exit, 'the auditor exits 0 only when it found nothing.');
    }

    /**
     * The PHP half of the same question, measured rather than assumed. Comment-stripped first,
     * because a docblock in these files discusses the paths they use.
     *
     * AND THIS HALF IS A FLOOR, NOT A CENSUS — SAID HERE SO NOBODY READS ITS ZERO AS THE PYTHON
     * HALF'S ZERO. The Python half inverts the question: `ast.parse` enumerates every module-level
     * assignment and the SAFE answer is "computes its root or sets none", so a spelling nobody
     * thought of is caught by default. This half matches three variable names against a regex,
     * which is a dangerous-spellings list of exactly the kind CLAUDE.md §3 says is "always short by
     * the one nobody thought of" — `$projectRoot`, a `define()`, a class constant and a
     * heredoc all pass it. It is kept because a cheap guard over 189 files is worth more than
     * nothing and because PHP has no parser this cheap to reach from a test; if a PHP harness ever
     * dies of a pinned root, widen this to a `token_get_all()` safe-set walk rather than adding the
     * name that bit you.
     */
    public function test_no_php_harness_assigns_an_absolute_repository_root(): void
    {
        $offenders = [];
        $scanned = 0;

        foreach (self::DIRECTORIES as $directory) {
            foreach (glob($this->root() . '/' . $directory . '/*.php') ?: [] as $path) {
                $scanned++;
                $source = $this->sourceWithoutComments($path);

                if (preg_match_all('#\$(?:root|repo|base)\s*=\s*([\'"])(/[^\'"]+)\1#i',
                        $source, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $offenders[] = basename($path) . ' => ' . $match[2];
                    }
                }
            }
        }

        $this->assertGreaterThan(10, $scanned,
            'premise: the PHP harnesses were found. A zero here would be a clean answer from an '
            . 'empty walk.');

        $this->assertSame([], $offenders, sprintf(
            "a PHP harness assigns an absolute repository root:\n  %s\nUse __DIR__ instead.",
            implode("\n  ", $offenders)
        ));
    }
}
