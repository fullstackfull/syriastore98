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
 * Because the guard is sound and NEVER RAN, and files got in while it sat there working.
 *
 * Measured 2026-12-01. `ci.yml`'s triggers are `pull_request` and `push` restricted to
 * `branches: [main, master]`. Every lane in this project pushes to a `claude/...` branch and the
 * integration branch is one too, so **no push in this workstream fires that workflow at all** --
 * the guard is only reached through a pull request.
 *
 * The guard itself is not at fault and was not weakened to accommodate this. Run by hand against a
 * base that predates those commits it exits **1** and names every one. A correct check wired to an
 * event that does not occur is indistinguishable from no check, which is the whole lesson here --
 * and it is the same shape as `GAP-307`: a handler-level check behind a middleware that answers
 * first is invisible, and here a CI-level check behind a trigger that never fires is invisible.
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
 *  D11 RESOLVED (2026-12-08) -- THE MANIFEST NOW HOLDS THE COMPLETE 407-PATH BASELINE
 * ------------------------------------------------------------------------------------------------
 *
 * Until 2026-12-08 this test guarded TWO files: `root-uploads-manifest.txt` (the 407 historical,
 * explicitly approved merchant paths owner Decision 11 protects) and `root-uploads-quarantine.txt`
 * (36 tracked paths that were NOT merchant data -- one identical 695-byte generated fixture image
 * committed 36 times across four engineering commits on 2026-11-27 and 2026-11-29, 18 of them under
 * a DOUBLED `uploads/uploads/2/` prefix, referenced by nothing but the manifests).
 *
 * The owner authorised the D11 resolution on 2026-12-08. The prepared, precondition-checked
 * resolver `tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply` removed exactly
 * those 36 test-residue paths -- keeping the blobs reachable in the four commits that added them, so
 * this is recoverable and not a history rewrite -- rewrote this manifest from the tree, and deleted
 * the quarantine file, which has no subject left. **All 407 historical merchant uploads are
 * untouched**, and `guard-no-new-root-uploads.sh` now goes green against `main` because the diff is
 * empty, NOT because anything was exempted; it still refuses every future unauthorised root-upload
 * path, as does this test.
 *
 * ------------------------------------------------------------------------------------------------
 *  BOTH DIRECTIONS, AND THE SECOND ONE IS AN OWNER INSTRUCTION RATHER THAN A SECURITY CONTROL
 * ------------------------------------------------------------------------------------------------
 *
 *  1. **An ADDITION fails.** The historical set is accepted risk under owner decision 11; this
 *     stops it growing, which is the half of D11 that is not accepted.
 *  2. **A DELETION fails.** The owner's instruction is *"Do not delete or rewrite historical user
 *     uploads in Git"*. So a sweep that tidied a genuine merchant file away would redden this test.
 *     The 36 removed in the D11 resolution were measured NOT to be merchant files (see above); the
 *     407 that remain are frozen against deletion exactly as before.
 *
 * THE MANIFEST IS THE SAFE SET, ENUMERATED. Nothing here greps for a dangerous name or extension:
 * a list of bad spellings is always short by the one nobody thought of, and this project has paid
 * for that eight times. Anything tracked under `uploads/` and not in the manifest is a change
 * **by default**, whatever it is called.
 *
 * TO CHANGE THE SET DELIBERATELY: regenerate with
 * `git -c core.quotePath=false ls-files 'uploads/*' | LC_ALL=C sort` and say in the commit message
 * why the set moved. `core.quotePath=false` is not optional -- without it `git ls-files` returns
 * octal escapes for the Arabic filenames in this set, and a manifest of escapes is both unreadable
 * and able to hide a real rename behind an encoding difference. That escaping is not hypothetical:
 * comparing an escaped listing against these files reports **70** differences in each direction
 * against a real difference of **zero**.
 */
final class RootUploadsSetIsFrozenTest extends TestCase
{
    private const BASELINE = __DIR__ . '/../../Support/Security/root-uploads-manifest.txt';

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

    /** @return list<string> */
    private function paths(string $file): array
    {
        $raw = (string) file_get_contents($file);

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $raw)),
            static fn ($l) => $l !== '' && ! str_starts_with($l, '#')
        ));

        sort($lines, SORT_STRING);

        return $lines;
    }

    /** @return list<string> */
    private function baseline(): array
    {
        return $this->paths(self::BASELINE);
    }

    #[Test]
    public function test_the_manifest_is_readable_and_not_empty(): void
    {
        $this->assertFileExists(self::BASELINE, 'PREMISE: the frozen manifest is missing.');

        $lines = $this->baseline();

        $this->assertNotEmpty($lines, sprintf(
            'PREMISE: %s holds no paths, which would make every assertion below vacuous.',
            basename(self::BASELINE)
        ));
        $this->assertSame(
            $lines,
            array_values(array_unique($lines)),
            sprintf('PREMISE: %s holds a duplicate path, so its count means nothing.', basename(self::BASELINE))
        );
    }

    #[Test]
    public function test_no_file_was_added_under_the_repository_root_uploads(): void
    {
        $added = array_values(array_diff($this->tracked(), $this->baseline()));

        $this->assertSame([], $added, sprintf(
            "%d file(s) were ADDED under the repository-root `uploads/`.\n  %s\n\n"
            . "Each one is served directly by the webserver with NO AUTHORISATION -- `.htaccess` "
            . "rewrites `/uploads/...` into `public/uploads/...` only when the file is absent. Write "
            . "user media to `public/uploads/`, which is already in `.gitignore`.\n\n"
            . "If these came from a test driving an upload, the write is supposed to be impossible "
            . "now: `Tests\\TestCase` fakes the repository-rooted `theme` disk. Check whether your "
            . "class sets `\$usesTheRealThemeDisk`, and if it does, it owns removing what it wrote. "
            . "36 files arrived exactly that way across four commits and were removed in the D11 "
            . "resolution on 2026-12-08.\n\n"
            . "If the approved baseline is meant to grow, that is owner decision 11 territory: "
            . "regenerate it and say why in the commit message.",
            count($added),
            implode("\n  ", $added)
        ));
    }

    #[Test]
    public function test_no_tracked_upload_was_deleted_or_renamed(): void
    {
        $gone = array_values(array_diff($this->baseline(), $this->tracked()));

        $this->assertSame([], $gone, sprintf(
            "%d declared upload(s) are GONE from `uploads/`.\n  %s\n\n"
            . "This direction is an OWNER INSTRUCTION, not a security control: \"Do not delete or "
            . "rewrite historical user uploads in Git\". A rename reads as a deletion plus an "
            . "addition here, and that is deliberate -- rewriting one of these paths is the thing "
            . "the instruction forbids.\n\n"
            . "Do not regenerate the manifest to make this pass. That is the one edit this test "
            . "exists to prevent. The only authorised change to this set was the D11 resolution of "
            . "2026-12-08, which removed 36 measured-non-merchant test artefacts and left the 407 "
            . "historical merchant uploads intact.",
            count($gone),
            implode("\n  ", $gone)
        ));
    }
}
