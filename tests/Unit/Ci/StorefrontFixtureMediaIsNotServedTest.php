<?php

namespace Tests\Unit\Ci;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * THE PHASE 03 FIXTURE TILES ARE NOT COMMITTED WHERE THE WEBSERVER SERVES THEM.
 * =================================================================================================
 *
 * WHAT HAPPENED, and it is the reason this file exists rather than a precaution.
 *
 * Phase 03's M0 and M1 committed 44 synthetic tiles under the REPOSITORY-ROOT `uploads/` tree. The
 * guard that forbids exactly that -- `.github/scripts/guard-no-new-root-uploads.sh`, P1-OWN-10 /
 * OWNER DECISION 11 -- never fired, because `ci.yml` triggers only on `pull_request` and on pushes
 * to `main`/`master`, and Phase 03 had no pull request. **The violation sat on the branch for five
 * milestones and the first PR found it in its first run.**
 *
 * WHY IT IS NOT MERELY REPOSITORY WEIGHT, quoting the guard because it states the mechanism:
 *
 *     the tracked `.htaccess` rewrites `/uploads/...` to `public/uploads/...` ONLY when the file
 *     does NOT exist at the root, so one that DOES exist there is served directly by the
 *     webserver, with no application and no authorisation.
 *
 * The content is synthetic, so nothing private was disclosed. The MECHANISM is real, and the
 * guard's job is to stop the set growing.
 *
 * THE FIX, and the measurement that shaped it. `public/uploads` is a SYMLINK to `../uploads` --
 * measured, and `.gitignore:1-8` explains that the application's `theme` disk genuinely writes to
 * the repository root, so a dev environment needs the link to see its own media. "Write to
 * public/uploads instead" therefore resolves to the same directory the guard refuses commits in.
 *
 * So the bytes live in `docs/development/phase-3/fixtures/media/`, outside anything served, and the
 * seeder copies them to `uploads/` when a developer seeds -- the same pattern `.gitignore` already
 * uses for the P2 dev fixture at `/uploads/1/`. Committing is what the guard forbids; writing at
 * runtime is what the application does.
 *
 * This test reads FILES ONLY. It needs no database, no application and no CI.
 */
class StorefrontFixtureMediaIsNotServedTest extends TestCase
{
    private const FIXTURE_DIR = 'docs/development/phase-3/fixtures/media';
    private const SEEDER = 'docs/development/phase-3/tools/seed-storefront-fixture.php';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Tracked paths under the repository-root uploads/ tree, as git really holds them. */
    private function trackedUploads(): array
    {
        $output = [];
        $code = 0;

        exec('cd ' . escapeshellarg($this->root()) . ' && git ls-files uploads 2>/dev/null',
            $output, $code);

        $this->assertSame(0, $code, 'git ls-files failed, so this test could not be evaluated.');

        return $output;
    }

    #[Test]
    public function test_no_phase_03_fixture_tile_is_tracked_under_the_served_root(): void
    {
        $offenders = array_values(array_filter($this->trackedUploads(),
            static fn (string $path): bool => str_contains($path, 'p3fixt')));

        $this->assertSame([], $offenders, sprintf(
            "A Phase 03 fixture tile is committed under the repository-root uploads/ tree, where\n"
            . "the webserver serves it directly with no application and no authorisation:\n  %s\n\n"
            . "Put the bytes in %s and let the seeder copy them. See P1-OWN-10 and\n"
            . "docs/security/P01-OWN-10-ROOT-UPLOADS-EXPOSURE.md.",
            implode("\n  ", $offenders), self::FIXTURE_DIR));
    }

