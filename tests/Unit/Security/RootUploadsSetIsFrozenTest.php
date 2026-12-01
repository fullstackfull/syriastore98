<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE TRACKED SET UNDER THE REPOSITORY-ROOT `uploads/` IS FROZEN, IN BOTH DIRECTIONS.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY THIS EXISTS WHEN `.github/scripts/guard-no-new-root-uploads.sh` ALREADY DOES THE SAME JOB
 * ------------------------------------------------------------------------------------------------
 *
 * Because the guard is sound and NEVER RAN, and thirty files got in while it sat there working.
 *
 * Measured 2026-12-01. `ci.yml`'s triggers are `pull_request` and `push` restricted to
 * `branches: [main, master]`. Every lane in this project pushes to a `claude/...` branch and the
 * integration branch is one too, so **no push in this workstream fires that workflow at all** --
 * the guard is only reached through a pull request, and there is not one open. The thirty files
 * arrived in `c265b1b3b`, a browser-contrast measurement commit: seeding the dev fixture wrote
 * product images under the root `uploads/` and they were committed with the evidence.
 *
 * The guard itself is not at fault and was not weakened to accommodate this. Run by hand against a
 * base that predates those commits it exits **1** and names all thirty. A correct check wired to an
 * event that does not occur is indistinguishable from no check, which is the whole lesson here --
 * and it is the same shape as `GAP-307`: a handler-level check behind a middleware that answers
 * first is invisible, and here a CI-level check behind a trigger that never fires is invisible.
 *
 * This test runs in the **Unit** suite, which CI runs and BLOCKS on, so it fires on the events that
 * actually happen in this project.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY IT MATTERS MORE THAN "BINARIES IN THE REPOSITORY"
 * ------------------------------------------------------------------------------------------------
 *
 * A file that EXISTS at the repository root is served by the webserver **directly, with no
 * authorisation**: the tracked `.htaccess` rewrites `/uploads/...` to `public/uploads/...` only
 * when the file is NOT there (`RewriteCond %{REQUEST_FILENAME} !-f`), and the front-controller rule
 * above it is skipped for image extensions. So each addition is a new unauthenticated disclosure
 * path. Cited by RULE rather than by line, because the J32 deny directives moved every line number
 * in that file. The full account is `docs/security/P01-OWN-10-ROOT-UPLOADS-EXPOSURE.md`.
 *
 * ------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS, AND THE SECOND ONE IS AN OWNER INSTRUCTION RATHER THAN A SECURITY CONTROL
 * ------------------------------------------------------------------------------------------------
 *
 *  1. **An ADDITION fails.** The historical set is accepted risk under owner decision 11; this
 *     stops it growing, which is the half of D11 that is not accepted.
 *  2. **A DELETION fails.** The owner's instruction is *"Do not delete or rewrite historical user
 *     uploads in Git"*, restated in the current directive as *"preserve all 443 tracked uploads"*.
 *     So a sweep that tidied these away would also redden this test. The two rules pull in opposite
 *     directions and a single frozen set is the only thing that can hold both at once.
 *
 * THE MANIFEST IS THE SAFE SET, ENUMERATED. Nothing here greps for a dangerous name or extension: a
 * list of bad spellings is always short by the one nobody thought of, and this project has paid for
 * that eight times. Anything not in the manifest is a change **by default**, whatever it is called.
 *
 * TO CHANGE THE SET DELIBERATELY: regenerate the manifest with
 * `git -c core.quotePath=false ls-files 'uploads/*' | LC_ALL=C sort` and say in the commit message
 * why the set moved. `core.quotePath=false` is not optional -- without it `git ls-files` returns
 * octal escapes for the Arabic filenames in this set, and a manifest of escapes is both unreadable
 * and able to hide a real rename behind an encoding difference.
 */
final class RootUploadsSetIsFrozenTest extends TestCase
{
    private const MANIFEST = __DIR__ . '/../../Support/Security/root-uploads-manifest.txt';

    /** @return list<string> */
    private function tracked(): array
    {
        $out = [];
        $code = 0;
        exec("cd " . escapeshellarg(base_path()) . " && git -c core.quotePath=false ls-files 'uploads/*'", $out, $code);

        $this->assertSame(0, $code, 'PREMISE: `git ls-files` did not run. This test needs a git checkout.');

        $out = array_values(array_filter(array_map('trim', $out), static fn ($l) => $l !== ''));
        sort($out, SORT_STRING);

        return $out;
    }

    #[Test]
    public function test_the_manifest_is_readable_and_not_empty(): void
    {
        $this->assertFileExists(self::MANIFEST, 'PREMISE: the frozen manifest is missing.');

        $lines = $this->manifest();

        $this->assertNotEmpty($lines, 'PREMISE: an empty manifest would make every assertion below vacuous.');
        $this->assertSame(
            $lines,
            array_values(array_unique($lines)),
            'PREMISE: the manifest holds a duplicate path, so its count means nothing.'
        );
    }

    /** @return list<string> */
    private function manifest(): array
    {
        $raw = (string) file_get_contents(self::MANIFEST);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $raw)), static fn ($l) => $l !== ''));
        sort($lines, SORT_STRING);

        return $lines;
    }

    #[Test]
    public function test_no_file_was_added_under_the_repository_root_uploads(): void
    {
        $added = array_values(array_diff($this->tracked(), $this->manifest()));

        $this->assertSame([], $added, sprintf(
            "%d file(s) were ADDED under the repository-root `uploads/`.\n  %s\n\n"
            . "Each one is served directly by the webserver with NO AUTHORISATION -- `.htaccess` "
            . "rewrites `/uploads/...` into `public/uploads/...` only when the file is absent. Write "
            . "user media to `public/uploads/`, which is already in `.gitignore`.\n\n"
            . "If these came from seeding the dev fixture, they are residue and do not belong in the "
            . "commit: thirty arrived exactly that way in `c265b1b3b`. If the set is meant to grow, "
            . "that is owner decision 11 territory -- regenerate the manifest and say why in the "
            . "commit message.",
            count($added),
            implode("\n  ", $added)
        ));
    }

    #[Test]
    public function test_no_tracked_upload_was_deleted_or_renamed(): void
    {
        $gone = array_values(array_diff($this->manifest(), $this->tracked()));

        $this->assertSame([], $gone, sprintf(
            "%d tracked upload(s) are GONE from `uploads/`.\n  %s\n\n"
            . "This direction is an OWNER INSTRUCTION, not a security control: \"Do not delete or "
            . "rewrite historical user uploads in Git\", restated as \"preserve all 443 tracked "
            . "uploads\". A rename reads as a deletion plus an addition here, and that is "
            . "deliberate -- rewriting one of these paths is the thing the instruction forbids.\n\n"
            . "Do not regenerate the manifest to make this pass. That is the one edit this test "
            . "exists to prevent.",
            count($gone),
            implode("\n  ", $gone)
        ));
    }
}
