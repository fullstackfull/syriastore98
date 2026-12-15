<?php

namespace App\Console\Commands;

use App\Support\Modules\ModuleSeedGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * `MARKET-002` / `GAP-361` — THE FIRST-PARTY CHOKE POINT FOR RUNNING A VENDORED PACKAGE'S SEEDER.
 * =================================================================================================
 *
 * `GAP-361` is **38 unguarded `Role::where('name', '<literal>')->first()->hasPermission(...)` sites
 * across 36 vendored packages**: a fatal error on any installation without the role they name.
 * CLAUDE.md §2 forbids editing `packages/workdo/`, so the remedy has to be host-side, and
 * {@see ModuleSeedGuard} was put in front of the FOUR `Artisan::call('package:seed …')` sites in
 * `ModuleController::enable()`. `MARKET-002`'s row states the result exactly: the fatal is
 * *"unreachable through the product's enable path rather than fixed at source"*.
 *
 * **THIS FILE IS WHY THAT SCOPING MATTERED.** It is first-party code — not vendored — and it is the
 * ONE place every `package:seed` passes through, including routes the guard never saw:
 *
 *   - `php artisan package:seed ProductReview`, typed by an operator or run from a deploy script;
 *   - **`php artisan package:seed` with no argument, which loops all 70 packages** — where a fatal
 *     in the third abandoned the remaining sixty-seven and left an install seeded part of the way
 *     with no statement of where it stopped;
 *   - `ModuleSeedGuard::seed()` itself, which shells back through this command;
 *   - `HomeController::ensureLandingPageInstalled()`, deliberately outside the guard;
 *   - and any call site added later, which used to inherit the GAP by default.
 *
 * Guarding here inverts that default: a new caller is covered because it goes through the command.
 * It is the same argument `ModuleSeedGuard` makes for fronting the `Artisan::call` rather than
 * patching 38 vendored files, taken one level further in — to the only place all of them meet.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE EXIT CODE IS NOW LOAD-BEARING, WHICH CLOSES A DEFECT THAT WAS MEASURED AND THEN SET ASIDE
 * -------------------------------------------------------------------------------------------------
 *
 * `ModuleSeedGuard::seed()` carries this, measured 2026-11-30:
 *
 *     *"`package:seed` reports "Seeder for package X not found." through `$this->error()` and still
 *      exits **0**, so a seed that did not run reads as one that did. That is not something this
 *      guard can fix — the command is the host's own and changing its contract would change every
 *      caller — but a future non-zero exit must not be swallowed, and a test can drive one."*
 *
 * The facts were right and the conclusion was backwards: *the command is the host's own* is the
 * reason it CAN be fixed. **Every way this command fails to seed now exits 1**, so the guard's
 * existing non-zero branch stops being dead code and a deploy script's `&&` means what it reads
 * like. `PackageSeedCommandGuardTest` drives each exit.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS STILL DOES NOT DO — the vendor boundary, stated rather than implied
 * -------------------------------------------------------------------------------------------------
 *
 * The 38 vendored sites are **untouched**, so the fatal remains reachable by a path that does not
 * come through here: `php artisan db:seed --class=Workdo\\ProductReview\\…\\PermissionTableSeeder`,
 * or `migrate --seed` on a tree wired to call one directly. Nothing first-party does that
 * (`NoUntrustedCodeExecutionCensusTest` and `ModuleSeedGuard`'s call-site census are what keep that
 * true), and fixing it at source needs an authorised vendored patch — one null check per site, 38
 * of them, which is an owner decision and not engineering's.
 *
 * NO `Log::` CALL IS MADE HERE, deliberately. This runs on a console where the operator reads the
 * output directly, the request-path refusals are already logged by `ModuleSeedGuard`, and every
 * first-party log destination is inventoried in `docs/security/P01-OBSERVABILITY-INVENTORY.md` —
 * adding an uninventoried one would be a finding rather than an improvement.
 */
