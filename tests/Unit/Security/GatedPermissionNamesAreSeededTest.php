<?php

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * EVERY PERMISSION NAME THE FIRST-PARTY APPLICATION GATES ON CAN ACTUALLY BE GRANTED.
 * =================================================================================================
 *
 * A Laratrust permission that no seeder creates can be held by no role, so a gate on it is a
 * PERMANENT refusal — and it does not present as a 403 anybody reports. `@permission` renders
 * nothing, so the control is simply absent from the screen for every principal, the tenant owner
 * included. `App\Http\Middleware\FinancePermission` records the same shape costing six finance
 * names, and `DashboardPermissionNamesTest` was written after `@permission('Mange User Login')` —
 * a typo for "Manage", seeded in no source in either spelling — hid the Login Enable/Disable
 * control from everyone.
 *
 * THIS FILE EXISTS BECAUSE THAT RATCHET'S SUBJECT SET IS EIGHT HAND-LISTED VIEWS AND NO
 * CONTROLLER. Measured 2026-12-02 over the whole first-party tree: **173** distinct permission
 * names are gated on across `app/` and `resources/views`, in 64-odd views and in controllers,
 * policies and DataTables — so the property held on 8 files and was unprotected on the rest. That
 * is CLAUDE.md §7's fourth census failure verbatim: *"an exemption scoped to the methods somebody
 * happened to look at"*. The narrow test is kept rather than replaced: it pins those eight views
 * BY NAME, so a renamed or deleted view fails there, which a tree walk cannot see.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS READ AND WHAT WAS NOT
 * -------------------------------------------------------------------------------------------------
 *
 * READ: every `.php` under `app/` and every `.blade.php` under `resources/views` — which includes
 * the host's override copies of vendored module views (`resources/views/vendor/...`, P1-SEC-75).
 * NOT READ: `packages/workdo/`'s own views and controllers. Those are vendored, cannot be edited
 * here, and each module seeds its own names from its own `PermissionTableSeeder`; a failure there
 * would be unfixable by this repository and would make the ratchet unactionable.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO SPELLING TRAPS, BOTH OF WHICH THIS FILE'S OWN FIRST DRAFT FELL INTO
 * -------------------------------------------------------------------------------------------------
 *
 * 1. THE QUOTE CHARACTER. `Utility::addNewData()` writes its names with DOUBLE quotes
 *    (`"Create Product"`), and the first census accepted single quotes only. It reported **99**
 *    names as seeded by nobody — every one of them a false positive, and a reader acting on that
 *    list would have "fixed" ninety-nine working gates. Both quote styles are read on both sides.
 *
 * 2. THE DIRECTIVE. `DashboardPermissionNamesTest`'s own history records this: the scan matched
 *    `isAbleTo(...)` only, so every `@permission(...)` directive was invisible — and `@permission`
 *    is the dominant form in these views. Five spellings are read, and `test_the_detector_finds_
 *    every_spelling_it_claims_to_read` drives all five against a fixture, so a detector that has
 *    stopped matching fails instead of passing over everything.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE-WAY CLASSIFICATION, WHICH IS THE PART A SUBSET ASSERTION CANNOT CARRY
 * -------------------------------------------------------------------------------------------------
 *
 * Measured 2026-12-02: of the 173, **163** are seeded by the HOST (`app/Models/Utility.php` or
 * `database/seeders/`), **10** are seeded ONLY by a vendored module's `PermissionTableSeeder`, and
 * **0** by neither.
 *
 * The 10 are correct and are NOT a defect: they gate a module's own feature, so with the module
 * off the control SHOULD be absent. But "hidden because the module is off" and "hidden for ever"
 * look identical on the screen, so the module-only set is declared with the module that seeds each
 * — and an eleventh arriving fails this test, because that is the moment somebody must decide which
 * of the two it is. `module_is_active()` is the mechanism for the first; a missing row is the
 * second, and this test cannot tell them apart from the name alone. Nor can a reader.
 */
