<?php

namespace App\Support\Modules;

use App\Support\Filesystem\ConfinedDirectory;
use App\Support\Filesystem\PathNotConfined;

/**
 * MARKET-002 — THE DEPENDENCY CHECK, MADE REAL.
 *
 * `ModuleController::Check_Parent_Module()` is the platform's only compatibility check: a module
 * whose declared `parent_module` entries are not active may not be enabled. It is now THIS class;
 * the controller method delegates and keeps its `['status' => bool, 'msg' => string]` contract so
 * the two call sites in `enable()` are unchanged.
 *
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 * IT HAS NEVER FIRED, AND THAT IS A MEASUREMENT, NOT AN ESTIMATE
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * **0 of the 70** vendored `module.json` manifests declare `parent_module` — measured, and pinned
 * in both directions by `PackageDeclarationTest::test_no_vendored_module_declares_a_dependency_today`
 * and by `ModuleCompatibilityTest::test_every_vendored_module_is_satisfied_through_the_real_adapter`.
 * So for the shipped catalogue this check is dead code, and NOTHING in the behaviour of those 70
 * modules changes here. The first package that can declare a dependency is a third-party upload —
 * `ModuleController::install()` writes whatever manifest the archive carries — which is precisely
 * MARKET's subject. Dependencies were NOT added to any vendored manifest to make the check live:
 * that would be fabricating a dependency the vendor never declared.
 *
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 * THE THREE DEFECTS THIS FIXES. Each one read out of the vendored-era source.
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 *  1. THE RECURSION'S RESULT WAS DISCARDED. The original, inside the branch for a parent that IS
 *     active, wrote `$this->Check_Parent_Module($module);` — no assignment, nothing read. The
 *     author's intent is unmistakable and the product got one level of it: A needs B, B needs C,
 *     C is off, and A was enabled. Propagating the result is that intent made real. It is NOT a new
 *     business rule — the rule "a module whose prerequisites are not active may not be enabled" is
 *     the vendor's, and this applies it to the chain the vendor already walked.
 *
 *  2. A CYCLE WAS AN INFINITE RECURSION. Two manifests naming each other, both active, recursed
 *     until the stack died. The manifest is the UPLOADER's text, so that is an upload-controlled
 *     fatal reachable from the enable door. The walk carries a visited set, seeded with the module
 *     being enabled: it is the SUBJECT of the walk, so its own inactive state is not a missing
 *     dependency of itself — otherwise no cyclic pair could ever be enabled at all.
 *
 *  3. "NOT INSTALLED" WAS REPORTED AS "PLEASE ACTIVATE", and the message named the WHOLE parent
 *     list whichever entry was at fault. `module_is_active()` returns false for a module that is
 *     switched off and for one that was never installed, and those are different facts: an
 *     operator can act on the first and not on the second. They are separated here, and the
 *     message names only the entries that are actually unsatisfied.
 *
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 * WHY THE WALK IS PURE
 * ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `evaluate()` takes a parents resolver and a state resolver. All three defects live in the walk,
 * and a pure walk can be driven through a cycle, a diamond and a three-deep chain with no package
 * on disk and no `add_on_managers` row — which matters here because the vendored tree cannot supply
 * any of those shapes and adding a fixture to `packages/workdo/` is forbidden and would break three
 * other censuses that count exactly 70 manifests.
 *
 * `check()` is the thin adapter. It reads declared parents through
 * `PackageDeclaration::declaredDependencies()` rather than repeating the controller's
 * `json_decode` + `foreach`, which also removes a second upload-controlled fatal: a manifest
 * declaring `"parent_module": "Beta"` — a string, not a list — made `foreach` throw a TypeError in
 * the old code, while `declaredDependencies()` answers `[]` for a non-list and filters non-string
 * entries. Installedness and activity come from `App\Facades\ModuleFacade` and `module_is_active()`,
 * the metadata the platform already keys on; no second module registry is built here.
 *
 * NOTE FOR ANY TEST THAT DRIVES THE ADAPTER (CLAUDE.md): `module_is_active()` resolves its
 * principal from `Auth::check()` FIRST, so with nobody signed in it answers false for an enabled
 * module and every dependency reads as merely inactive. `ModuleCompatibilityGateTest` signs a
 * platform operator in, and `ModuleLoadingPremiseTest` asserts the trap itself.
 */
final class ModuleCompatibility
{
    /** Installed and switched on. */
    public const STATE_ACTIVE = 'active';

    /** Installed and switched off. The operator can act on this. */
    public const STATE_INACTIVE = 'inactive';

    /** Not on this installation at all. The operator cannot act on this. */
    public const STATE_NOT_INSTALLED = 'not_installed';

    /**
     * A ceiling on the walk, and not a substitute for the visited set.
     *
     * The visited set is what terminates a cycle. This bounds a manifest graph that is merely
     * enormous — a thousand uploaded packages in a chain — so one enable request cannot spend the
     * whole request budget reading manifests. Reaching it is a refusal, never a silent pass.
     */
    public const MAX_NODES = 256;

    /**
     * THE CHARACTERS A NAME MAY BE PADDED WITH, AND `\0` IS DELIBERATELY NOT ONE OF THEM.
     *
     * PHP's `trim()` strips `"\0"` and `"\x0B"` in its DEFAULT charlist, and this was a live defect
     * in the first draft of `statesOf()`, found by its own hostile-name case: a dependency declared
     * as `"Api\0"` was trimmed into `"Api"`, matched the real installed `Api` module, and was
     * reported to the reviewer as *installed and switched off*. That is the sanitise-and-continue
     * shape `RemovableModule::verifiedName()`'s docblock records as an account-takeover-grade
     * mistake in the removal door -- there it destroyed the module the caller did not name; here it
     * would tell a reviewer that an imaginary prerequisite is present. So padding is whitespace and
     * nothing else, and a name carrying a NUL stays intact to be refused by `safeSegment()`.
     */
    private const PADDING = " \t\n\r";

