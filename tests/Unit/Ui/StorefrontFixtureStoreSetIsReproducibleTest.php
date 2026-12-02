<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 03 — THE FIXTURE'S STORE SET MUST BE REBUILDABLE FROM A CLEAN DATABASE.
 * =================================================================================================
 *
 * WHY THIS EXISTS, measured on 2026-12-01 in this container rather than reasoned about.
 *
 * Every dated Phase 03 capture names its store by slug, and `storefront-matrix.cjs` declares five:
 * `damascus-textiles`, `aleppo-soap`, `p3fixt-no-theme`, `p3fixt-homs-tech`,
 * `p3fixt-latakia-green`. The documented rebuild recipe was three commands:
 *
 *     php artisan migrate:fresh --seed --force
 *     php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
 *     php docs/development/phase-3/tools/seed-storefront-fixture.php
 *
 * Run exactly that way, it produces **two** of the five. `damascus-textiles` and `aleppo-soap` do
 * not exist, and NOTHING SAYS SO:
 *
 *   - There is no `.env` in this repository, so `app()->environment()` is `production`.
 *   - `database/seed-p2dev.php:15` refuses outside `local`/`testing` -- a deliberate safety
 *     control, correctly placed, which creates the operator, the merchant AND both of those two
 *     stores. It threw.
 *   - `php artisan tinker --execute` PRINTS the exception and **exits 0**. Measured: `exit=0` with
 *     `RuntimeException ... refuses to run outside local/testing` on stdout. So a reader chaining
 *     the three commands, or a script with `set -e`, sees success.
 *   - `seed-storefront-fixture.php` then printed `no store with slug damascus-textiles, skipped`
 *     for each absent store and **also exited 0**, because an absent store was treated as a
 *     tolerable condition rather than a broken premise.
 *
 * The cost is not cosmetic. The stylique arm of `P03-A-03`'s axe sweep could not be re-measured in
 * this container, and `PHASE-03-PERFORMANCE-TARGETS.md` recorded T7's residual as unverifiable for
 * that reason -- an evidence base nobody can re-measure, because of one missing environment
 * variable and two tools that exit 0 on failure.
 *
 * SO THIS TEST ASSERTS THE SET RATHER THAN DESCRIBING IT, in four directions. It is a SOURCE test
 * on purpose: the suite runs on `:memory:` and the fixture is a gitignored developer artefact, so
 * what is checkable here is that the declaration, the harness, the refusal and the recipe agree.
 * The measurement itself is a dated run and lives in the evidence directory.
 */
class StorefrontFixtureStoreSetIsReproducibleTest extends TestCase
{
    private const TOOL = 'docs/development/phase-3/tools/seed-storefront-fixture.php';
    private const HARNESS = 'docs/development/phase-3/tools/storefront-matrix.cjs';

    /** The five stores every Phase 03 capture is taken against. */
    private const DECLARED = [
        'damascus-textiles',
        'aleppo-soap',
        'p3fixt-no-theme',
        'p3fixt-homs-tech',
        'p3fixt-latakia-green',
    ];

    private function tool(): string
    {
        return file_get_contents(base_path(self::TOOL));
    }

    /**
     * 1. THE TOOL DECLARES THE SET, in one place, as data.
     *
     * Before this, the five slugs were scattered: two implied by `seed-p2dev.php`, one in
     * `THEMELESS_SLUG`, two in `THEME_STORES`, and the catalogue/media/theme_customizes maps each
     * keyed by a subset. Nothing in the tool knew what a COMPLETE fixture was, which is precisely
     * why it could report success on a fixture missing 40% of it.
     */
    #[Test]
    public function test_the_fixture_tool_declares_the_canonical_store_set(): void
    {
        $tool = $this->tool();

        $this->assertStringContainsString('DECLARED_STORES', $tool,
            'The fixture tool carries no single declaration of the store set it must produce, so '
            . 'no tool and no test can tell a complete fixture from a partial one.');

        $block = $this->declaredStoresBlock($tool);

        foreach (self::DECLARED as $slug) {
            $this->assertStringContainsString("'{$slug}'", $block,
                "DECLARED_STORES omits '{$slug}', which every Phase 03 capture names.");
        }
    }