class GatedPermissionNamesAreSeededTest extends TestCase
{
    /**
     * PERMISSION NAMES GATED IN FIRST-PARTY CODE THAT ONLY A MODULE SEEDER CREATES, with the module.
     *
     * Each gates a feature the module owns, so its absence with the module off is the product
     * working. An eleventh entry is a decision, not a declaration — see the class docblock.
     */
    private const SEEDED_ONLY_BY_A_MODULE = [
        'Reply Helpdesk Ticket' => 'Helpdesk',
        'brand export' => 'ImportExport',
        'brand import' => 'ImportExport',
        'hubspot manage' => 'HubSpot',
        'label export' => 'ImportExport',
        'label import' => 'ImportExport',
        'main-category export' => 'ImportExport',
        'main-category import' => 'ImportExport',
        'product export' => 'ImportExport',
        'product import' => 'ImportExport',
    ];

    /**
     * FLOORS, not exact counts. A name arriving is ordinary work; the scan silently matching
     * NOTHING is the failure these guard, and an exact figure would make every unrelated slice
     * edit this file.
     */
    private const AT_LEAST_THIS_MANY_NAMES = 150;

    private const AT_LEAST_THIS_MANY_FILES = 400;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private function filesUnder(string $relative, string $extension): array
    {
        $base = $this->root().'/'.$relative;

        if (! is_dir($base)) {
            return [];
        }

        $out = [];
        $walk = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($walk as $file) {
            if (str_ends_with($file->getFilename(), $extension)) {
                $out[] = $file->getPathname();
            }
        }

        sort($out);

        return $out;
    }

