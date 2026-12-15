<?php

namespace Tests\Support;

/**
 * FAKED DISKS GET A ROOT OF THEIR OWN PER PHPUNIT PROCESS.
 * =================================================================================================
 *
 * WHAT `Storage::fake()` DOES, read from the framework rather than remembered
 * (`Illuminate\Support\Facades\Storage::fake()`, vendor/laravel/framework, lines 97-106):
 *
 *     $root = self::getRootPath($disk ...);                   // storage/framework/testing/disks/<disk>
 *     if ($token = ParallelTesting::token()) { $root = "{$root}_test_{$token}"; }
 *     (new Filesystem)->cleanDirectory($root);
 *
 * Two facts follow. First, WITHOUT a token every PHPUnit process in one worktree fakes a disk at
 * the SAME directory and `cleanDirectory()` empties it out from under any other run -- the measured
 * collision `CLAUDE.md` §3 and `GAP-314` record, where `PlatformUploaderTypeTest`'s
 * `assertSame([], $this->stored())` failed exactly like a regression while the suite was green run
 * alone. Second, the token is read with NO `inParallel()` condition, so it is the framework's own,
 * supported way to give a process its own root -- it is what `php artisan test --parallel` sets per
 * worker.
 *
 * So this sets one when nothing else has. The token is the process id, which is unique among the
 * processes that can be running at once; the previous occupant of a recycled id is cleared at the
 * start and the directory is removed at the end.
 *
 * `Illuminate\Testing\ParallelTesting::token()` reads `$_SERVER['TEST_TOKEN']` AND NOTHING ELSE --
 * MEASURED, `grep -rn TEST_TOKEN vendor/laravel/framework/src/` returns exactly one line -- so that
 * is the only place this writes. Deliberately not `putenv()` and not `$_ENV`: several tests here
 * spawn `php artisan` subprocesses for censuses, those inherit the real environment, and a token
 * leaking into a child would move ITS fake roots for no reason.
 *
 * AND NO PARALLEL-TESTING HOOK CAN FIRE OFF THE BACK OF IT, which is the question that decides
 * whether this is safe. `ParallelTesting::callSetUpTestCaseCallbacks()` and its siblings are each
 * wrapped in `whenRunningInParallel()`, and `inParallel()` is
 * `! empty($_SERVER['LARAVEL_PARALLEL_TESTING']) && $this->token()` -- read from the framework. The
 * repository sets `LARAVEL_PARALLEL_TESTING` nowhere (`phpunit.xml` does not name it), so the
 * per-worker DATABASE naming in `Illuminate\Testing\Concerns\TestDatabases::testDatabase()`, which
 * is the one other consumer of the token, is unreachable: its callbacks are only REGISTERED by
 * `bootTestDatabase()`, which only the parallel runner calls, and would only RUN behind that same
 * gate. The single behavioural consequence of the token is the `Storage::fake()` root suffix.
 *
 * AN ALREADY-SET TOKEN WINS. If a real parallel runner put one there, it is the authority on which
 * worker this is; overwriting it would hand two workers the same root, which is the defect this
 * class exists to remove.
 *
 * WHAT THIS IS NOT FOR. It does not decide WHICH disks are faked -- `Tests\TestCase::setUp()` does
 * that for the one disk whose production root is the repository itself. This only decides WHERE a
 * fake lands, for every disk any test fakes.
 */
final class TestStorageIsolation
{
    /** Where `Storage::fake()` builds its roots, relative to the repository. */
    private const FAKE_DISK_PARENT = 'storage/framework/testing/disks';

    /**
     * The token THIS class put in `$_SERVER`, or null when somebody else's was left alone.
     *
     * Recorded so that
     * `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest::test_a_faked_disk_roots_somewhere_of_this_processs_own()`
     * can tell the two cases apart. It has to: the property that matters is "this process's fake
     * roots are its own", and under `php artisan test --parallel` the runner's own per-worker token
     * satisfies that while looking nothing like the one below. A test that asserted the shape
     * `pid<n>` unconditionally would fail the moment anybody used the framework's own parallel
     * runner -- which is the mechanism this class DEFERS to, so failing on it would be exactly
     * backwards.
     */
    private static ?string $tokenWeSet = null;

    /** The token this class set, or null when a real parallel runner's was already in place. */
    public static function tokenWeSet(): ?string
    {
        return self::$tokenWeSet;
    }

    /**
     * Give this process its own fake-disk roots, and clean them up when it ends.
     *
     * @param  string  $repositoryRoot  absolute path to the repository root
     * @return string|null the token now in force, or null when one was already set by somebody else
     */
    public static function isolateFakeDisksPerProcess(string $repositoryRoot): ?string
    {
        if (($_SERVER['TEST_TOKEN'] ?? '') !== '') {
            return null;                       // a real parallel runner's token is the authority
        }

        $token = 'pid' . getmypid();
        $_SERVER['TEST_TOKEN'] = $token;
        self::$tokenWeSet = $token;

        // A recycled process id could inherit a crashed run's directories. Clear them BEFORE any
        // test reads one: a leftover file would make an "it is empty" assertion fail like a
        // regression, which is the collision this class removes, arriving by another route.
        self::removeRootsFor($repositoryRoot, $token);

        register_shutdown_function(static function () use ($repositoryRoot, $token): void {
            self::removeRootsFor($repositoryRoot, $token);
        });

        return $token;
    }

    /**
     * Remove every fake-disk root belonging to ONE token.
     *
     * Scoped to the token on purpose. A sweep of the whole `disks/` directory would delete a
     * concurrently running process's root -- the very collision this is here to prevent -- and
     * runs in other worktrees have their own `storage/`, so they are not reachable from here at all.
     */
    private static function removeRootsFor(string $repositoryRoot, string $token): void
    {
        $parent = rtrim($repositoryRoot, '/') . '/' . self::FAKE_DISK_PARENT;
        $roots = glob($parent . '/*_test_' . $token, GLOB_ONLYDIR);

        foreach ($roots === false ? [] : $roots as $root) {
            self::removeTree($root);
        }
    }

    /** Depth-first removal. No `Illuminate\Filesystem` here: this runs before the application exists. */
    private static function removeTree(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($directory);
    }
}
