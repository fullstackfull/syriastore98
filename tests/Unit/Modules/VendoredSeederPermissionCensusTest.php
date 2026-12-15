<?php

namespace Tests\Unit\Modules;

use App\Support\Modules\PackageDeclaration;
use PHPUnit\Framework\TestCase;

/**
 * MARKET-002 — THE PERMISSION REVIEW INPUT, MEASURED AGAINST THE VENDORED TREE.
 * =================================================================================================
 *
 * `MARKET-002` is «مراجعات أمنية وتوافق وإصدارات وصلاحيات» — security, compatibility, versioning and
 * **permission** reviews — and `PackageDeclaration::declaredPermissions()` is the permission half.
 * Until 2026-12-01 it was keyed on a single spelling, `$permissions`, and its own docblock asserted
 * that *"all 70 vendored modules use"* it.
 *
 * **MEASURED, THE TREE USES SIX SPELLINGS AND ONE OF THEM IS A TYPO:**
 *
 *     $permissions              29 files
 *     $permission                8 files
 *     $superadminPermissions     1
 *     $superadmin_permissions    1
 *     $company_permissions       1
 *     $companyPermissiom         1   <- in the vendored source, not here
 *
 * so the reader reported **114** of **173** declared names and answered `[]` for **ten** modules.
 * `[]` is not a shrug in this class's contract — it means *"a seeder was read and declared
 * nothing"* — so the review record stated that `Marketing` asks for no permissions when it asks
 * for 23, and `Helpdesk` when it asks for 18. A reviewer reading that approves a package they have
 * been told wants nothing. That is the same false reassurance as the unreadable-seeder branch
 * closed for `MARKET-004`, in the other half of the same input.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE EXISTS RATHER THAN A SENTENCE IN THE DOCBLOCK
 * -------------------------------------------------------------------------------------------------
 *
 * The claim it replaces was a sentence in a docblock, and it was wrong for as long as it stood
 * because nothing measured it. The figures below are therefore asserted against the real tree in
 * BOTH directions: a module that starts declaring names the reader cannot see fails here, and so
 * does one whose count moves for any other reason. That is the standing lesson of this repository's
 * model-caching paragraph — **a duplicated figure is only safe if something checks it** — and these
 * figures are duplicated into two docblocks on purpose, because that is where a reader meets them.
 *
 * **THE CENSUS IS KEYED ON THE UNION OF TWO QUESTIONS, like the reader it checks**, and it computes
 * them independently rather than calling the reader — otherwise it would agree with the
 * implementation by construction and measure nothing. CLAUDE.md §3's rule in its sharpest form: a
 * list of dangerous spellings is always short by the one nobody thought of, and here the one nobody
 * thought of was already in the tree with a typo in it.
 *
 * A UNIT TEST with no framework boot: it reads files and tokenizes them.
 */
final class VendoredSeederPermissionCensusTest extends TestCase
{
    private const EXPECTED_MODULES_WITH_A_SEEDER = 70;

    private const EXPECTED_NAMES = 173;

    /** How many the single-spelling reader used to see; kept so the gap stays legible. */
    private const NAMES_THE_OLD_SPELLING_KEY_SAW = 114;

    /** Modules whose names were entirely invisible to the old key, and how many each declares. */
    private const WAS_INVISIBLE = [
        'Campaigns' => 2,
        'Duo2FA' => 1,
        'FrequentlyProduct' => 1,
        'GoogleAuthentication' => 3,
        'Helpdesk' => 18,
        'Marketing' => 23,
        'ProductQuickView' => 4,
        'SidebarCustomization' => 4,
        'ThemeCustomizer' => 2,
        'WholesaleProduct' => 1,
    ];

    /** What each half of the union key reaches on its own; see the case that asserts it. */
    private const NAMES_BY_NAME_KEY_ALONE = 173;

    private const NAMES_BY_USE_KEY_ALONE = 168;

    /** The modules the use-key half alone would miss, and how many names each. */
    private const USE_KEY_ALONE_MISSES = ['Campaigns' => 2, 'GoogleAuthentication' => 3];

