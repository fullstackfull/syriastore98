<?php

namespace Tests\Unit\Modules;

use PHPUnit\Framework\TestCase;

/**
 * MARKET-002 — THE CENSUS BEHIND `ModuleSeedGuard`, ASSERTED AGAINST THE VENDORED TREE.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS, and it is not "to count things". `MARKET-002` records ONE vendored seeder
 * that dereferences an unchecked `Role::where('name', …)->first()`, so `package:seed` is a fatal on
 * any installation without that role. The host-side guard in front of that call is only as wide as
 * the census that justifies it, and the FIRST census written for it was wrong in both directions:
 * it reported **39** unguarded lookups in 38 files naming 36 `admin`, when the tree really holds
 * **40** lookups of which **38** are unguarded, naming 35 `admin`. Two separate census mistakes,
 * both of the kinds CLAUDE.md §3 names:
 *
 *   1. IT READ COMMENTS. The loop was built around `token_get_all` and then appended `$token[1]`
 *      for every array token -- comment tokens included -- so it was a tokenizer-shaped no-op.
 *      `LynomiaChat`'s seeder carries a NOTE docblock quoting `Role::where('name','admin')` while
 *      explaining the row it refers to, and that prose was counted as a lookup. The strip/no-strip
 *      figures differ by exactly that one site, and BOTH are asserted below so the difference
 *      stays visible rather than becoming folklore.
 *
 *   2. IT KEYED "GUARDED" ON A DANGEROUS SHAPE RATHER THAN A SAFE ONE. It treated the variable
 *      appearing inside any `if (` as an existence test, so `if (! $role->hasPermission($x))` --
 *      which is the DEREFERENCE, the fatal itself -- read as a null check. Enumerating the SAFE
 *      shape instead (the variable tested for existence: followed by `)`, `&&`, `||`, a comparison
 *      or `?`, or wrapped in `is_null`/`empty`) makes anything else unguarded by default, which is
 *      the direction that cannot be short by the spelling nobody thought of.
 *
 * WHY IT IS A TEST AND NOT A SCRIPT IN `tests/Support/Security/bin/`. That directory is for
 * evidence the suite CANNOT hold -- a MySQL-only construct, a real server. This census needs
 * nothing but the repository's own files and PHP's tokenizer, so it runs here, and running here is
 * the whole point: the figures are quoted in `PackageDeclaration::declaredRoleDependencies()`'s
 * docblock and in `ModuleSeedGuard`'s, and CLAUDE.md's model-caching paragraph is the standing
 * lesson that **a duplicated figure is only safe if something checks it**.
 *
 * BOTH DIRECTIONS. A vendored module gaining or losing a role lookup fails this, and so does one
 * that starts guarding its own. That is wanted: either changes how much of the tree the host-side
 * guard is covering, and a reader of those docblocks must not be told yesterday's number.
 *
 * A UNIT TEST with no framework boot: it reads files and tokenizes them.
 */
final class VendoredSeederRoleLookupCensusTest extends TestCase
{
    /** Every role name this census is allowed to find, and how many sites name it. */
    private const EXPECTED_NAMES = ['admin' => 35, 'super admin' => 4, 'company' => 1];

    private const EXPECTED_SITES = 40;

    private const EXPECTED_FILES_WITH_A_LOOKUP = 38;

    private const EXPECTED_SEEDER_FILES = 217;

    private const EXPECTED_UNGUARDED_SITES = 38;

    private const EXPECTED_UNGUARDED_MODULES = 36;

    /** The two packages whose seeders test the lookup before using it. */
    private const EXPECTED_GUARDED = [
        'LandingPage' => 'super admin',
        'LynomiaChat' => 'admin',
    ];

    private const EXPECTED_SITES_WITH_COMMENTS_READ = 41;