    /**
     * PREMISE. If the committed source is gone, the test above passes for the wrong reason -- there
     * are no tiles anywhere, so of course none is in the wrong place, and every storefront capture
     * silently renders broken tiles instead.
     */
    #[Test]
    public function test_the_committed_fixture_media_is_still_there(): void
    {
        $dir = $this->root() . '/' . self::FIXTURE_DIR;

        $this->assertDirectoryExists($dir,
            'The committed fixture media is missing, so the assertion that none of it sits in the '
            . 'served root is vacuous.');

        $files = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $file->getFilename();
            }
        }

        /*
         * 57, AND THE 13 THAT MOVED IT ARE NAMED HERE RATHER THAN ABSORBED.
         *
         * 44 was M0's and M1's set: `aleppo-soap` (13), `p3fixt-homs-tech` (13),
         * `p3fixt-latakia-green` (13) and 5 logos. 2026-12-01 added 13 for `p3fixt-no-theme`
         * (3 categories + 2 brands + 8 products), which until then was the one store in the
         * five-store accessibility matrix with NO catalogue -- measured, 16 of 232 page loads
         * rendering an empty grid and 8 combinations yielding no product link at all, so its
         * product-detail row was skipped in every one of them.
         *
         * They are generated by `docs/development/phase-3/tools/make-fixture-tiles.py`, which was
         * committed with them: the first three sets had no generator, so the only way to add a
         * store's catalogue was to produce images by an unrecorded means.
         */
        $this->assertCount(57, $files,
            'The fixture tile count changed. 57 is MEASURED -- 44 from M0/M1 plus the 13 added '
            . 'for p3fixt-no-theme on 2026-12-01 (see the note above). Update this number '
            . 'deliberately, with the reason, rather than to make the test pass: '
            . count($files) . ' found.');
    }

    /**
     * And the seeder actually stages them, so a fresh clone renders. Asserting the move without
     * asserting the copy would leave a repository that passes its guards and shows broken images.
     */
    #[Test]
    public function test_the_seeder_stages_the_committed_media_into_the_uploads_tree(): void
    {
        $source = file_get_contents($this->root() . '/' . self::SEEDER);

        $this->assertNotFalse($source, self::SEEDER . ' is missing.');

        $this->assertStringContainsString("fixtures/media", $source,
            'The seeder no longer references the committed fixture media, so a fresh clone would '
            . 'have no tiles to render.');
        $this->assertStringContainsString('stageFixtureMedia', $source,
            'The staging step is gone. The tiles are committed outside the served tree and nothing '
            . 'copies them into place.');
        $this->assertStringContainsString("base_path('uploads')", $source,
            "The staging target changed. It must be the repository-root uploads/ -- that is where "
            . "the application's `theme` disk really writes, and `public/uploads` is a SYMLINK to "
            . 'it rather than a separate directory.');
    }

    /**
     * THE COMMITTED TREE IS KEYED BY STORE SLUG, NOT BY STORE ID (`P03-A-03`, 2026-12-01).
     *
     * `StoredPathPolicy` (P1-SEC-28) requires the path STORED ON THE ROW to begin with the owning
     * store's numeric folder, so the destination must be id-keyed and the fixture's first draft was
     * correctly refused for using a slug there. **The committed SOURCE is a different question, and
     * keying it by id made the fixture unreproducible:** a clean `migrate` + `db:seed` issues
     * different ids, and the seeder refused with *"store `p3fixt-homs-tech` (id 4) needs its images
     * at `uploads/4/p3fixt`"* against a tree keyed 2/5/6.
     *
     * Driven after the change, on a throwaway clean database: 26 tiles copied, both theme stores
     * seeded 3 categories / 2 brands / 8 products, `aleppo-soap` reported and skipped because a
     * clean database does not create it.
     */
    #[Test]
    public function test_the_committed_catalogue_tiles_are_keyed_by_slug_and_staged_by_resolved_id(): void
    {
        $this->assertDirectoryExists($this->root() . '/' . self::FIXTURE_DIR . '/by-slug',
            'The catalogue tiles are no longer under `by-slug/`. If they went back to being keyed '
            . 'by store id, the fixture is unreproducible on any database that issues different '
            . 'ids -- which is every clean one.');

        foreach (['2', '5', '6'] as $id) {
            $this->assertDirectoryDoesNotExist($this->root() . '/' . self::FIXTURE_DIR . '/' . $id,
                "`" . self::FIXTURE_DIR . "/{$id}/` is back. A committed directory named after a "
                . 'store id encodes an id no rebuilt database will reissue.');
        }

        $source = (string) file_get_contents($this->root() . '/' . self::SEEDER);

        $this->assertStringContainsString("str_starts_with(\$relative, 'by-slug/')", $source,
            'The seeder no longer treats `by-slug/` specially, so slug-keyed tiles would be staged '
            . 'at `uploads/by-slug/...` and every catalogue row would point at nothing.');
        $this->assertStringContainsString("where('slug', \$slug)->value('id')", $source,
            'The seeder no longer resolves a slug to the id that store has in THIS database, which '
            . 'is the whole of the fix.');
    }

    /**
     * PREMISE FOR THE STAGING TARGET BEING SHARED. `uploads/<id>/p3fixt/` is reached by whatever
     * store holds that id in whatever database was last seeded, so tiles from two different
     * databases accumulate in one directory. That is harmless **only because the three stores'
     * filenames are disjoint** -- a shared basename would mean a row resolving to another store's
     * picture, and a capture that looks like a product defect. Measured: 0 collisions across 39
     * catalogue tiles.
     */
    #[Test]
    public function test_no_tile_filename_is_shared_between_two_fixture_stores(): void
    {
        $dir = $this->root() . '/' . self::FIXTURE_DIR . '/by-slug';
        $owners = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = ltrim(str_replace($dir, '', $file->getPathname()), '/');
            $owners[$file->getFilename()][] = explode('/', $relative)[0];
        }

        $this->assertNotEmpty($owners, 'premise: no tiles were found under `by-slug/`.');

        $shared = array_filter($owners, static fn (array $stores): bool => count(array_unique($stores)) > 1);

        $this->assertSame([], array_keys($shared), 'These tile filenames belong to more than one '
            . 'fixture store, and the staging destination `uploads/<id>/p3fixt/` is shared between '
            . 'databases, so one store would serve the other\'s picture: '
            . implode(', ', array_keys($shared)));
    }

    /**
     * The destinations must be gitignored, or the next `git add -A` re-commits what was just moved
     * out and the guard fires again.
     *
     * **THIS LIST WAS AN ENUMERATION OF STORE IDS -- 2, 5 and 6 -- AND THAT WAS THE SAME DEFECT THE
     * SEEDER HAD** (`P03-A-03`, 2026-12-01). Those are the ids one developer's database issued. A
     * clean `migrate` + `db:seed` gives stores 1 and 2, the fixture then creates 3/4/5, and seeding
     * a fresh environment wrote `uploads/4/p3fixt/` -- which `git status` reported as `?? uploads/4/`
     * because no rule covered it. The seeder now resolves a store SLUG to whatever id that store
     * has, so **the destination id is database-dependent by design** and an enumeration can never
     * be complete.
     *
     * So the ids below are chosen to prove the RULE rather than the three paths that happen to
     * exist: 4 is what a clean database issues, and 37 and 912 exist in no layout anywhere. If
     * somebody narrows `/uploads/*&#47;p3fixt/` back to specific ids, those two fail.
     */
    #[Test]
    public function test_the_staging_destinations_are_gitignored(): void
    {
        foreach ([
            'uploads/p3fixt/logo-aleppo-soap.png',
            'uploads/2/p3fixt/olive-pure.png',
            'uploads/4/p3fixt/buds-pro.png',
            'uploads/5/p3fixt/buds-pro.png',
            'uploads/6/p3fixt/mint-pot.png',
            'uploads/37/p3fixt/any-tile.png',
            'uploads/912/p3fixt/any-tile.png',
        ] as $path) {
            $output = [];
            $code = 0;

            exec('cd ' . escapeshellarg($this->root())
                . ' && git check-ignore ' . escapeshellarg($path) . ' 2>/dev/null', $output, $code);

            $this->assertSame(0, $code,
                "`{$path}` is NOT gitignored, so seeding a development environment leaves it ready "
                . 'to be committed back into the served root by the next `git add -A`.');
        }
    }
}