    /** @return list<string> */
    public static function states(): array
    {
        return [self::STATE_ACTIVE, self::STATE_INACTIVE, self::STATE_NOT_INSTALLED];
    }

    /**
     * Walk the declared dependency graph from `$module` and say whether it may be enabled.
     *
     * @param  callable(string): list<string>  $parentsOf
     * @param  callable(string): string  $stateOf
     * @return array{status: bool, msg: string, inactive: list<string>, not_installed: list<string>, exhausted: bool}
     */
    public static function evaluate(string $module, callable $parentsOf, callable $stateOf): array
    {
        $visited = [$module => true];
        $queue = $parentsOf($module);

        $inactive = [];
        $notInstalled = [];
        $exhausted = false;
        $seen = 0;

        while ($queue !== []) {
            $name = array_shift($queue);

            if (! is_string($name) || trim($name, self::PADDING) === '' || isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;

            if (++$seen > self::MAX_NODES) {
                $exhausted = true;

                break;
            }

            $state = $stateOf($name);

            if ($state === self::STATE_ACTIVE) {
                foreach ($parentsOf($name) as $parent) {
                    $queue[] = $parent;
                }

                continue;
            }

            if ($state === self::STATE_NOT_INSTALLED) {
                $notInstalled[] = $name;

                continue;
            }

            $inactive[] = $name;
        }

        $status = $inactive === [] && $notInstalled === [] && ! $exhausted;

        return [
            'status' => $status,
            'msg' => $status ? '' : self::message($inactive, $notInstalled, $exhausted),
            'inactive' => $inactive,
            'not_installed' => $notInstalled,
            'exhausted' => $exhausted,
        ];
    }

    /**
     * The verdict for a module that is really on this installation.
     *
     * @return array{status: bool, msg: string, inactive: list<string>, not_installed: list<string>, exhausted: bool}
     */
    public static function check(string $module): array
    {
        return self::evaluate($module, self::parentsResolver(), self::stateResolver());
    }

    /**
     * The state of each named dependency, in the order given, once per name.
     *
     * For the reviewer's screen: `module_review_records.declared_dependencies` is a comma-joined
     * string, and a name in it looks the same whether the module is installed, switched off, or
     * imaginary. The DECLARED list is stored because it must not change after the upload; the STATE
     * is resolved live, because it is a fact about the platform now and not about the archive.
     *
     * @param  list<string>  $names
     * @param  (callable(string): string)|null  $stateOf
     * @return array<string, string>
     */
    public static function statesOf(array $names, ?callable $stateOf = null): array
    {
        $stateOf ??= self::stateResolver();
        $out = [];

        foreach ($names as $name) {
            if (! is_string($name)) {
                continue;
            }

            $name = trim($name, self::PADDING);

            if ($name === '' || array_key_exists($name, $out)) {
                continue;
            }

            $out[$name] = $stateOf($name);
        }

        return $out;
    }

    /** The reviewer-facing sentence for a state, or '' for a string that is not one. */
    public static function describe(string $state): string
    {
        return match ($state) {
            self::STATE_ACTIVE => __('Installed and switched on.'),
            self::STATE_INACTIVE => __('Installed but switched off, so this add-on cannot be enabled until it is.'),
            self::STATE_NOT_INSTALLED => __('Not installed on this platform, so this add-on can never be enabled as it stands.'),
            default => '',
        };
    }

    /** @return callable(string): list<string> */
    private static function parentsResolver(): callable
    {
        return static function (string $name): array {
            $directory = self::directoryOf($name);

            return $directory === null ? [] : PackageDeclaration::declaredDependencies($directory);
        };
    }

    /** @return callable(string): string */
    private static function stateResolver(): callable
    {
        return static function (string $name): string {
            if (self::directoryOf($name) === null || ! \App\Facades\ModuleFacade::has($name)) {
                return self::STATE_NOT_INSTALLED;
            }

            return module_is_active($name) ? self::STATE_ACTIVE : self::STATE_INACTIVE;
        };
    }

    /**
     * The package directory for a module name, or null when there is not one.
     *
     * Confined through the SAME helper `RemovableModule` uses, so a name carrying a traversal, a
     * NUL or a symlink out of the tree resolves to nothing rather than to a manifest somewhere
     * else. `parent_module` is the uploader's text, so this is reached with attacker-chosen names.
     */
    private static function directoryOf(string $name): ?string
    {
        try {
            $segment = ConfinedDirectory::safeSegment($name, 'module identifier');

            return ConfinedDirectory::within(base_path('packages/workdo'), $segment, 'modules root', 'module directory');
        } catch (PathNotConfined) {
            return null;
        }
    }

    /**
     * @param  list<string>  $inactive
     * @param  list<string>  $notInstalled
     */
    private static function message(array $inactive, array $notInstalled, bool $exhausted): string
    {
        if ($exhausted) {
            return __('This add-on declares more dependencies than can be checked in one request. Reduce the chain and try again.');
        }

        $parts = [];

        if ($inactive !== []) {
            $parts[] = __('Please activate these add-ons first: :modules.', ['modules' => implode(', ', $inactive)]);
        }

        if ($notInstalled !== []) {
            $parts[] = __('These add-ons are required but not installed: :modules.', ['modules' => implode(', ', $notInstalled)]);
        }

        return implode(' ', $parts);
    }
}