    /**
     * Comment-stripped source.
     *
     * BOTH DIRECTIONS MATTER AND THEY ARE DIFFERENT HAZARDS. On the GATED side a docblock quoting
     * a wrong name would invent a finding; on the GRANTABLE side a comment quoting a name would
     * WIDEN the allowlist and stop the ratchet biting on the defect it exists for. CLAUDE.md
     * records both, and `DashboardPermissionNamesTest` had the second hole until a review found it.
     */
    private function withoutComments(string $source, bool $blade): string
    {
        if ($blade) {
            return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        }

        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** The five spellings of a gate, in both quote styles. @return list<string> */
    private function gatePatterns(): array
    {
        return [
            '/isAbleTo\(\s*\'([^\']+)\'/',
            '/isAbleTo\(\s*"([^"]+)"/',
            '/hasPermission\(\s*\'([^\']+)\'/',
            '/@permission\(\s*\'([^\']+)\'/',
            '/@permission\(\s*"([^"]+)"/',
        ];
    }

    /** @return array<string, list<string>> name => the files that gate on it */
    private function gatedNames(): array
    {
        $names = [];

        $subjects = array_merge(
            array_map(fn (string $p): array => [$p, false], $this->filesUnder('app', '.php')),
            array_map(fn (string $p): array => [$p, true], $this->filesUnder('resources/views', '.blade.php')),
        );

        foreach ($subjects as [$path, $blade]) {
            $source = $this->withoutComments((string) file_get_contents($path), $blade);

            foreach ($this->gatePatterns() as $pattern) {
                if (preg_match_all($pattern, $source, $m)) {
                    foreach ($m[1] as $name) {
                        $names[$name][] = str_replace($this->root().'/', '', $path);
                    }
                }
            }
        }

        foreach ($names as $name => $where) {
            $names[$name] = array_values(array_unique($where));
        }

        ksort($names);

        return $names;
    }

    /**
     * Permission-shaped quoted strings in a set of seeder sources.
     *
     * READ FROM THE SOURCE rather than listed by hand, for `DashboardPermissionNamesTest`'s stated
     * reason: a hand-written list is a second place to forget, and would be written from the same
     * assumption that produced the defect.
     *
     * @param  list<string>  $files
     * @return array<string, true>
     */
    private function nameStringsIn(array $files): array
    {
        $names = [];

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }

            $source = $this->withoutComments((string) file_get_contents($file), false);

            if (preg_match_all('/[\'"]([A-Za-z][A-Za-z0-9\-]*(?: [A-Za-z0-9&\/\-\.]+)+)[\'"]/', $source, $m)) {
                foreach ($m[1] as $name) {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    /** @return array<string, true> */
    private function seededByTheHost(): array
    {
        return $this->nameStringsIn(array_merge(
            [$this->root().'/app/Models/Utility.php'],
            glob($this->root().'/database/seeders/*.php') ?: [],
        ));
    }

    /** @return array<string, true> */
    private function seededByAModule(): array
    {
        return $this->nameStringsIn(array_merge(
            glob($this->root().'/packages/workdo/*/src/database/seeders/*.php') ?: [],
            glob($this->root().'/packages/workdo/*/src/Database/Seeders/*.php') ?: [],
        ));
    }

    // =========================================================================================
    //  The detector first: a scan that has stopped matching must fail, not pass over everything
    // =========================================================================================

    public function test_the_detector_finds_every_spelling_it_claims_to_read(): void
    {
        $fixture = <<<'SRC'
        <?php
        $user->isAbleTo('Single Quoted');
        $user->isAbleTo("Double Quoted");
        $role->hasPermission('Via HasPermission');
        SRC;

        $blade = '@permission(\'Directive Single\') x @endpermission'
            ."\n".'@permission("Directive Double") y @endpermission';

        $found = [];

        foreach ($this->gatePatterns() as $pattern) {
            foreach ([$fixture, $blade] as $source) {
                if (preg_match_all($pattern, $source, $m)) {
                    foreach ($m[1] as $name) {
                        $found[$name] = true;
                    }
                }
            }
        }

        $expected = [
            'Single Quoted',
            'Double Quoted',
            'Via HasPermission',
            'Directive Single',
            'Directive Double',
        ];

        sort($expected);
        $measured = array_keys($found);
        sort($measured);

        $this->assertSame($expected, $measured,
            'a spelling this file claims to read is not being matched, so the census below would '
            .'pass over every gate written that way — which is exactly how `@permission` was '
            .'invisible to the narrow ratchet while it existed and passed');
    }

    public function test_the_scan_really_reaches_the_application(): void
    {
        $this->assertGreaterThanOrEqual(self::AT_LEAST_THIS_MANY_FILES,
            count($this->filesUnder('app', '.php')) + count($this->filesUnder('resources/views', '.blade.php')),
            'the file walk found far fewer subjects than this application has, so it has stopped '
            .'reading the tree');

        $gated = $this->gatedNames();

        $this->assertGreaterThanOrEqual(self::AT_LEAST_THIS_MANY_NAMES, count($gated),
            'the gate scan found fewer permission names than the floor, so it has stopped matching '
            .'and every assertion below would be vacuous');

        // Two names that must be there, one per spelling family, so the floor cannot be met by noise.
        $this->assertArrayHasKey('Manage Order', $gated, 'premise: a controller gate is reached');
        $this->assertArrayHasKey('Manage Products', $gated,
            'premise: the PLURAL product name is reached — ledger F15 records the singular locking '
            .'people out');

        /*
         * THE SUBJECT SET IS ASSERTED BY KIND, AND A TOTAL COUNT COULD NOT DO IT. Added because a
         * mutation SURVIVED: removing every Blade from the scanned set left more than the 150-name
         * floor standing, because `app/` alone carries that many — so a controller-only walk passed
         * the reachability case while covering a fraction of the gates. `@permission` is the
         * dominant spelling in the views (the narrow ratchet's own note counts 140 occurrences
         * across 64 of them), so the half that would have been lost is the bigger half.
         *
         * Each anchor below occurs in ONE kind of file and not the other, measured: `product
         * export` only in `resources/views/product/{index,list}.blade.php`, `Delete Products` only
         * in `app/`. A per-kind COUNT alone would not separate them either — it would still pass
         * if the walk read the wrong tree — so the names are asserted as well.
         */
        $kinds = ['blade' => 0, 'app' => 0];

        foreach ($gated as $where) {
            foreach ($where as $file) {
                $kinds[str_ends_with($file, '.blade.php') ? 'blade' : 'app']++;
            }
        }

        $this->assertGreaterThanOrEqual(100, $kinds['blade'],
            'almost no gate was found in a Blade, so the views have left the scanned set');
        $this->assertGreaterThanOrEqual(100, $kinds['app'],
            'almost no gate was found in `app/`, so the PHP tree has left the scanned set');

        $this->assertArrayHasKey('product export', $gated,
            'premise: a name gated ONLY in a Blade is reached');
        $this->assertArrayHasKey('Delete Products', $gated,
            'premise: a name gated ONLY in `app/` is reached');
    }

    // =========================================================================================
    //  The property
    // =========================================================================================

    public function test_every_gated_permission_name_is_created_by_some_seeder(): void
    {
        $host = $this->seededByTheHost();
        $module = $this->seededByAModule();

        $this->assertNotEmpty($host, 'premise: the host seeder sources were read');
        $this->assertNotEmpty($module, 'premise: the module seeder sources were read');

        $unseeded = [];

        foreach ($this->gatedNames() as $name => $where) {
            if (isset($host[$name]) || isset($module[$name])) {
                continue;
            }

            $unseeded[] = $name.'  ('.implode(', ', array_slice($where, 0, 3)).')';
        }

        $this->assertSame([], $unseeded,
            "These gates name permissions NO SEEDER CREATES, so no role can hold them and the gate "
            ."is permanently closed for every principal — the tenant owner included:\n  - "
            .implode("\n  - ", $unseeded)
            ."\n\nIt is not a 403 anybody reports: `@permission` renders nothing, so the control is "
            .'simply absent. Check the plural and the spelling before adding a seeder entry.');
    }

    /**
     * THE MODULE-ONLY SET IS EXACT, IN BOTH DIRECTIONS.
     *
     * An eleventh name is a decision — is the control meant to disappear with the module, or has a
     * host feature been gated on a name the host never seeds? — and a name that leaves the set
     * (because the host now seeds it too) makes the declaration stale. Either way somebody reads it.
     */
    public function test_the_module_only_set_is_exactly_what_is_declared(): void
    {
        $host = $this->seededByTheHost();
        $module = $this->seededByAModule();

        $measured = [];

        foreach (array_keys($this->gatedNames()) as $name) {
            if (! isset($host[$name]) && isset($module[$name])) {
                $measured[] = $name;
            }
        }

        sort($measured);

        $declared = array_keys(self::SEEDED_ONLY_BY_A_MODULE);
        sort($declared);

        $this->assertSame($declared, $measured,
            'The set of first-party gates whose permission ONLY a vendored module seeds has changed. '
            ."An arrival means deciding which of two things it is — a control that should vanish "
            ."with its module, or a host feature gated on a name the host never creates, which is a "
            ."permanent refusal. They look identical on screen. A departure means the declaration "
            .'is stale. Update SEEDED_ONLY_BY_A_MODULE with the module that seeds it.');

        // And each declared module really is the one whose seeder carries the name.
        foreach (self::SEEDED_ONLY_BY_A_MODULE as $name => $moduleName) {
            $seeders = array_merge(
                glob($this->root().'/packages/workdo/'.$moduleName.'/src/database/seeders/*.php') ?: [],
                glob($this->root().'/packages/workdo/'.$moduleName.'/src/Database/Seeders/*.php') ?: [],
            );

            $this->assertArrayHasKey($name, $this->nameStringsIn($seeders),
                "`{$name}` is declared as seeded by `{$moduleName}`, and that module's seeders do not "
                .'carry it. The declaration names the wrong module.');
        }
    }
}