    /**
     * 2. IT REFUSES AN INCOMPLETE SET. A tool that exits 0 on a fixture it could not build is
     *    worse than one that does nothing, because the next step trusts it.
     */
    #[Test]
    public function test_the_fixture_tool_fails_closed_when_a_declared_store_is_absent(): void
    {
        $tool = $this->tool();

        $this->assertStringContainsString('foreach (DECLARED_STORES as', $tool,
            'Nothing iterates DECLARED_STORES to check the fixture is complete.');

        // The refusal must reach the exit path, not just stdout. `$problems` is the tool's own
        // fail-closed channel: it prints FIXTURE INCOMPLETE and `exit(1)`.
        $this->assertMatchesRegularExpression(
            '/\$problems\[\]\s*=\s*"declared store/',
            $tool,
            'An absent declared store is still only printed, not pushed onto $problems, so the '
            . 'tool exits 0 on a fixture that cannot carry a single Phase 03 capture.'
        );

        // And the diagnosis has to name the cause, because the cause is invisible: the preceding
        // command exited 0.
        $this->assertStringContainsString('APP_ENV=local', $tool,
            'The refusal does not name APP_ENV=local, which is the single reason the two '
            . 'seed-p2dev.php stores are missing and the reason the failure is silent.');
    }

    /**
     * 3. THE HARNESS AND THE TOOL DECLARE THE SAME SET, in both directions.
     *
     * A store the harness can drive but the tool never creates is a capture command that cannot
     * run; a store the tool creates but the harness cannot drive is a fixture row no evidence uses.
     */
    #[Test]
    public function test_the_harness_drives_exactly_the_stores_the_tool_declares(): void
    {
        $harness = file_get_contents(base_path(self::HARNESS));

        $block = substr($harness, strpos($harness, 'const FIXTURE_CUSTOMER'));
        $block = substr($block, 0, strpos($block, '};'));

        preg_match_all("/^\s*'([a-z0-9-]+)':/m", $block, $m);
        $harnessStores = $m[1];

        sort($harnessStores);
        $declared = self::DECLARED;
        sort($declared);

        $this->assertSame($declared, $harnessStores,
            'storefront-matrix.cjs FIXTURE_CUSTOMER and this test\'s declared set disagree, so a '
            . 'capture is either impossible to take or taken against a store nothing seeds.');

        // And the same set must be the one the tool declares, so all three agree.
        $toolBlock = $this->declaredStoresBlock($this->tool());
        foreach ($harnessStores as $slug) {
            $this->assertStringContainsString("'{$slug}'", $toolBlock,
                "The harness drives '{$slug}' but DECLARED_STORES does not name it.");
        }
    }

    /**
     * 4. EVERY PHASE 03 DOCUMENT THAT PRINTS THE CHAIN PRINTS THE WORKING CHAIN.
     *
     * This is the ratchet that matters most, because the broken recipe is COPIED. Measured
     * 2026-12-01: eight files in the repository document
     * `tinker --execute="require base_path('database/seed-p2dev.php')"`, and not one carried
     * `APP_ENV=local`. Five of those eight are other lanes' phase-2 and phase-6 evidence and are
     * deliberately not touched here; this assertion covers the Phase 03 tree, which is this lane's,
     * and the cross-lane occurrences are reported rather than edited.
     */
    #[Test]
    public function test_every_phase_03_copy_of_the_rebuild_recipe_sets_app_env(): void
    {
        $root = base_path('docs/development/phase-3');
        $offenders = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($it as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['md', 'php', 'sh'], true)) {
                continue;
            }

            foreach (file($file->getPathname()) as $n => $line) {
                if (! str_contains($line, "base_path('database/seed-p2dev.php')")) {
                    continue;
                }

                if (! str_contains($line, 'APP_ENV=local')) {
                    $offenders[] = str_replace(base_path() . '/', '', $file->getPathname())
                        . ':' . ($n + 1);
                }
            }
        }

        $this->assertSame([], $offenders,
            "These Phase 03 lines invoke seed-p2dev.php without APP_ENV=local. With no .env the "
            . "guard at seed-p2dev.php:15 throws, `tinker --execute` exits 0 anyway, and the "
            . "recipe silently produces a fixture missing damascus-textiles and aleppo-soap:\n  "
            . implode("\n  ", $offenders));
    }

    private function declaredStoresBlock(string $tool): string
    {
        $at = strpos($tool, 'const DECLARED_STORES');

        if ($at === false) {
            return '';
        }

        $end = strpos($tool, '];', $at);

        return substr($tool, $at, $end === false ? 2000 : $end - $at);
    }
}
