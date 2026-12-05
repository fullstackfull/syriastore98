#!/usr/bin/env python3
"""
MUTATION BATTERY FOR `DisablePathActorCensusTest` (`CTRL-004`).

A census is the one kind of test that can find nothing and report success, so **both premises get a
mutation of their own** and every arm gets one.

TWO OF THESE REPRODUCE MISTAKES THAT WERE REALLY MADE, which is the point of keeping them:

  - `premise-signal-set-loses-a-model` removes `PlatformPilotGroupMember` from the signal set. That
    IS the first draft of this census: it carried the three TABLE names and not the class names, so
    `FeatureControl::removeFromPilotGroup()` -- the method whose name is literally "remove from
    pilot group" -- was invisible to a census hunting for removers on the disable path. It found
    ONE remover where there are two. Caught by measuring before asserting, and the premise case
    exists so the next reader cannot repeat it silently.
  - `the-scheduled-command-map-is-renamed` and `the-origin-verb-const-is-renamed` prove the two
    cross-file reflection reads FAIL CLOSED. A renamed const makes `getConstants()` miss the key,
    and without the `assertArrayHasKey` guard the assertion would compare against nothing -- the
    census-finds-nothing-and-passes shape, arriving through the mechanism meant to prevent drift.

Run from the repository root:  python3 tests/Support/bin/mutate-disable-path-actor-census.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CENSUS = 'tests/Unit/Control/DisablePathActorCensusTest.php'
CONTROL = 'app/Support/Control/FeatureControl.php'
PROVIDER = 'app/Providers/AppServiceProvider.php'
FLAG = 'app/Models/PlatformFeatureFlag.php'
COMMAND = 'app/Console/Commands/ZidProcessEvents.php'
DOWNGRADE = 'tests/Unit/Saas/DowngradeActorCensusTest.php'
GUARD = 'tests/Unit/Saas/SubscriptionLifecycleDestroysNothingTest.php'

MUTATIONS = [
    # ---- both premises first: if they cannot fail, nothing below means anything --------------
    Mutation(
        name='premise-disable-scan-finds-nothing',
        path=CENSUS,
        old='        return $this->methodsNaming(self::DISABLE_SIGNALS);',
        new='        return [];',
        test_file=CENSUS,
        filter='test_premise_the_scan_reads_the_application_and_finds_the_disable_path',
    ),
    # THE FIRST DRAFT'S REAL BUG. See the module docblock.
    Mutation(
        name='premise-signal-set-loses-a-model',
        path=CENSUS,
        old="        'PlatformPilotGroupMember',\n        'platform_pilot_group_members',",
        new="        'platform_pilot_group_members',",
        test_file=CENSUS,
        filter='test_premise_the_signals_reach_every_control_model',
    ),
    # AND THE CONSEQUENCE OF THAT BUG, measured against the census itself rather than the premise:
    # with the class signal gone, `removeFromPilotGroup` drops out of the measured set and the
    # declared/measured comparison fails. So the premise is not the only thing protecting it.
    Mutation(
        name='the-signal-loss-also-halves-the-census',
        path=CENSUS,
        old="        'PlatformPilotGroupMember',\n        'platform_pilot_group_members',\n        'pilot_group',",
        new="        'platform_pilot_group_members',",
        test_file=CENSUS,
        filter='test_every_disable_aware_remover_is_declared',
    ),

    # ---- CTRL-004 at its narrowest -----------------------------------------------------------
    Mutation(
        name='disable-starts-removing-rows',
        path=CONTROL,
        old='    public static function disable(string $key, mixed $actor = null, ?string $note = null): PlatformFeatureFlag\n    {',
        new='    public static function disable(string $key, mixed $actor = null, ?string $note = null): PlatformFeatureFlag\n    {\n        \\App\\Models\\PlatformFeatureFlagTarget::query()->where(\'feature_flag_id\', 0)->delete();',
        test_file=CENSUS,
        filter='test_disabling_a_feature_removes_nothing',
    ),

    # ---- a new disable-aware remover must be declared ----------------------------------------
    Mutation(
        name='a-new-disable-aware-remover-appears',
        path='app/Http/Controllers/PlatformMaintenanceController.php',
        old='class PlatformMaintenanceController extends Controller\n{',
        new='class PlatformMaintenanceController extends Controller\n{\n    public function tidyUpAfterDisable(): void { $flag = \\App\\Models\\PlatformFeatureFlag::query()->first(); $flag->targets()->delete(); }\n',
        test_file=CENSUS,
        filter='test_every_disable_aware_remover_is_declared',
    ),

    # ---- a declared remover that stops removing availability ---------------------------------
    # `withdraw()` reads the row into `$existing` first, so the removal LINE names no model -- which
    # is why the assertion resolves the subject from the whole body. Repointing the query at the
    # flag model is the mistake that would delete a feature's own record.
    Mutation(
        name='a-declared-remover-targets-the-feature-record',
        path=CONTROL,
        old="        $targetKey = trim((string) $targetKey);\n\n        $existing = PlatformFeatureFlagTarget::query()",
        new="        $targetKey = trim((string) $targetKey);\n\n        $existing = PlatformFeatureFlag::query()",
        test_file=CENSUS,
        filter='test_the_declared_removals_touch_only_the_availability_models',
    ),

    # ---- consequence actors on the control models --------------------------------------------
    Mutation(
        name='a-control-model-gains-an-observer',
        path=PROVIDER,
        old='        Order::observe(OrderObserver::class);',
        new='        Order::observe(OrderObserver::class);\n        \\App\\Models\\PlatformFeatureFlag::observe(OrderObserver::class);',
        test_file=CENSUS,
        filter='test_nothing_observes_the_feature_control_models',
    ),
    Mutation(
        name='a-control-model-gains-a-booted-hook',
        path=FLAG,
        old='    public const STATE_OFF = \'off\';',
        new='    public const STATE_OFF = \'off\';\n\n    protected static function booted(): void { static::updated(fn ($f) => $f->targets()->delete()); }',
        test_file=CENSUS,
        filter='test_nothing_observes_the_feature_control_models',
    ),

    # ---- a scheduled command that learns about feature flags ---------------------------------
    # TWO MUTANTS AND THEY ARE EXPECTED TO DIFFER, which is the measurement rather than a slip.
    # The census reads `sourceWithoutComments()`, so prose mentioning a flag must NOT trip it --
    # CLAUDE.md records a census being satisfied by prose about the thing it measures eight times,
    # and this is the other direction of that rule. The comment mutant therefore SURVIVES BY DESIGN
    # and is the evidence that the stripping works; the CODE mutant is the one that must die.
    # (It was written as the comment form first and reported SURVIVED, which is how the pair exists.)
    Mutation(
        name='a-scheduled-command-mentions-a-flag-in-PROSE',
        path=COMMAND,
        old='class ZidProcessEvents extends Command',
        new='// touches PlatformFeatureFlag\nclass ZidProcessEvents extends Command',
        test_file=CENSUS,
        filter='test_no_scheduled_command_is_aware_of_the_disable_path',
    ),
    Mutation(
        name='a-scheduled-command-becomes-disable-aware-in-CODE',
        path=COMMAND,
        old='class ZidProcessEvents extends Command\n{',
        new='class ZidProcessEvents extends Command\n{\n    private function flagsOff(): void { \\App\\Models\\PlatformFeatureFlag::query()->get(); }\n',
        test_file=CENSUS,
        filter='test_no_scheduled_command_is_aware_of_the_disable_path',
    ),

    # ---- the two reflection reads must FAIL CLOSED -------------------------------------------
    Mutation(
        name='the-scheduled-command-map-is-renamed',
        path=DOWNGRADE,
        old='    private const SCHEDULED_COMMAND_FILES = [',
        new='    private const SCHEDULED_COMMAND_FILES_RENAMED = [',
        test_file=CENSUS,
        filter='test_no_scheduled_command_is_aware_of_the_disable_path',
    ),
    Mutation(
        name='the-origin-verb-const-is-renamed',
        path=GUARD,
        old='    private const REMOVAL_VERBS = [',
        new='    private const REMOVAL_VERBS_RENAMED = [',
        test_file=CENSUS,
        filter='test_the_removal_verb_list_has_not_drifted_from_the_existing_guard',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