    /** Every array-variable spelling the tree uses, and in how many seeder files. */
    private const SPELLINGS = [
        'companyPermissiom' => 1,
        'company_permissions' => 1,
        'permission' => 8,
        'permissions' => 29,
        'superadminPermissions' => 1,
        'superadmin_permissions' => 1,
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3) . '/packages/workdo';
    }

    /** @return array<string, list<string>> module => its seeder files */
    private function seedersByModule(): array
    {
        $out = [];

        foreach (glob($this->root() . '/*', GLOB_ONLYDIR) ?: [] as $package) {
            $files = array_merge(
                glob($package . '/src/database/seeders/*.php') ?: [],
                glob($package . '/src/Database/Seeders/*.php') ?: [],
            );

            if ($files !== []) {
                sort($files);
                $out[basename($package)] = $files;
            }
        }

        ksort($out);

        return $out;
    }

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
     * The names one seeder declares, computed HERE rather than by calling the reader.
     *
     * Independently, because a census that calls the implementation it checks agrees with it by
     * construction. This is the same union key stated in words in `declaredPermissions()`'s
     * docblock, written a second time on purpose.
     *
     * @return list<string>
     */
    private function namesIn(string $code): array
    {
        $variables = [];

        if (preg_match_all('/\$(\w*[Pp]ermissio\w*)\s*=\s*\[/', $code, $byName)) {
            foreach ($byName[1] as $variable) {
                $variables[$variable] = true;
            }
        }

        if (preg_match_all('/foreach\s*\(\s*\$(\w+)\s+as\s+[^)]*\)\s*\{?(.{0,900})/s', $code, $byUse, PREG_SET_ORDER)) {
            foreach ($byUse as $hit) {
                if (str_contains($hit[2], 'Permission::')) {
                    $variables[$hit[1]] = true;
                }
            }
        }

        $names = [];

        foreach (array_keys($variables) as $variable) {
            if (! preg_match('/\$' . preg_quote($variable, '/') . '\s*=\s*\[(.*?)\]\s*;/s', $code, $block)) {
                continue;
            }

            if (! preg_match_all('/([\'"])((?:(?!\1).)*)\1/s', $block[1], $literals)) {
                continue;
            }

            foreach ($literals[2] as $literal) {
                $literal = trim($literal);

                if ($literal !== '') {
                    $names[] = $literal;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return array<string, list<string>> module => its declared permission names */
    private function declaredByModule(): array
    {
        $out = [];

        foreach ($this->seedersByModule() as $module => $files) {
            $names = [];

            foreach ($files as $file) {
                foreach ($this->namesIn($this->withoutComments((string) file_get_contents($file))) as $name) {
                    $names[] = $name;
                }
            }

            $names = array_values(array_unique($names));
            sort($names);
            $out[$module] = $names;
        }

        return $out;
    }

    /**
     * The names one seeder declares using only ONE half of the union key.
     *
     * @return list<string>
     */
    private function namesByHalf(string $code, bool $byName, bool $byUse): array
    {
        $variables = [];

        if ($byName && preg_match_all('/\$(\w*[Pp]ermissio\w*)\s*=\s*\[/', $code, $m)) {
            foreach ($m[1] as $variable) {
                $variables[$variable] = true;
            }
        }

        if ($byUse && preg_match_all('/foreach\s*\(\s*\$(\w+)\s+as\s+[^)]*\)\s*\{?(.{0,900})/s', $code, $m2, PREG_SET_ORDER)) {
            foreach ($m2 as $hit) {
                if (str_contains($hit[2], 'Permission::')) {
                    $variables[$hit[1]] = true;
                }
            }
        }

        $names = [];

        foreach (array_keys($variables) as $variable) {
            if (preg_match('/\$' . preg_quote($variable, '/') . '\s*=\s*\[(.*?)\]\s*;/s', $code, $block)
                && preg_match_all('/([\'"])((?:(?!\1).)*)\1/s', $block[1], $literals)) {
                foreach ($literals[2] as $literal) {
                    $literal = trim($literal);

                    if ($literal !== '') {
                        $names[] = $literal;
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * HOW MUCH EACH HALF OF THE UNION KEY CONTRIBUTES — and this case exists because my first
     * statement of it was WRONG.
     *
     * The reader's docblock claimed neither key alone was enough, and that `Helpdesk` and
     * `SidebarCustomization` dropped out without the use half. That was true of the OLD narrow
     * `$permission(s)` pattern and false of the widened one: `permissio` matches every one of the
     * six spellings, the typo included, because the typo is in the suffix. Found by a mutation
     * REMOVING the use half and surviving.
     *
     * So the measured truth is that the name half alone closes the whole gap and the use half is
     * **defence in depth**. Both figures are pinned, in both directions, so the redundancy cannot
     * silently become load-bearing (which would mean a new spelling has appeared outside
     * `permissio`) and the sufficiency cannot silently lapse.
     */
    public function test_each_half_of_the_union_reaches_exactly_what_was_measured(): void
    {
        $byName = 0;
        $byUse = 0;
        $missedByUse = [];

        foreach ($this->seedersByModule() as $module => $files) {
            $nameNames = [];
            $useNames = [];
            $bothNames = [];

            foreach ($files as $file) {
                $code = $this->withoutComments((string) file_get_contents($file));

                foreach ($this->namesByHalf($code, true, false) as $n) {
                    $nameNames[] = $n;
                }

                foreach ($this->namesByHalf($code, false, true) as $n) {
                    $useNames[] = $n;
                }

                foreach ($this->namesIn($code) as $n) {
                    $bothNames[] = $n;
                }
            }

            $nameNames = array_unique($nameNames);
            $useNames = array_unique($useNames);
            $bothNames = array_unique($bothNames);

            $byName += count($nameNames);
            $byUse += count($useNames);

            if (count($bothNames) > count($useNames)) {
                $missedByUse[$module] = count($bothNames) - count($useNames);
            }
        }

        $this->assertSame(self::NAMES_BY_NAME_KEY_ALONE, $byName,
            'The NAME half of the union key reaches a different number of names than measured. '
            . 'It is the half that closes the whole gap, so a drop here is a real loss of review '
            . 'input; a rise means a spelling appeared that the use half had been covering.');

        $this->assertSame(self::NAMES_BY_USE_KEY_ALONE, $byUse,
            'The USE half reaches a different number than measured.');

        $this->assertSame(self::EXPECTED_NAMES, $byName,
            'The name half alone no longer reaches the full declared set, so the use half has '
            . 'become load-bearing. That means a permission array is named outside `permissio` -- '
            . 'read it, and correct the "defence in depth" wording in PackageDeclaration, which '
            . 'would then be false.');

        ksort($missedByUse);
        $expected = self::USE_KEY_ALONE_MISSES;
        ksort($expected);

        $this->assertSame($expected, $missedByUse,
            'The set of modules the use half alone would miss has changed.');
    }

    public function test_the_premise_that_the_tree_is_the_size_the_figures_were_taken_over(): void
    {
        $this->assertCount(self::EXPECTED_MODULES_WITH_A_SEEDER, $this->seedersByModule(),
            'The number of vendored modules carrying a seeder has changed, so every figure here '
            . 'was taken over a different tree. Re-measure before adjusting any of them.');
    }

    public function test_the_tree_declares_the_number_of_permission_names_the_docblocks_state(): void
    {
        $total = 0;

        foreach ($this->declaredByModule() as $names) {
            $total += count($names);
        }

        $this->assertSame(self::EXPECTED_NAMES, $total, sprintf(
            'The vendored seeders declare %d permission names and `PackageDeclaration` states %d. '
            . 'Both its class docblock and `declaredPermissions()` quote this figure, and a figure '
            . 'in a docblock that nothing checks is how the single-spelling claim stayed wrong.',
            $total,
            self::EXPECTED_NAMES
        ));
    }

    /**
     * THE READER AGREES WITH THE CENSUS, module by module — the assertion that actually protects
     * the review record.
     *
     * Per module rather than on the total, because two errors can cancel in a sum: the reader could
     * miss three names in one module and invent three in another and the total would hold.
     */
    public function test_the_reader_finds_exactly_what_the_tree_declares_module_by_module(): void
    {
        $disagreements = [];

        foreach ($this->declaredByModule() as $module => $expected) {
            $actual = PackageDeclaration::declaredPermissions($this->root() . '/' . $module);

            $actual = is_array($actual) ? $actual : [];
            sort($actual);

            if ($actual !== $expected) {
                $disagreements[$module] = [
                    'missed' => array_values(array_diff($expected, $actual)),
                    'invented' => array_values(array_diff($actual, $expected)),
                ];
            }
        }

        $this->assertSame([], $disagreements, sprintf(
            "`declaredPermissions()` and this census disagree for %d module(s):\n%s\n\n"
            . "A MISSED name is the defect this file was written for: the reader answers `[]`, "
            . "which its contract makes mean \"read and declared nothing\", and the review record "
            . "then states that a package asks for no permissions when it asks for some. An "
            . "INVENTED name is the other direction and is just as bad -- a reviewer would be "
            . "shown a permission the package never requests.",
            count($disagreements),
            json_encode($disagreements, JSON_PRETTY_PRINT)
        ));
    }

    /**
     * THE TEN MODULES THE OLD KEY COULD NOT SEE, named — so the gap this closed stays legible and a
     * regression into it is reported as the specific loss it would be.
     */
    public function test_the_ten_modules_the_old_spelling_key_missed_are_read_now(): void
    {
        $declared = $this->declaredByModule();

        foreach (self::WAS_INVISIBLE as $module => $count) {
            $this->assertArrayHasKey($module, $declared,
                "{$module} no longer carries a seeder, so this row needs re-measuring");

            $actual = PackageDeclaration::declaredPermissions($this->root() . '/' . $module);

            $this->assertIsArray($actual, "{$module}'s seeder could not be read at all");

            $this->assertCount($count, $actual, sprintf(
                '%s declares %d permission names and the reader found %d. Before 2026-12-01 it '
                . 'found NONE for this module, and reported that as `[]` -- read, declared nothing.',
                $module,
                $count,
                count($actual)
            ));
        }
    }

    /**
     * AND THE SPELLINGS THEMSELVES, because the argument for the union key is that there are six of
     * them and one is a typo. If a seventh appears, this fails and somebody reads it — which is the
     * only way a key keyed on spelling could ever be trusted, and precisely why the reader is not
     * keyed on spelling alone.
     */
    public function test_the_tree_uses_exactly_the_array_spellings_the_docblocks_name(): void
    {
        $found = [];

        foreach ($this->seedersByModule() as $files) {
            foreach ($files as $file) {
                $code = $this->withoutComments((string) file_get_contents($file));

                if (preg_match_all('/\$(\w*[Pp]ermissio\w*)\s*=\s*\[/', $code, $m)) {
                    foreach (array_unique($m[1]) as $variable) {
                        $found[$variable] = ($found[$variable] ?? 0) + 1;
                    }
                }
            }
        }

        ksort($found);
        $expected = self::SPELLINGS;
        ksort($expected);

        $this->assertSame($expected, $found,
            'The set of array-variable spellings holding permission names has changed. The reader '
            . 'is keyed on the UNION of name and use precisely so a new spelling costs nothing -- '
            . 'but the docblocks name these six, and a reader meeting a stale list is the problem '
            . 'this file exists to prevent.');
    }

    /**
     * THE GAP THE OLD KEY LEFT, asserted as a NUMBER rather than described.
     *
     * Recomputes what a `$permissions`-only reader would have found and requires it to still be
     * 114 against 173. If that difference ever closes on its own — a vendored update normalising
     * the spellings — this fails and the docblocks' story needs rewriting rather than quietly
     * becoming untrue.
     */
    public function test_the_single_spelling_key_would_still_miss_what_the_record_says_it_missed(): void
    {
        $total = 0;

        foreach ($this->seedersByModule() as $files) {
            $names = [];

            foreach ($files as $file) {
                $code = $this->withoutComments((string) file_get_contents($file));

                if (preg_match_all('/\$permissions\s*=\s*\[(.*?)\]\s*;/s', $code, $blocks)) {
                    foreach ($blocks[1] as $block) {
                        if (preg_match_all('/([\'"])((?:(?!\1).)*)\1/s', $block, $literals)) {
                            foreach ($literals[2] as $literal) {
                                $literal = trim($literal);

                                if ($literal !== '') {
                                    $names[] = $literal;
                                }
                            }
                        }
                    }
                }
            }

            $total += count(array_unique($names));
        }

        $this->assertSame(self::NAMES_THE_OLD_SPELLING_KEY_SAW, $total, sprintf(
            'A `$permissions`-only reader finds %d names today; the record says it found %d of '
            . '%d. If the vendored tree has normalised its spellings, say so rather than letting '
            . 'the figures drift.',
            $total,
            self::NAMES_THE_OLD_SPELLING_KEY_SAW,
            self::EXPECTED_NAMES
        ));
    }
}
