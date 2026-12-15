<?php

namespace Tests\Unit\Modules;

use App\Support\Modules\ModuleCompatibility;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MARKET-002 — THE DEPENDENCY CHECK, AND THE THREE DEFECTS THAT MADE IT A GESTURE.
 *
 * `ModuleController::Check_Parent_Module()` is the platform's only compatibility check: it refuses
 * to enable a module whose declared `parent_module` entries are not active. Measured before this
 * file was written, and the measurement is pinned by
 * `PackageDeclarationTest::test_no_vendored_module_declares_a_dependency_today`: **0 of the 70**
 * vendored manifests declare `parent_module`, so the check has never fired in the shipped product.
 * The first package that can declare one is a third-party upload, which is exactly MARKET's
 * subject — so "never fires today" is not "never fires".
 *
 * WHAT WAS WRONG WITH IT, read from the vendored-era source rather than guessed:
 *
 *   1. THE RECURSION'S RESULT WAS THROWN AWAY. The original wrote
 *      `$this->Check_Parent_Module($module);` with no assignment, inside the branch for a parent
 *      that IS active. So the author plainly intended a transitive check, and the platform got a
 *      one-level one: A needs B, B needs C, C is off → the old code enabled A. This class
 *      PROPAGATES the result, which is the author's intent made real, not a new rule.
 *
 *   2. A CYCLE WAS AN INFINITE RECURSION. Two packages naming each other as parents, both active,
 *      recursed until the stack died — an upload-controlled fatal, because the manifest is the
 *      uploader's text. The walk here carries a visited set.
 *
 *   3. "NOT INSTALLED" WAS REPORTED AS "PLEASE ACTIVATE". `module_is_active()` is false both for a
 *      module that is switched off and for one that was never installed, and the old message said
 *      `please activate this module <the whole parent list>` either way. An operator told to
 *      activate something that is not on the installation cannot act on it, and the whole list was
 *      named even when one entry was at fault.
 *
 * The walk is kept PURE — it is handed a parents resolver and a state resolver — because every one
 * of those three defects lives in the walk, and a pure walk can be driven through a cycle, a
 * diamond and a three-deep chain without a package on disk. `check()` is the thin adapter that
 * supplies the real resolvers, and `ModuleCompatibilityGateTest` drives THAT through the real
 * `enable()` handler with real packages.
 */
class ModuleCompatibilityTest extends TestCase
{
    /**
     * @param  array<string, list<string>>  $parents
     * @param  array<string, string>  $states
     */
    private function evaluate(string $module, array $parents, array $states): array
    {
        return ModuleCompatibility::evaluate(
            $module,
            static fn (string $name): array => $parents[$name] ?? [],
            static fn (string $name): string => $states[$name] ?? ModuleCompatibility::STATE_NOT_INSTALLED,
        );
    }

    #[Test]
    public function test_a_module_that_declares_nothing_is_satisfied(): void
    {
        $verdict = $this->evaluate('Alpha', [], []);

        $this->assertTrue($verdict['status']);
        $this->assertSame('', $verdict['msg']);
        $this->assertSame([], $verdict['inactive']);
        $this->assertSame([], $verdict['not_installed']);
    }

    #[Test]
    public function test_an_active_parent_is_satisfied_and_an_inactive_one_is_not(): void
    {
        $satisfied = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta']],
            ['Beta' => ModuleCompatibility::STATE_ACTIVE]
        );

        $this->assertTrue($satisfied['status']);