    /** @return list<string> every seeder file under `packages/workdo/`, sorted */
    private function seederFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/packages/workdo';
        $files = [];

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $package) {
            foreach (['/src/database/seeders/*.php', '/src/Database/Seeders/*.php'] as $pattern) {
                foreach (glob($package . $pattern) ?: [] as $file) {
                    $files[] = $file;
                }
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /** The file's source with every comment replaced by a space. */
    private function withoutComments(string $source): string
    {
        $code = '';

        foreach (@token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    $code .= ' ';

                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        return $code;
    }

    /**
     * Every `$var = Role::where('name', '<literal>')->first();` site, with the module it is in, the
     * role it names, and whether the variable is tested for existence before it is dereferenced.
     *
     * @return list<array{module: string, role: string, guarded: bool}>
     */
    private function sites(): array
    {
        $sites = [];

        foreach ($this->seederFiles() as $file) {
            $code = $this->withoutComments((string) file_get_contents($file));
            $module = basename(dirname($file, 4));

            $found = preg_match_all(
                '/(\$\w+)\s*=\s*Role::\s*where\(\s*[\'"]name[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*\)'
                . '\s*->\s*first\(\)\s*;/',
                $code,
                $matches,
                PREG_SET_ORDER | PREG_OFFSET_CAPTURE
            );

            if ($found === 0) {
                continue;
            }

            foreach ($matches as $match) {
                $variable = preg_quote($match[1][0], '/');
                $after = substr($code, $match[0][1] + strlen($match[0][0]));

                /*
                 * THE SAFE SHAPE, enumerated. An existence test is the variable followed by a
                 * closing paren, a boolean operator, a comparison or `?`, or the variable inside
                 * `is_null()`/`empty()`. Anything else -- a dereference most of all -- is not one.
                 */
                $guard = preg_match(
                    "/(if\s*\(\s*!?\s*\(?\s*{$variable}\s*(\)|&&|\|\||!==|===|!=|==|\?)"
                    . "|(is_null|empty)\s*\(\s*{$variable}\s*\))/",
                    $after,
                    $guardMatch,
                    PREG_OFFSET_CAPTURE
                ) === 1 ? $guardMatch[0][1] : PHP_INT_MAX;

                $deref = preg_match("/{$variable}\s*\??->/", $after, $derefMatch, PREG_OFFSET_CAPTURE) === 1
                    ? $derefMatch[0][1]
                    : PHP_INT_MAX;

                $sites[] = [
                    'module' => $module,
                    'role' => $match[2][0],
                    'guarded' => $guard < $deref,
                ];
            }
        }

        return $sites;
    }

    public function test_the_vendored_seeder_file_count_is_what_the_census_was_taken_over(): void
    {
        $this->assertCount(self::EXPECTED_SEEDER_FILES, $this->seederFiles(),
            'The number of vendored seeder files has changed, so every figure this census asserts '
            . 'was taken over a different tree. Re-measure before adjusting any of them.');
    }

    public function test_the_literal_role_lookups_are_where_and_what_the_docblocks_say(): void
    {
        $sites = $this->sites();

        $this->assertCount(self::EXPECTED_SITES, $sites, sprintf(
            '`Role::where(\'name\', \'<literal>\')->first()` sites: expected %d, found %d. '
            . '`PackageDeclaration::declaredRoleDependencies()` and `ModuleSeedGuard` both quote '
            . 'this figure.',
            self::EXPECTED_SITES,
            count($sites)
        ));

        $names = [];

        foreach ($sites as $site) {
            $names[$site['role']] = ($names[$site['role']] ?? 0) + 1;
        }

        ksort($names);
        $expected = self::EXPECTED_NAMES;
        ksort($expected);

        $this->assertSame($expected, $names,
            'The role names the vendored seeders look up have changed. The guard reads whatever '
            . 'name a package declares, so this does not break it -- but the docblocks name these '
            . 'three, and a fourth name means a reader is being told something false.');
    }

    public function test_the_lookups_sit_in_the_number_of_files_the_docblocks_say(): void
    {
        $files = 0;

        foreach ($this->seederFiles() as $file) {
            $code = $this->withoutComments((string) file_get_contents($file));

            if (preg_match('/Role::\s*where\(\s*[\'"]name[\'"]\s*,\s*[\'"][^\'"]*[\'"]/', $code) === 1) {
                $files++;
            }
        }

        $this->assertSame(self::EXPECTED_FILES_WITH_A_LOOKUP, $files,
            'The 40 lookups sit in 38 files because `Helpdesk` and `SidebarCustomization` carry '
            . 'two each. A different file count means the distribution has changed.');
    }

    public function test_the_unguarded_sites_are_the_ones_the_host_side_guard_is_for(): void
    {
        $unguarded = array_values(array_filter($this->sites(), fn (array $s): bool => ! $s['guarded']));

        $this->assertCount(self::EXPECTED_UNGUARDED_SITES, $unguarded, sprintf(
            'Unguarded lookups -- dereferenced with no existence test first, which is the fatal '
            . 'MARKET-002 records: expected %d, found %d.',
            self::EXPECTED_UNGUARDED_SITES,
            count($unguarded)
        ));

        $this->assertCount(
            self::EXPECTED_UNGUARDED_MODULES,
            array_unique(array_column($unguarded, 'module')),
            'The unguarded sites sit in 36 modules; two of them carry two sites each.'
        );
    }

    /**
     * THE TWO THAT GUARD THEMSELVES, NAMED. `LandingPage` matters beyond arithmetic: it is the
     * seeder `HomeController::ensureLandingPageInstalled()` runs on an anonymous first visit, and
     * it CREATES the role when it is absent. That is why that call site is deliberately NOT routed
     * through `ModuleSeedGuard` -- the guard refuses on a missing role and would break the one
     * install path that handles the absence itself.
     */
    public function test_exactly_two_seeders_test_the_lookup_before_using_it(): void
    {
        $guarded = [];

        foreach ($this->sites() as $site) {
            if ($site['guarded']) {
                $guarded[$site['module']] = $site['role'];
            }
        }

        ksort($guarded);
        $expected = self::EXPECTED_GUARDED;
        ksort($expected);

        $this->assertSame($expected, $guarded,
            'The set of seeders that check their own role lookup has changed. If a vendored one '
            . 'started guarding itself, the host-side guard covers less of the tree than the '
            . 'docblocks claim; if `LandingPage` stopped, the anonymous landing install path has '
            . 'lost the handling that keeps it out of the guard.');
    }

    /**
     * THE CENSUS AND THE PRODUCTION READER MUST AGREE, PACKAGE BY PACKAGE.
     *
     * Everything above measures the tree with this file's OWN tokenizer walk, which is the right
     * instrument for a figure but proves nothing about the code that runs in the product. So this
     * case drives `PackageDeclaration::declaredRoleDependencies()` -- the method
     * `ModuleSeedGuard::missingRoles()` calls -- over every package the census found a lookup in,
     * and requires the same role names back.
     *
     * IT IS THE CASE THAT CATCHES THE REAL DEFECT. The first version of that reader was built
     * around `token_get_all` and then appended the comment tokens too, so it read
     * `LynomiaChat`'s NOTE docblock as a lookup. A fixture test caught that (see
     * `ModuleSeedGuardTest::test_a_commented_out_role_lookup_is_not_a_dependency`); this catches it
     * against the shipped tree as well, which is the version that cannot be satisfied by a fixture
     * somebody wrote to match the implementation.
     *
     * NO FRAMEWORK NEEDED: the method is static and reads files.
     */
    public function test_the_production_reader_returns_what_the_census_measured(): void
    {
        $expected = [];

        foreach ($this->sites() as $site) {
            $expected[$site['module']][$site['role']] = true;
        }

        $this->assertNotEmpty($expected, 'premise: the census found packages to compare against.');

        $root = dirname(__DIR__, 3) . '/packages/workdo/';

        foreach ($expected as $module => $roles) {
            $names = array_keys($roles);
            sort($names);

            $this->assertSame(
                $names,
                \App\Support\Modules\PackageDeclaration::declaredRoleDependencies($root . $module),
                "`PackageDeclaration::declaredRoleDependencies()` disagrees with this file's own "
                . "census for `{$module}`. If the reader names MORE roles it is reading something "
                . 'that is not a lookup -- prose in a comment is how it was wrong the first time, '
                . 'and the guard would then refuse an install that is perfectly fine. If it names '
                . 'FEWER, the guard is blind to a role that seeder needs and the fatal is back.'
            );
        }
    }

    /**
     * THE CENSUS TRAP, ASSERTED AS A DIFFERENCE RATHER THAN DESCRIBED. Reading comments finds one
     * more site than stripping them, and that one is prose. If this ever stops differing, either
     * the stripper broke or the prose went -- and the first version of the production reader failed
     * exactly here.
     */
    public function test_reading_comments_instead_of_stripping_them_finds_one_more_site(): void
    {
        $raw = 0;
        $stripped = 0;
        $pattern = '/Role::\s*where\(\s*[\'"]name[\'"]\s*,\s*[\'"][^\'"]*[\'"]/';

        foreach ($this->seederFiles() as $file) {
            $source = (string) file_get_contents($file);
            $raw += preg_match_all($pattern, $source);
            $stripped += preg_match_all($pattern, $this->withoutComments($source));
        }

        $this->assertSame(self::EXPECTED_SITES_WITH_COMMENTS_READ, $raw,
            'A census over this tree that reads comments finds 41 lookups.');

        $this->assertSame(self::EXPECTED_SITES, $stripped,
            'A census that strips comments finds 40.');

        $this->assertSame(1, $raw - $stripped,
            'The difference is the `LynomiaChat` seeder\'s NOTE docblock, which quotes the lookup '
            . 'while explaining it. A difference of 0 means comments are no longer being stripped '
            . 'OR the prose has gone; either way the stripper is no longer being exercised by the '
            . 'real tree and `PackageDeclaration`\'s docblock is wrong.');
    }
}
