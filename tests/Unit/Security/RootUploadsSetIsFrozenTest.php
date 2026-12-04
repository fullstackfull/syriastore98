<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE TRACKED SET UNDER THE REPOSITORY-ROOT `uploads/` IS FROZEN, IN BOTH DIRECTIONS, AND SPLIT
 * INTO THE APPROVED HISTORICAL BASELINE AND THE TEST RESIDUE THAT IS NOT PART OF IT.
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
 * **THE NUMBER AND THE PROVENANCE IN THIS DOCBLOCK WERE BOTH WRONG UNTIL 2026-12-04, AND THEY WERE
 * WRONG IN THE FIELD A READER ACTS ON.** It said *"thirty files got in"* and attributed them all to
 * `c265b1b3b`, *"a browser-contrast measurement commit"*. Re-measured against `origin/main` with
 * `core.quotePath=false`: the set is **36**, from **four** commits -- `c265b1b3b` (12) and
 * `4f0dd95b5` (12) and `5081061d5` (6) on 2026-11-29, and `10049dd2d` (6) on 2026-11-27. A reader
 * who grepped one commit for thirty paths would have concluded the record was fiction. The lesson is
 * this file's own: a figure written once and never re-measured drifts, and the fix is to let the
 * instrument hold it -- which is why neither count is written in the manifests.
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
 *  TWO FILES, BECAUSE ONE FROZEN SET COULD NOT STATE THE DIFFERENCE THAT MATTERS
 * ------------------------------------------------------------------------------------------------
 *
 * `root-uploads-manifest.txt` holds the **407** paths of the historical, explicitly approved
 * baseline -- exactly the set tracked on `origin/main`, the genuine merchant files owner Decision 11
 * protects. `root-uploads-quarantine.txt` holds the **36** that are tracked but are NOT merchant
 * data: one identical 695-byte fixture image committed 36 times, the measurements are in that
 * file's own header.
 *
 * Until 2026-12-04 both sets were in one manifest, which made this test **silently bless the 36 as
 * baseline** while `guard-no-new-root-uploads.sh` -- correctly -- refused all 36 against `main`. The
 * two instruments disagreed about the same paths and neither said so. The split is what the owner
 * asked for: *"distinguish the historical explicitly approved tracked baseline from any newly
 * introduced unauthorized uploads"*.
 *
 * **IT IS NOT AN EXEMPTION, AND THE DIFFERENCE IS ASSERTED RATHER THAN DESCRIBED.** The union of the
 * two files must equal the tree exactly, so nothing is unprotected by being left out of either; the
 * two must not overlap; and **every path in the quarantine must point at that one known blob**, so
 * no real merchant file and no second kind of artefact can be parked there. A new unauthorised root
 * upload still fails -- in this test and in the guard.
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
 *     directions and a frozen set is the only thing that can hold both at once.
 *
 * **THE QUARANTINED 36 ARE STILL HELD BY RULE 2 ON PURPOSE.** Classifying them as residue is not
 * authorisation to remove them: *"preserve all 443 tracked uploads"* is an explicit instruction, and
 * it was written on the premise that all 443 are merchant files -- a premise this change refutes for
 * these 36 and for no others. Refuting a premise is not the same as being authorised to act on it.
 * The removal is prepared, verified and one command away, and it stays unexecuted until the owner
 * says so:
 *
 *     tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply
 *
 * THE MANIFESTS ARE THE SAFE SET, ENUMERATED. Nothing here greps for a dangerous name or extension:
 * a list of bad spellings is always short by the one nobody thought of, and this project has paid
 * for that eight times. Anything in neither file is a change **by default**, whatever it is called.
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

    private const QUARANTINE = __DIR__ . '/../../Support/Security/root-uploads-quarantine.txt';

    /**
     * The one blob every quarantined path points at: a 695-byte generated fixture image.
     *
     * Asserted rather than trusted, because this constant is the whole reason the quarantine cannot
     * become a dumping ground.
     */
    private const QUARANTINE_BLOB_BYTES = 695;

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

    /** @return list<string> */
    private function quarantine(): array
    {
        return $this->paths(self::QUARANTINE);
    }

    /** @return list<string> */
    private function declared(): array
    {
        $all = array_merge($this->baseline(), $this->quarantine());
        sort($all, SORT_STRING);

        return array_values($all);
    }

    #[Test]
    public function test_both_manifests_are_readable_and_not_empty(): void
    {
        foreach ([self::BASELINE, self::QUARANTINE] as $file) {
            $this->assertFileExists($file, 'PREMISE: a frozen manifest is missing.');

            $lines = $this->paths($file);

            $this->assertNotEmpty($lines, sprintf(
                'PREMISE: %s holds no paths, which would make every assertion below vacuous.',
                basename($file)
            ));
            $this->assertSame(
                $lines,
                array_values(array_unique($lines)),
                sprintf('PREMISE: %s holds a duplicate path, so its count means nothing.', basename($file))
            );
        }
    }

    #[Test]
    public function test_the_baseline_and_the_quarantine_do_not_overlap(): void
    {
        $both = array_values(array_intersect($this->baseline(), $this->quarantine()));

        $this->assertSame([], $both, sprintf(
            "%d path(s) appear in BOTH the approved baseline and the quarantine.\n  %s\n\n"
            . "The split exists to say which paths are genuine merchant files and which are test "
            . "residue. A path in both says neither, and makes the classification unreadable.",
            count($both),
            implode("\n  ", $both)
        ));
    }

    #[Test]
    public function test_no_file_was_added_under_the_repository_root_uploads(): void
    {
        $added = array_values(array_diff($this->tracked(), $this->declared()));

        $this->assertSame([], $added, sprintf(
            "%d file(s) were ADDED under the repository-root `uploads/`.\n  %s\n\n"
            . "Each one is served directly by the webserver with NO AUTHORISATION -- `.htaccess` "
            . "rewrites `/uploads/...` into `public/uploads/...` only when the file is absent. Write "
            . "user media to `public/uploads/`, which is already in `.gitignore`.\n\n"
            . "If these came from a test driving an upload, the write is supposed to be impossible "
            . "now: `Tests\\TestCase` fakes the repository-rooted `theme` disk. Check whether your "
            . "class sets `\$usesTheRealThemeDisk`, and if it does, it owns removing what it wrote. "
            . "36 files arrived exactly that way across four commits before that fake existed.\n\n"
            . "Adding them to the quarantine is NOT the answer unless they really are copies of the "
            . "one known fixture blob -- the test below checks that, so a real merchant file cannot "
            . "be parked there. If the approved baseline is meant to grow, that is owner decision 11 "
            . "territory: regenerate it and say why in the commit message.",
            count($added),
            implode("\n  ", $added)
        ));
    }

    #[Test]
    public function test_no_tracked_upload_was_deleted_or_renamed(): void
    {
        $gone = array_values(array_diff($this->declared(), $this->tracked()));

        $this->assertSame([], $gone, sprintf(
            "%d declared upload(s) are GONE from `uploads/`.\n  %s\n\n"
            . "This direction is an OWNER INSTRUCTION, not a security control: \"Do not delete or "
            . "rewrite historical user uploads in Git\", restated as \"preserve all 443 tracked "
            . "uploads\". A rename reads as a deletion plus an addition here, and that is "
            . "deliberate -- rewriting one of these paths is the thing the instruction forbids.\n\n"
            . "THIS HOLDS FOR THE QUARANTINED PATHS TOO. Classifying them as test residue is not "
            . "authorisation to remove them. The prepared, precondition-checked removal is "
            . "`tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply`, and it is "
            . "the owner's to run.\n\n"
            . "Do not regenerate a manifest to make this pass. That is the one edit this test "
            . "exists to prevent.",
            count($gone),
            implode("\n  ", $gone)
        ));
    }

    #[Test]
    public function test_every_quarantined_path_is_a_copy_of_the_one_known_fixture_blob(): void
    {
        $quarantine = $this->quarantine();

        $out = [];
        $code = 0;
        exec(
            "cd " . escapeshellarg(base_path()) . " && git -c core.quotePath=false ls-tree -r -l HEAD -- uploads",
            $out,
            $code
        );

        $this->assertSame(0, $code, 'PREMISE: `git ls-tree` did not run. This test needs a git checkout.');

        $blobOf = [];
        $sizeOf = [];

        foreach ($out as $line) {
            // "<mode> blob <sha>\t<size>\t<path>" -- ls-tree -l puts size before the path, and the
            // path may contain spaces, so split on the tab rather than on whitespace.
            if (! preg_match('/^\S+\s+blob\s+(\S+)\s+(\d+)\t(.*)$/', $line, $m)) {
                continue;
            }

            $blobOf[$m[3]] = $m[1];
            $sizeOf[$m[3]] = (int) $m[2];
        }

        $this->assertNotEmpty($blobOf, 'PREMISE: `git ls-tree` returned no blobs under `uploads/`.');

        $missing = array_values(array_filter($quarantine, static fn ($p) => ! isset($blobOf[$p])));

        // A quarantined path that is not in the tree is reported by the deletion test above with its
        // own explanation; skip it here so one drift does not produce two confusing failures.
        $present = array_values(array_filter($quarantine, static fn ($p) => isset($blobOf[$p])));

        $this->assertNotEmpty(
            $present,
            'PREMISE: not one quarantined path is in the tree, so this assertion would be vacuous. '
            . 'Missing: ' . implode(', ', $missing)
        );

        $blobs = array_values(array_unique(array_map(static fn ($p) => $blobOf[$p], $present)));

        $this->assertCount(1, $blobs, sprintf(
            "The quarantine holds %d DISTINCT blobs, and the whole classification rests on there "
            . "being one.\n\n"
            . "Every quarantined path is supposed to be a copy of a single generated fixture image, "
            . "which is what distinguishes test residue from merchant data -- a merchant does not "
            . "upload byte-identical files under two path shapes in two store directories. More than "
            . "one blob means something else has been added to this list, and a real merchant file "
            . "parked here would be removed by the prepared resolution.\n\n"
            . "Blobs seen: %s",
            count($blobs),
            implode(', ', $blobs)
        ));

        $sizes = array_values(array_unique(array_map(static fn ($p) => $sizeOf[$p], $present)));

        $this->assertSame([self::QUARANTINE_BLOB_BYTES], $sizes, sprintf(
            "The quarantined blob is %s bytes, not the %d this test pins.\n\n"
            . "For contrast, the approved baseline's files measure 15,193 and 26,998 bytes and all "
            . "differ. If the fixture image legitimately changed size, re-measure and move this "
            . "constant deliberately; if it did not, something other than the fixture is in the "
            . "quarantine.",
            implode(', ', array_map('strval', $sizes)),
            self::QUARANTINE_BLOB_BYTES
        ));

        // ----------------------------------------------------------------------------------------
        // THE OTHER DIRECTION, WHICH THE ASSERTIONS ABOVE DO NOT COVER AND WHICH IS THE FAILURE
        // THIS WHOLE SPLIT EXISTS TO PREVENT.
        //
        // Moving a path from the quarantine into the baseline leaves no overlap, leaves the union
        // equal to the tree, and leaves the remaining quarantine pointing at one blob -- so every
        // check above still passes while an unauthorised artefact has been silently re-blessed as
        // an approved historical merchant file. That is exactly what the single combined manifest
        // was doing before 2026-12-04.
        //
        // Measured: of the 443 tracked paths, exactly 36 point at this blob and NONE of them is in
        // the baseline, so the assertion is tight rather than incidentally true.
        $reblessed = array_values(array_filter(
            $this->baseline(),
            static fn ($p) => isset($blobOf[$p]) && $blobOf[$p] === $blobs[0]
        ));

        $this->assertSame([], $reblessed, sprintf(
            "%d path(s) in the APPROVED BASELINE are copies of the known test-fixture blob.\n  %s\n\n"
            . "The baseline is the historical merchant set owner Decision 11 protects. A copy of the "
            . "fixture image in it means a test artefact has been moved out of the quarantine and "
            . "presented as merchant data -- which is the silent re-blessing the two-file split "
            . "exists to make impossible.\n\n"
            . "If a path really belongs in the baseline, it will not be byte-identical to the "
            . "fixture; check its provenance against `git log --diff-filter=A` before moving it.",
            count($reblessed),
            implode("\n  ", $reblessed)
        ));
    }
}
