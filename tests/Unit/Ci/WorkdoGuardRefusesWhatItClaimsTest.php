<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\TestCase;

/**
 * P05-21 — THE VENDORED-MODULE GUARD IS EXECUTED HERE, AGAINST SYNTHETIC REPOSITORIES.
 * =================================================================================================
 *
 * `P05-21` is the Phase 05 scope constraint: `packages/workdo/` is vendored and must not be edited.
 * Its whole evidence was **one tree hash** plus a CI run id, and that evidence rotted exactly as
 * this project's line-keyed citations rot: the row recorded `git rev-parse HEAD:packages/workdo` as
 * `68b4c64b`, a later head answered `ccf928fc` (three first-party `LynomiaChat/` files, which the
 * guard exempts by name), and a reader re-running the cited command would have read a correct state
 * as a violation. A hash is a key, not a claim.
 *
 * `RequiredGateWiringTest` already asserts that the guard STEP exists in `ci.yml` and sees the whole
 * pushed range. **Nothing asserted that the SCRIPT refuses anything.** Its header makes five
 * behavioural claims, each recorded as having been measured by hand in a synthetic repository — the
 * exact-name allowlist, a mixed commit still failing, `--no-renames`, stdout-only capture, and the
 * diff as the premise — and not one of those measurements was retained. A guard whose refusals are
 * documented in comments and executed by nothing is the shape of every defect its own header
 * records: all three were found by TRYING TO BREAK IT rather than by reading it.
 *
 * So this file drives the real script, one case per claim, against repositories it builds. It needs
 * no application boot and no database: `git` and `bash`, both of which CI already has.
 *
 * WHAT IT FOUND ON ITS FIRST RUN (2026-12-13), and why the subdirectory case is first-class:
 * `git diff -- 'packages/workdo/'` resolves its pathspec RELATIVE TO THE CURRENT DIRECTORY. The
 * script's `ROOT` argument defaults to `.`, so a run from anywhere but the repository root diffed a
 * pathspec that can never match and printed **"OK: no changes under packages/workdo/"**, exit 0,
 * with a vendored file really modified. `ci.yml` passes `.` from the checkout root, so the shipped
 * invocation was never wrong — but this row's own evidence includes *"the guard was run BY HAND
 * against the merge-base on this head"*, and a by-hand run is precisely the one made from wherever
 * the operator happened to be standing. It is the third cause of the failure the script's header
 * already names twice: a pathspec that cannot match is not an empty diff, any more than a diff that
 * cannot be computed is.
 */
final class WorkdoGuardRefusesWhatItClaimsTest extends TestCase
{
    private const GUARD = '.github/scripts/guard-no-workdo-changes.sh';

