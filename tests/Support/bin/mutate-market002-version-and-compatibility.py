#!/usr/bin/env python3
"""
MARKET-002 — MUTATIONS FOR THE VERSION COMPARISON AND THE LIVE COMPATIBILITY CHECK.

Two halves of `MARKET-002`'s remaining (b):

  * VERSION COMPARISON. Nothing in the platform compared two versions; `version` was written in
    `App\\Classes\\Module::find()` and read in one view through `sprintf('%.1f')`. The comparison
    now exists (`App\\Support\\Modules\\ModuleVersion`), the version an upload REPLACES is captured
    in the only window it exists in, and the reviewer is told the direction. Nothing refuses: what
    the platform should DO about a downgrade is an owner decision (`J34`).

  * THE COMPATIBILITY CHECK. `ModuleController::Check_Parent_Module()` is the platform's only
    dependency check and 0 of the 70 vendored manifests declare `parent_module`, so it has never
    fired. It had four defects, and the three that matter are mutated separately below: its own
    recursion's result was discarded (so the chain was never checked), a cycle was an infinite
    recursion over UPLOADER-supplied text, and "not installed" was reported as "please activate".

EACH PREDICATE IS MUTATED ON ITS OWN. The three version hazards in particular are separate
mutations, because each one is a different wrong answer: ordering components as a number, trusting
`version_compare`, and calling an unorderable label "older".

ONE DECLARED, MEASURED, EXPECTED SURVIVOR is at the bottom with its reason, and it is a claim about
my own code that the mutation corrected rather than confirmed.

Run from the repository root:
  python3 tests/Support/bin/mutate-market002-version-and-compatibility.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

VERSION = 'app/Support/Modules/ModuleVersion.php'
COMPAT = 'app/Support/Modules/ModuleCompatibility.php'
CONTROLLER = 'app/Http/Controllers/ModuleController.php'
TRUST = 'app/Support/Modules/ModuleTrust.php'
DETAIL = 'resources/views/module/review-detail.blade.php'

UNIT_VERSION = 'tests/Unit/Modules/ModuleVersionTest.php'
UNIT_COMPAT = 'tests/Unit/Modules/ModuleCompatibilityTest.php'
GATE = 'tests/Feature/Modules/ModuleCompatibilityGateTest.php'
UPLOAD = 'tests/Feature/Marketplace/UploadedModuleVersionIsComparedTest.php'

WALK = (
    "        $depth = max(count($left), count($right));\n"
    "\n"
    "        for ($i = 0; $i < $depth; $i++) {\n"
    "            $l = $left[$i] ?? 0;\n"
    "            $r = $right[$i] ?? 0;\n"
    "\n"
    "            if ($l !== $r) {\n"
    "                return $l > $r ? 1 : -1;\n"
    "            }\n"
    "        }\n"
    "\n"
    "        return 0;"
)

RECURSE = (
    "            if ($state === self::STATE_ACTIVE) {\n"
    "                foreach ($parentsOf($name) as $parent) {\n"
    "                    $queue[] = $parent;\n"
    "                }\n"
    "\n"
    "                continue;\n"
    "            }"
)

NOT_INSTALLED = (
    "            if ($state === self::STATE_NOT_INSTALLED) {\n"
    "                $notInstalled[] = $name;\n"
    "\n"
    "                continue;\n"
    "            }"
)

MUTATIONS = [
    # ---------------------------------------------------------------------------------------------
    # THE VERSION COMPARISON
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='the comparison becomes version_compare() -- the stdlib answer, which calls 1 -> 1.0 an upgrade',
        path=VERSION,
        old=WALK,
        new='        return version_compare((string) $a, (string) $b);',
        test_file=UNIT_VERSION,
        filter='test_a_missing_trailing_component_is_the_same_version_not_an_upgrade',
    ),
    Mutation(
        name='a missing trailing component is no longer zero, so 1 and 1.0 differ',
        path=VERSION,
        old='            $l = $left[$i] ?? 0;',
        new='            $l = $left[$i] ?? 1;',
        test_file=UNIT_VERSION,
        filter='test_a_missing_trailing_component_is_the_same_version_not_an_upgrade',
    ),
    Mutation(
        name='the ordering is reversed, so every upgrade reads as a downgrade',
        path=VERSION,
        old='                return $l > $r ? 1 : -1;',
        new='                return $l > $r ? -1 : 1;',
        test_file=UNIT_VERSION,
        filter='test_a_plain_upgrade_and_a_plain_downgrade',
    ),
    Mutation(
        name='the component-by-component walk is replaced by a FLOAT comparison, so 1.10 sorts below 1.9',
        path=VERSION,
        old=WALK,
        new='        return (float) $a <=> (float) $b;',
        test_file=UNIT_VERSION,
        filter='test_a_dotted_version_orders_by_component_and_not_as_a_number',
    ),
    Mutation(
        name='the accepted-shape guard is dropped, so an unorderable label is ordered anyway',
        path=VERSION,
        old="        if (preg_match('/^\\d+(\\.\\d+)*$/', $label) !== 1) {\n            return null;\n        }",
        new='        /* guard dropped */',
        test_file=UNIT_VERSION,
        filter='test_an_unorderable_label_is_refused_rather_than_ordered',
    ),
    Mutation(
        name='an unorderable label is called a DOWNGRADE instead of unknown',
        path=VERSION,
        old='            default => self::NOT_COMPARABLE,',
        new='            default => self::DOWNGRADE,',
        test_file=UNIT_VERSION,
        filter='test_an_unorderable_label_is_refused_rather_than_ordered',
    ),
    Mutation(
        name='the label width stops matching the register column, so a label it cannot store is compared',
        path=VERSION,
        old="        if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {",
        new="        if ($label === '') {",
        test_file=UNIT_VERSION,
        filter='test_a_label_too_long_for_the_register_is_not_comparable',
    ),
    Mutation(
        name='a leading v is no longer read, so v1.7 cannot be compared at all',
        path=VERSION,
        old="        if ($label[0] === 'v' || $label[0] === 'V') {\n            $label = substr($label, 1);\n        }",
        new='        /* leading v kept */',
        test_file=UNIT_VERSION,
        filter='test_a_leading_v_is_read_and_a_component_is_read_as_an_integer',
    ),
    Mutation(
        name='an empty previous version stops reading as a first install',
        path=VERSION,
        old="        if ($installed === null || trim($installed) === '') {",
        new='        if ($installed === null) {',
        test_file=UNIT_VERSION,
        filter='test_an_absent_previous_version_is_a_first_install_whatever_the_upload_declares',
    ),

    # ---------------------------------------------------------------------------------------------
    # THE VERSION A REAL UPLOAD REPLACED -- the capture, and the column it lands in
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='install() stops reading the version it is about to overwrite',
        path=CONTROLLER,
        old='                $replacedVersion = PackageDeclaration::declaredVersion($extractPath);\n'
            '                $installedName = PackageDeclaration::manifest($extractPath)[\'name\'] ?? null;',
        new="                $installedName = PackageDeclaration::manifest($extractPath)['name'] ?? null;",
        test_file=UPLOAD,
        filter='test_replacing_a_package_with_an_older_one_is_recorded_as_a_downgrade',
    ),
    Mutation(
        name='the register stops storing the replaced version',
        path=TRUST,
        old="                    'replaced_version' => $replacedVersion,",
        new="                    'replaced_version' => null,",
        test_file=UPLOAD,
        filter='test_replacing_a_package_with_a_newer_one_is_recorded_as_an_upgrade',
    ),
    Mutation(
        name="the reviewer's screen stops stating the direction in words",
        path=DETAIL,
        old='                                {{ \\App\\Support\\Modules\\ModuleVersion::describe($versionVerdict) }}',
        new='                                {{-- sentence removed --}}',
        test_file=UPLOAD,
        filter='test_the_review_screen_states_the_direction_and_does_not_refuse_the_upload',
    ),
    Mutation(
        name="the reviewer's screen stops resolving each declared dependency",
        path=DETAIL,
        old='                                                {{ \\App\\Support\\Modules\\ModuleCompatibility::describe($state) }}',
        new='                                                {{-- state removed --}}',
        test_file=UPLOAD,
        filter='test_the_review_screen_resolves_each_declared_dependency_against_the_platform',
    ),

    # ---------------------------------------------------------------------------------------------
    # THE COMPATIBILITY CHECK
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='THE SHIPPED DEFECT RESTORED: the walk stops following an active parent, so the chain is unchecked',
        path=COMPAT,
        old=RECURSE,
        new='            if ($state === self::STATE_ACTIVE) {\n                continue;\n            }',
        test_file=UNIT_COMPAT,
        filter='test_an_unsatisfied_dependency_two_levels_down_refuses_the_enable',
    ),
    Mutation(
        name='the visited set no longer holds the module being enabled, so a cyclic pair refuses itself',
        path=COMPAT,
        old='        $visited = [$module => true];',
        new='        $visited = [];',
        test_file=UNIT_COMPAT,
        filter='test_a_cycle_terminates_rather_than_recursing_for_ever',
    ),
    Mutation(
        name='the visited check is dropped, so a cycle runs to the node ceiling instead of terminating',
        path=COMPAT,
        old="            if (! is_string($name) || trim($name, self::PADDING) === '' || isset($visited[$name])) {",
        new="            if (! is_string($name) || trim($name, self::PADDING) === '') {",
        test_file=UNIT_COMPAT,
        filter='test_a_three_node_cycle_terminates_and_still_reports_what_is_missing',
    ),
    Mutation(
        name='"not installed" collapses back into "switched off", which an operator cannot act on',
        path=COMPAT,
        old=NOT_INSTALLED,
        new='            /* collapsed */',
        test_file=UNIT_COMPAT,
        filter='test_a_parent_that_is_not_installed_is_named_separately_from_one_that_is_switched_off',
    ),
    Mutation(
        name='the node ceiling answers "satisfied" instead of refusing, which is a bypass by chain length',
        path=COMPAT,
        old="        $status = $inactive === [] && $notInstalled === [] && ! $exhausted;",
        new='        $status = $inactive === [] && $notInstalled === [];',
        test_file=UNIT_COMPAT,
        filter='test_a_graph_larger_than_the_ceiling_is_refused_rather_than_passed',
    ),
    Mutation(
        name="statesOf() goes back to PHP's default trim, whose charlist includes NUL",
        path=COMPAT,
        old='            $name = trim($name, self::PADDING);',
        new='            $name = trim($name);',
        test_file=GATE,
        filter='test_a_dependency_name_that_escapes_the_package_root_is_not_installed',
    ),

    # ---------------------------------------------------------------------------------------------
    # THE WIRING -- the check exists and the handler really consults it
    # ---------------------------------------------------------------------------------------------
    Mutation(
        name='Check_Parent_Module() stops consulting the check and always answers satisfied',
        path=CONTROLLER,
        old="        return ['status' => $verdict['status'], 'msg' => $verdict['msg']];",
        new="        return ['status' => true, 'msg' => ''];",
        test_file=GATE,
        filter='test_a_module_whose_declared_parent_is_switched_off_is_refused_and_stays_disabled',
    ),
    Mutation(
        name='the refusal message stops naming the modules that are not installed',
        path=COMPAT,
        old="            $parts[] = __('These add-ons are required but not installed: :modules.', ['modules' => implode(', ', $notInstalled)]);",
        new="            $parts[] = __('This add-on cannot be enabled.');",
        test_file=GATE,
        filter='test_a_declared_parent_that_is_not_installed_says_so_instead_of_asking_for_activation',
    ),
]

# -------------------------------------------------------------------------------------------------
# A DECLARED, MEASURED, EXPECTED SURVIVOR — and it is a correction to my own claim, not a footnote.
#
# `ModuleCompatibility::directoryOf()` confines the name through `ConfinedDirectory::safeSegment()`
# and `::within()`, the same pair `RemovableModule` uses, and I wrote that this is what refuses a
# hostile dependency name. Replacing both calls with a bare
# `base_path('packages/workdo/' . $name)` SURVIVES every test in this set — measured, not assumed.
#
# The reason: `stateResolver()` also asks `ModuleFacade::has($name)`, which is an `in_array` against
# the literal basenames of the package directories, so `../../config`, `Api/src`, `.` and `Api\0`
# are all refused there even with no confinement at all, and the parents resolver can only reach a
# `module.json` that a traversal happens to land on — of which there are none in this tree.
#
# So the confinement is DECLARED DEFENCE IN DEPTH and the `has()` check is what currently bites. It
# is kept because `has()` is not a path control and was never written as one: it answers "is this an
# installed module", and a future caller resolving a directory without it would otherwise read a
# manifest from anywhere in the filesystem. The load-bearing predicate for the NUL case is the
# PADDING charlist (mutation 20 above, caught), not the confinement.
#
# Listed here rather than run, because a run that prints a survivor every time trains its reader to
# ignore survivors.
# -------------------------------------------------------------------------------------------------

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