class PackageSeed extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'package:seed {packageName?}';

    public $name;

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed a specific package or all packages';

    /**
     * Execute the console command.
     *
     * `!== null` AND NOT A TRUTHINESS TEST. `package:seed ''` used to be indistinguishable from
     * `package:seed` with no argument, because the empty string is falsy — so a script whose
     * variable had not been set seeded **all seventy packages** instead of failing. An argument
     * that was given is honoured as given, even when it is empty, and only an absent argument means
     * "all".
     */
    public function handle(): int
    {
        $packageName = $this->argument('packageName');

        return $packageName !== null
            ? $this->seedOne((string) $packageName)
            : $this->seedAllPackages();
    }

    /**
     * Seed one package, or say why it was not seeded. 0 on success, 1 on any refusal or failure.
     */
    protected function seedOne(string $packageName): int
    {
        /*
         * THE NAME IS CHECKED BEFORE IT REACHES A PATH OR A CONSTRUCTED CLASS NAME. Both
         * `packages/workdo/<name>` and `Workdo\<name>\database\seeders\<name>DatabaseSeeder` are
         * built from this string, and `class_exists()` triggers the autoloader — so a traversal or
         * a namespace-shaped value must not get past here on a caller's discipline.
         * `ModuleSeedGuard::seed()` applies the same pattern at its own entry; the duplication is
         * one `preg_match` and the alternative is a choke point that trusts its callers.
         */
        if (preg_match('/^[A-Za-z0-9_]+$/', $packageName) !== 1) {
            $this->error('Not a package name this platform recognises. Nothing has been seeded.');

            return 1;
        }

        /*
         * A DIRECTORY THAT EXISTS, and this replaces a branch that could never run.
         *
         * The previous version asked `Module::find($name)->name` and reported "Module X not found"
         * when it was empty — but `App\Classes\Module::find()`'s final `else` assigns
         * `$this->name = $name` for ANY string, so the name was never empty and that branch was
         * unreachable. `package:seed Nonsense` fell through to the seeder lookup instead. The
         * directory is the question that was being asked all along.
         */
        if (! File::isDirectory(base_path('packages/workdo/' . $packageName))) {
            $this->error("Package {$packageName} is not installed on this platform.");

            return 1;
        }

        /*
         * THE ROLE PREFLIGHT — `GAP-361`. The names a package's seeders look up are read
         * STATICALLY (`MARKET-004`/`EX-010` forbids running an unreviewed package to find out what
         * it needs), and this asks the database which of them exist.
         *
         * IT CREATES NO ROLE, for `ModuleSeedGuard`'s reason: which permissions a new `admin` role
         * would carry is a business rule, and inventing it here would grant access nobody asked
         * for.
         */
        if (! ModuleSeedGuard::isSelfHealing($packageName)) {
            $missing = ModuleSeedGuard::missingRoles($packageName);

            if ($missing !== []) {
                $this->error(sprintf(
                    'Package %s expects the role %s to already exist on this platform, and it does '
                    . 'not. Nothing has been seeded. Create the role and run this again.',
                    $packageName,
                    implode(', ', $missing)
                ));

                return 1;
            }
        }

        /*
         * "NO SEEDER" AND "THE SEEDER WOULD NOT LOAD" ARE DIFFERENT ANSWERS, AND THE OLD CODE GAVE
         * THEM THE SAME ONE.
         *
         * `getSeederClass()` answers null for both: a package that declares no database seeder, and
         * a package whose seeder FILE is on disk but whose class does not resolve. The first is a
         * success -- there is nothing to seed, and doing nothing seeds it correctly. The second is
         * the failure the guard's docblock was really complaining about, because an autoload miss
         * read as a completed seed.
         *
         * MEASURED 2026-12-06 over the whole tree: **all 70 vendored packages carry
         * `src/database/seeders/<Name>DatabaseSeeder.php`**, so for a shipped package the null
         * answer can only mean the class did not load. The only directories without one are
         * synthetic fixtures a test creates -- which is how this distinction was found: collapsing
         * both into a refusal reddened `ModuleCompatibilityGateTest`, whose fixture module has no
         * seeder and must still enable.
         *
         * `PackageSeedCommandGuardTest` pins the census and both verdicts.
         */
        if (! $this->hasSeederFile($packageName)) {
            $this->info("Package {$packageName} declares no database seeder; nothing to seed.");

            return 0;
        }

        $seederClass = $this->getSeederClass($packageName);

        if ($seederClass === null) {
            /* NOW A NON-ZERO EXIT. See the class docblock: this printed an error and exited 0. */
            $this->error(
                "Seeder for package {$packageName} is present on disk but its class could not be "
                . 'loaded. Nothing has been seeded for it.'
            );

            return 1;
        }

        $this->info("Seeding {$packageName}...");

        try {
            $exit = Artisan::call('db:seed', ['--class' => $seederClass, '--force' => true]);
        } catch (\Throwable $e) {
            /*
             * THE BACKSTOP, and the reason the loop below can keep going. The preflight covers the
             * failure mode it knows about; a vendored seeder can also fail on a missing table, a
             * unique-key collision, or a manifest nobody has reviewed. The CLASS of the exception
             * is printed and the message is not: a seeder's message can carry a SQL statement and
             * column values, and this output is commonly captured into a deploy log.
             */
            $this->error(sprintf(
                'Seeder for package %s failed (%s). Nothing further has been seeded for it.',
                $packageName,
                get_class($e)
            ));

            return 1;
        }

        if ($exit !== 0) {
            $this->error("Seeder for package {$packageName} exited {$exit}.");

            return 1;
        }

        $this->info("{$packageName} Seeder Run Successfully!");

        return 0;
    }

    /**
     * Kept so an existing caller or subclass keeps working; the behaviour is {@see seedOne()}.
     */
    protected function seedPackage($packageName)
    {
        return $this->seedOne((string) $packageName);
    }

    /**
     * Seed every installed package. 0 only when every one of them succeeded.
     *
     * **THE LOOP NO LONGER STOPS AT THE FIRST FAILURE, which was the worst shape of `GAP-361`.** A
     * fatal in one of seventy packages used to abort the rest, so an operator running this on a
     * fresh deployment got a stack trace, an install seeded part of the way, and no statement of
     * where it stopped. Every package is now attempted, reported by name, and the run ends with a
     * count — the difference between *"the installer stopped"* and *"the installer stopped HERE,
     * and these are the ones it could not do"*.
     *
     * SORTED, so two runs on the same tree report in the same order and a diff of two deploy logs
     * is readable. `File::directories()` order is the filesystem's.
     */
    protected function seedAllPackages(): int
    {
        $packages = $this->getAllPackages();
        sort($packages);

        $failed = [];

        foreach ($packages as $package) {
            if ($this->seedOne($package) !== 0) {
                $failed[] = $package;
            }
        }

        if ($failed !== []) {
            $this->error(sprintf(
                '%d of %d packages were not seeded: %s',
                count($failed),
                count($packages),
                implode(', ', $failed)
            ));

            return 1;
        }

        $this->info(sprintf('All %d packages seeded.', count($packages)));

        return 0;
    }

    /**
     * Whether the package ships a database seeder FILE, in either of the two casings the tree uses.
     *
     * Asked separately from `class_exists()` so that "declares none" and "would not load" can be
     * told apart -- see {@see seedOne()}. The two glob paths are the same pair
     * `PackageDeclaration::declaredRoleDependencies()` reads, for the same reason: the vendored
     * tree is inconsistent about the casing of `database/seeders`.
     */
    protected function hasSeederFile(string $packageName): bool
    {
        foreach (['src/database/seeders', 'src/Database/Seeders'] as $directory) {
            if (is_file(base_path(
                'packages/workdo/' . $packageName . '/' . $directory . '/' . $packageName . 'DatabaseSeeder.php'
            ))) {
                return true;
            }
        }

        return false;
    }

    protected function getSeederClass($packageName)
    {
        $seederClass = "Workdo\\{$packageName}\\database\\seeders\\{$packageName}DatabaseSeeder";
        if (class_exists($seederClass)) {
            return $seederClass;
        }

        return null;
    }

    protected function getAllPackages()
    {
        $packages = [];

        $vendorDir = base_path('packages/workdo');

        if (! File::isDirectory($vendorDir)) {
            return $packages;
        }

        $directories = File::directories($vendorDir);

        foreach ($directories as $directory) {
            $packages[] = basename($directory);
        }

        return $packages;
    }
}