    /** @var list<string> */
    private array $temporaryTrees = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryTrees as $tree) {
            if (is_dir($tree)) {
                exec('rm -rf '.escapeshellarg($tree));
            }
        }

        $this->temporaryTrees = [];

        parent::tearDown();
    }

    private function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function guardPath(): string
    {
        $path = $this->repositoryRoot().'/'.self::GUARD;

        $this->assertFileExists($path, 'The guard this file exists to execute is gone.');
        $this->assertTrue(is_executable($path), 'The guard is not executable, so CI would not run it.');

        return $path;
    }

    private function git(string $tree, string $command): string
    {
        $full = 'cd '.escapeshellarg($tree)
            .' && git -c user.email=guard@test -c user.name=guard -c commit.gpgsign=false '.$command.' 2>&1';

        exec($full, $lines, $status);

        $this->assertSame(0, $status, "Fixture setup failed: git {$command}\n".implode("\n", $lines));

        return implode("\n", $lines);
    }

    /**
     * A repository with one vendored module, one first-party module and one host file, committed.
     *
     * @return array{0: string, 1: string} the tree and the base commit
     */
    private function freshTree(): array
    {
        $tree = sys_get_temp_dir().'/workdo-guard-'.bin2hex(random_bytes(6));
        mkdir($tree, 0o777, true);
        $this->temporaryTrees[] = $tree;

        mkdir($tree.'/packages/workdo/AdditionalCustomFields', 0o777, true);
        mkdir($tree.'/packages/workdo/LynomiaChat', 0o777, true);
        mkdir($tree.'/app', 0o777, true);
        file_put_contents($tree.'/packages/workdo/AdditionalCustomFields/Vendored.php', "<?php // vendored\n");
        file_put_contents($tree.'/packages/workdo/LynomiaChat/FirstParty.php', "<?php // first party\n");
        file_put_contents($tree.'/app/Host.php', "<?php // host\n");

        $this->git($tree, 'init -q -b main .');
        $this->git($tree, 'add -A');
        $this->git($tree, 'commit -q -m base');

        return [$tree, trim($this->git($tree, 'rev-parse HEAD'))];
    }

    private function commit(string $tree, string $message): void
    {
        $this->git($tree, 'add -A');
        $this->git($tree, 'commit -q -m '.escapeshellarg($message));
    }

    /**
     * Runs the real guard. stdout and stderr are captured SEPARATELY, because the script's own
     * header records a defect caused by folding them together.
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runGuard(string $cwd, ?string $base, bool $passRoot = true): array
    {
        $command = escapeshellarg($this->guardPath());

        if ($base !== null) {
            $command .= ' '.escapeshellarg($base);

            if ($passRoot) {
                $command .= ' .';
            }
        }

        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd
        );

        $this->assertIsResource($process, 'The guard could not be started.');

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    // -- the premise: it passes a clean tree, and it is not passing everything -------------------

    public function test_premise_a_tree_with_no_vendored_change_passes(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/app/Host.php', "<?php // host, edited\n");
        $this->commit($tree, 'host only');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(0, $result['status'], 'A host-only change must pass: '.$result['stderr']);
        $this->assertStringContainsString('OK: no changes under packages/workdo/', $result['stdout']);
    }

    public function test_an_edit_to_a_vendored_module_is_refused_and_the_file_is_named(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/packages/workdo/AdditionalCustomFields/Vendored.php', "<?php // edited\n");
        $this->commit($tree, 'vendored edit');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'A vendored edit passed the guard.');
        $this->assertStringContainsString('packages/workdo/ WAS MODIFIED', $result['stderr']);
        $this->assertStringContainsString(
            'packages/workdo/AdditionalCustomFields/Vendored.php',
            $result['stderr'],
            'The refusal must name the file; a refusal that does not is a shrug.'
        );
    }

    public function test_a_new_file_inside_a_vendored_module_is_refused(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/packages/workdo/AdditionalCustomFields/Added.php', "<?php // added\n");
        $this->commit($tree, 'vendored addition');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'An ADDED vendored file passed; the diff is not only about edits.');
        $this->assertStringContainsString('packages/workdo/AdditionalCustomFields/Added.php', $result['stderr']);
    }

    public function test_a_deleted_vendored_file_is_refused(): void
    {
        [$tree, $base] = $this->freshTree();

        unlink($tree.'/packages/workdo/AdditionalCustomFields/Vendored.php');
        $this->commit($tree, 'vendored deletion');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'A DELETED vendored file passed; deletion is the most destructive edit of the three.');
    }

    // -- the first-party exemption, and its exact-name claim --------------------------------------

    public function test_a_first_party_module_edit_is_exempt(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/packages/workdo/LynomiaChat/FirstParty.php', "<?php // first party, edited\n");
        $this->commit($tree, 'first party edit');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(0, $result['status'], 'LynomiaChat is first-party and exempt by name: '.$result['stderr']);
        $this->assertStringContainsString('OK: no changes under packages/workdo/', $result['stdout']);
    }

    public function test_a_vendored_edit_in_the_same_commit_as_a_first_party_one_is_still_refused(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/packages/workdo/LynomiaChat/FirstParty.php', "<?php // legitimate\n");
        file_put_contents($tree.'/packages/workdo/AdditionalCustomFields/Vendored.php', "<?php // smuggled\n");
        $this->commit($tree, 'mixed');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], "The script's header promises this case explicitly.");
        $this->assertStringContainsString('packages/workdo/AdditionalCustomFields/Vendored.php', $result['stderr']);
        $this->assertStringNotContainsString(
            'packages/workdo/LynomiaChat/',
            $result['stderr'],
            'The exempt file must not be listed as a violation; naming it would train readers to ignore the list.'
        );
    }

    public function test_the_exemption_is_an_exact_directory_name_and_not_a_prefix(): void
    {
        [$tree, $base] = $this->freshTree();

        mkdir($tree.'/packages/workdo/LynomiaChatLegacy', 0o777, true);
        file_put_contents($tree.'/packages/workdo/LynomiaChatLegacy/Vendored.php', "<?php // not first party\n");
        $this->commit($tree, 'prefix collision');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'A module whose name merely BEGINS with an exempt name was exempted.');
        $this->assertStringContainsString('packages/workdo/LynomiaChatLegacy/Vendored.php', $result['stderr']);
    }

    public function test_a_vendored_module_nested_under_the_exempt_name_is_still_refused(): void
    {
        [$tree, $base] = $this->freshTree();

        mkdir($tree.'/packages/workdo/Other/LynomiaChat', 0o777, true);
        file_put_contents($tree.'/packages/workdo/Other/LynomiaChat/Vendored.php', "<?php // vendored\n");
        $this->commit($tree, 'nested name');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'The allowlist is anchored at packages/workdo/<Name>/, not matched anywhere in the path.');
    }

    /**
     * `--no-renames`. The script's header records this as a COMPLETE bypass it once had: with
     * rename detection on, `--name-only` prints only a rename's destination, so moving a vendored
     * module INTO the exempt tree showed as exempt paths alone and the guard said OK while the
     * vendored files no longer existed where they were.
     */
    public function test_moving_a_vendored_module_into_the_exempt_tree_is_refused(): void
    {
        [$tree, $base] = $this->freshTree();

        $this->git($tree, 'mv packages/workdo/AdditionalCustomFields/Vendored.php packages/workdo/LynomiaChat/Vendored.php');
        $this->commit($tree, 'git mv into the exemption');

        $result = $this->runGuard($tree, $base);

        $this->assertSame(1, $result['status'], 'A rename into the exempt tree bypassed the guard (--no-renames is gone).');
        $this->assertStringContainsString(
            'packages/workdo/AdditionalCustomFields/Vendored.php',
            $result['stderr'],
            'The SOURCE side of the rename is what must be reported; the destination is exempt.'
        );
    }

    // -- a guard that cannot see the diff must not report success ---------------------------------

    public function test_no_base_ref_skips_loudly_rather_than_claiming_success(): void
    {
        [$tree] = $this->freshTree();

        $result = $this->runGuard($tree, null);

        $this->assertSame(0, $result['status']);
        $this->assertStringContainsString('SKIP', $result['stdout'], 'A skip must say it is a skip, not print OK.');
        $this->assertStringNotContainsString('OK: no changes', $result['stdout']);
    }

    public function test_a_base_ref_that_does_not_resolve_fails(): void
    {
        [$tree] = $this->freshTree();

        $result = $this->runGuard($tree, 'no-such-base');

        $this->assertSame(1, $result['status'], 'An unresolvable base ref was treated as an empty diff.');
        $this->assertStringContainsString('is not available', $result['stderr']);
    }

    /**
     * MEASURED, AND IT CORRECTS THE SCRIPT'S OWN ACCOUNT OF ITS FIRST PREMISE. The header says
     * `rev-parse --verify` *"succeeds for any object PRESENT in the store, whether or not the graph
     * can be walked to it"*. It is weaker than that: a FULL 40-hex string is taken as a valid object
     * name whether or not the object exists at all, so the availability check does not fire for the
     * shape CI actually passes it (`github.event.before` is a full sha). The refusal still happens,
     * one step later, because the DIFF is the premise -- which is the half of that header's lesson
     * that is load-bearing, and this case is what keeps it that way.
     */
    public function test_a_full_length_sha_absent_from_the_store_is_still_refused_by_the_diff_premise(): void
    {
        [$tree] = $this->freshTree();

        $result = $this->runGuard($tree, '0123456789012345678901234567890123456789');

        $this->assertSame(1, $result['status'], 'An absent base commit was treated as an empty diff.');
        $this->assertStringContainsString('could not be computed', $result['stderr']);
        $this->assertStringNotContainsString(
            'is not available',
            $result['stderr'],
            'If this starts firing, rev-parse --verify has become the check the header claims it is.'
        );
    }

    public function test_an_unrelated_history_with_no_merge_base_fails_and_says_why(): void
    {
        [$tree] = $this->freshTree();

        $this->git($tree, 'checkout -q --orphan unrelated');
        $this->git($tree, 'rm -rq --cached .');
        file_put_contents($tree.'/app/Host.php', "<?php // unrelated root\n");
        $this->git($tree, 'add app/Host.php');
        $this->git($tree, 'commit -q -m unrelated');
        $unrelated = trim($this->git($tree, 'rev-parse HEAD'));
        $this->git($tree, 'checkout -q -f main');

        $result = $this->runGuard($tree, $unrelated);

        $this->assertSame(1, $result['status'], 'No merge base was read as an empty diff — the S52 defect.');
        $this->assertStringContainsString('could not be computed', $result['stderr']);
        $this->assertStringContainsString('no merge base', $result['stderr'], "git's own words are the explanation.");
    }

    /**
     * THE CASE THIS FILE FOUND. See the class docblock: the pathspec is cwd-relative, so the guard
     * answered OK from a subdirectory with a vendored file modified.
     */
    public function test_the_guard_is_not_vacuous_when_it_is_run_from_a_subdirectory(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/packages/workdo/AdditionalCustomFields/Vendored.php', "<?php // edited\n");
        $this->commit($tree, 'vendored edit');

        $result = $this->runGuard($tree.'/app', $base, passRoot: false);

        $this->assertSame(
            1,
            $result['status'],
            'Run from a subdirectory the guard reported success while a vendored file was modified: '
            .trim($result['stdout'])
        );
        $this->assertStringContainsString('packages/workdo/AdditionalCustomFields/Vendored.php', $result['stderr']);
    }

    public function test_the_subdirectory_run_still_passes_a_clean_tree(): void
    {
        [$tree, $base] = $this->freshTree();

        file_put_contents($tree.'/app/Host.php', "<?php // host, edited\n");
        $this->commit($tree, 'host only');

        $result = $this->runGuard($tree.'/app', $base, passRoot: false);

        $this->assertSame(0, $result['status'], 'The fix must not turn a clean tree into a refusal: '.$result['stderr']);
        $this->assertStringContainsString('OK: no changes under packages/workdo/', $result['stdout']);
    }
}