        $refused = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta']],
            ['Beta' => ModuleCompatibility::STATE_INACTIVE]
        );

        $this->assertFalse($refused['status']);
        $this->assertSame(['Beta'], $refused['inactive']);
        $this->assertSame([], $refused['not_installed']);
        $this->assertStringContainsString('Beta', $refused['msg']);
    }

    /**
     * DEFECT 3. The two reasons a dependency is unsatisfied are different facts and the operator can
     * only act on one of them.
     */
    #[Test]
    public function test_a_parent_that_is_not_installed_is_named_separately_from_one_that_is_switched_off(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta', 'Gamma']],
            [
                'Beta' => ModuleCompatibility::STATE_INACTIVE,
                'Gamma' => ModuleCompatibility::STATE_NOT_INSTALLED,
            ]
        );

        $this->assertFalse($verdict['status']);
        $this->assertSame(['Beta'], $verdict['inactive']);
        $this->assertSame(['Gamma'], $verdict['not_installed']);

        $this->assertStringContainsString('Beta', $verdict['msg']);
        $this->assertStringContainsString('Gamma', $verdict['msg']);
        $this->assertStringContainsString('not installed', $verdict['msg']);
        $this->assertStringContainsString('activate', $verdict['msg']);
    }

    /**
     * DEFECT 1, the one that made the check a gesture: the chain beyond the first level.
     *
     * Alpha needs Beta, Beta is ON, Beta needs Gamma, Gamma is OFF. The old code recursed into Beta
     * and discarded what it found, so Alpha was enabled with its own prerequisite's prerequisite
     * missing.
     */
    #[Test]
    public function test_an_unsatisfied_dependency_two_levels_down_refuses_the_enable(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta'], 'Beta' => ['Gamma']],
            [
                'Beta' => ModuleCompatibility::STATE_ACTIVE,
                'Gamma' => ModuleCompatibility::STATE_INACTIVE,
            ]
        );

        $this->assertFalse($verdict['status'], 'A transitive dependency that is off must refuse the enable.');
        $this->assertSame(['Gamma'], $verdict['inactive']);
        $this->assertStringContainsString('Gamma', $verdict['msg']);
    }

    #[Test]
    public function test_it_reaches_the_third_level_too(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta'], 'Beta' => ['Gamma'], 'Gamma' => ['Delta']],
            [
                'Beta' => ModuleCompatibility::STATE_ACTIVE,
                'Gamma' => ModuleCompatibility::STATE_ACTIVE,
                'Delta' => ModuleCompatibility::STATE_NOT_INSTALLED,
            ]
        );

        $this->assertFalse($verdict['status']);
        $this->assertSame(['Delta'], $verdict['not_installed']);
    }

    /**
     * DEFECT 2. An uploader writes the manifest, so a cycle is attacker-chosen text and the old
     * walk answered it with a stack overflow.
     */
    #[Test]
    public function test_a_cycle_terminates_rather_than_recursing_for_ever(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta'], 'Beta' => ['Alpha']],
            [
                'Alpha' => ModuleCompatibility::STATE_INACTIVE,
                'Beta' => ModuleCompatibility::STATE_ACTIVE,
            ]
        );

        $this->assertTrue(
            $verdict['status'],
            'The module being enabled is the SUBJECT of the walk, so its own inactive state is not '
            . 'a missing dependency of itself — otherwise no cyclic pair could ever be enabled.'
        );
        $this->assertSame([], $verdict['inactive']);
    }

    #[Test]
    public function test_a_module_naming_itself_terminates(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Alpha']],
            ['Alpha' => ModuleCompatibility::STATE_INACTIVE]
        );

        $this->assertTrue($verdict['status']);
    }

    /** A longer cycle, because a visited set that only remembers the previous node would pass the pair. */
    #[Test]
    public function test_a_three_node_cycle_terminates_and_still_reports_what_is_missing(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta'], 'Beta' => ['Gamma'], 'Gamma' => ['Beta', 'Delta']],
            [
                'Beta' => ModuleCompatibility::STATE_ACTIVE,
                'Gamma' => ModuleCompatibility::STATE_ACTIVE,
                'Delta' => ModuleCompatibility::STATE_INACTIVE,
            ]
        );

        $this->assertFalse($verdict['status']);
        $this->assertSame(['Delta'], $verdict['inactive']);
    }

    /** A diamond names the shared dependency once, not twice. */
    #[Test]
    public function test_a_dependency_reached_by_two_paths_is_named_once(): void
    {
        $verdict = $this->evaluate(
            'Alpha',
            ['Alpha' => ['Beta', 'Gamma'], 'Beta' => ['Delta'], 'Gamma' => ['Delta']],
            [
                'Beta' => ModuleCompatibility::STATE_ACTIVE,
                'Gamma' => ModuleCompatibility::STATE_ACTIVE,
                'Delta' => ModuleCompatibility::STATE_INACTIVE,
            ]
        );

        $this->assertFalse($verdict['status']);
        $this->assertSame(['Delta'], $verdict['inactive']);
    }

    /**
     * THE CEILING IS A REFUSAL, NEVER A SILENT PASS.
     *
     * `MAX_NODES` bounds a manifest graph that is merely enormous — the visited set is what
     * terminates a CYCLE, this is what stops one enable request reading a thousand manifests. A
     * ceiling that answered "satisfied" would be a bypass: declare a long enough chain and the
     * check stops looking.
     */
    #[Test]
    public function test_a_graph_larger_than_the_ceiling_is_refused_rather_than_passed(): void
    {
        $parents = [];
        $states = [];
        $depth = ModuleCompatibility::MAX_NODES + 50;

        for ($i = 0; $i < $depth; $i++) {
            $parents['n' . $i] = ['n' . ($i + 1)];
            $states['n' . ($i + 1)] = ModuleCompatibility::STATE_ACTIVE;
        }

        $verdict = $this->evaluate('n0', $parents, $states);

        $this->assertFalse($verdict['status'], 'An unbounded chain must refuse, not pass.');
        $this->assertTrue($verdict['exhausted']);
        $this->assertStringContainsString('dependencies', $verdict['msg']);

        // And a chain just inside the ceiling still answers on its merits.
        $short = [];
        $shortStates = [];

        for ($i = 0; $i < 10; $i++) {
            $short['n' . $i] = ['n' . ($i + 1)];
            $shortStates['n' . ($i + 1)] = ModuleCompatibility::STATE_ACTIVE;
        }

        $inside = $this->evaluate('n0', $short, $shortStates);

        $this->assertTrue($inside['status']);
        $this->assertFalse($inside['exhausted']);
    }

    /**
     * THE STATE OF EVERY DECLARED DEPENDENCY, for the reviewer's screen.
     *
     * A reviewer looking at a pending upload needs to know whether what it asks for is even on the
     * installation, BEFORE approving it — `declared_dependencies` on the review row is a bare
     * comma-joined string today, and a name in it looks the same whether the module is present or
     * imaginary.
     */
    #[Test]
    public function test_it_reports_a_state_for_every_declared_dependency_in_order(): void
    {
        $states = ModuleCompatibility::statesOf(
            ['Beta', 'Gamma', 'Beta'],
            static fn (string $name): string => $name === 'Beta'
                ? ModuleCompatibility::STATE_ACTIVE
                : ModuleCompatibility::STATE_NOT_INSTALLED
        );

        $this->assertSame(
            ['Beta' => ModuleCompatibility::STATE_ACTIVE, 'Gamma' => ModuleCompatibility::STATE_NOT_INSTALLED],
            $states
        );
    }

    #[Test]
    public function test_every_state_describes_itself_and_an_unknown_one_does_not_invent_a_sentence(): void
    {
        foreach (ModuleCompatibility::states() as $state) {
            $this->assertNotSame('', trim(ModuleCompatibility::describe($state)), $state . ' has no sentence.');
        }

        $this->assertSame('', ModuleCompatibility::describe('not_a_state'));
    }

    /**
     * THE ADAPTER, AGAINST THE REAL VENDORED CATALOGUE — and this is the regression guard for the
     * whole change: 70 of 70 modules declare no dependency, so every one of them must still be
     * satisfied, exactly as the old one-level check reported.
     */
    #[Test]
    public function test_every_vendored_module_is_satisfied_through_the_real_adapter(): void
    {
        $directories = glob(base_path('packages/workdo/*/module.json')) ?: [];
        $this->assertGreaterThan(60, count($directories), 'premise: the catalogue is really being read.');

        $refused = [];

        foreach ($directories as $manifest) {
            $name = basename(dirname($manifest));

            if (! ModuleCompatibility::check($name)['status']) {
                $refused[] = $name;
            }
        }

        $this->assertSame([], $refused, 'A vendored module is no longer enableable, which this change must not do.');
    }
}
