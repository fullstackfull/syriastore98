#!/usr/bin/env python3
"""
MUTATION BATTERY FOR `DowngradeActorCensusTest` (`SAAS-006` / `SAAS-003` / `EX-011`).

A census is the one kind of test that most easily passes for the wrong reason: it can find nothing
and report success. So every arm gets a mutation that should make it fail, and the premise gets one
too, because a premise that cannot fail is not a premise.

THE MUTATION WORTH READING IS `schedule-gains-an-undeclared-command`. It adds
`Schedule::command('subscription:tidy')` to `routes/console.php` and is run against TWO tests:

  - `DowngradeActorCensusTest::test_every_scheduled_command_is_declared_and_removes_no_row`
      -- CAUGHT. The command is not in the declared map, so it reddens whatever it is called.
  - `SubscriptionLifecycleDestroysNothingTest::test_the_schedule_runs_no_plan_limit_prune`
      -- CAUGHT, as of 2026-12-01. **IT SURVIVED WHEN THIS FILE WAS WRITTEN**, and that result is
         what this entry existed to record: the case greps for `prune`, `cleanup`, `clean-up`,
         `purge`, `wipe` and `expire`, and `tidy` is not among them -- while the word `tidy` is in
         that file's OWN docblock, naming *"a 'tidy up after cancellation' job"* as an example of
         what the guard exists to catch. The one spelling its author had written down is the one the
         list did not carry.

THE PAIR WAS THE ARGUMENT FOR THIS FILE AND IS NOW THE RECORD OF A CLOSED HOLE. CLAUDE.md: *a list
of dangerous spellings is always short by the one nobody thought of*. The older case was narrowed on
2026-12-01 -- it keys on the SAFE SET first (every registered command must be declared) and keeps
the word list as a cheap second reading -- so this mutant kills in both files. **Both the before and
the after are kept here deliberately**: the entry's value is the measurement, and deleting the
survived result would leave a reader unable to see why the narrowing happened.

The declaration is read by REFLECTION from this file's subject rather than copied into it, for the
same reason the removal-verb list is: two copies of a census's subject set drift silently and
whichever is shorter keeps passing. `the-declared-command-map-is-renamed` proves that link bites
rather than failing open.

Run from the repository root:  python3 tests/Support/bin/mutate-downgrade-actor-census.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

CENSUS = 'tests/Unit/Saas/DowngradeActorCensusTest.php'
GUARD = 'tests/Unit/Saas/SubscriptionLifecycleDestroysNothingTest.php'
CONSOLE = 'routes/console.php'
PROVIDER = 'app/Providers/AppServiceProvider.php'
OBSERVER = 'app/Observers/OrderObserver.php'
PLAN_CONTROLLER = 'app/Http/Controllers/PlanController.php'

MUTATIONS = [
    # ---- the premise, first: if it cannot fail, nothing below means anything ------------------
    Mutation(
        name='premise-limit-scan-finds-nothing',
        path=CENSUS,
        old='        return $found;\n    }\n\n    /** @return list<string> the removal verbs present in a body */',
        new='        return [];\n    }\n\n    /** @return list<string> the removal verbs present in a body */',
        test_file=CENSUS,
        filter='test_premise_the_scan_reads_the_application_and_cuts_real_methods',
    ),

    # ---- a NEW limit-reading remover must be declared -----------------------------------------
    # `OrderObserver::updated()` already removes nothing; giving a method that DOES remove a limit
    # column to read is the shape of the defect: content pruned because it exceeds a plan.
    Mutation(
        name='a-new-limit-reading-remover-appears',
        path=PLAN_CONTROLLER,
        old='    public function planTrial(Request $request , $plan)\n    {\n        $objUser = \\Auth::user();',
        new='    public function planTrial(Request $request , $plan)\n    {\n        $objUser = \\Auth::user();\n        $limit = $objUser->max_products; $objUser->stores()->delete();',
        test_file=CENSUS,
        filter='test_every_limit_reading_remover_is_declared',
    ),

    # ---- a declared remover that starts deleting something else -------------------------------
    # The declaration is prose; this proves the assertion behind it bites. Without it, declaring a
    # method would excuse whatever it deletes -- "an exemption so broad it excuses every case".
    Mutation(
        name='a-declared-remover-deletes-content-instead',
        path=PLAN_CONTROLLER,
        old="""                    if(!$request->has('modules')){
                        $user_ids = User::where('plan_id', $plan->id)->pluck('id')->toArray();
                        userActiveModule::whereIn('user_id', $user_ids)->delete();""",
        new="""                    if(!$request->has('modules')){
                        $user_ids = User::where('plan_id', $plan->id)->pluck('id')->toArray();
                        \\App\\Models\\Product::whereIn('created_by', $user_ids)->delete();""",
        test_file=CENSUS,
        filter='test_both_declared_removals_touch_only_the_entitlement_table',
    ),

    # ---- a consequence actor on the model assignPlan() writes ---------------------------------
    Mutation(
        name='something-starts-observing-the-user-model',
        path=PROVIDER,
        old='        Order::observe(OrderObserver::class);',
        new='        Order::observe(OrderObserver::class);\n        \\App\\Models\\User::observe(OrderObserver::class);',
        test_file=CENSUS,
        filter='test_nothing_observes_the_user_model',
    ),
    Mutation(
        name='the-user-model-gains-a-booted-hook',
        path='app/Models/User.php',
        old='    public function assignPlan($planID)',
        new='    protected static function booted(): void\n    {\n        static::updated(function ($user) { $user->stores()->delete(); });\n    }\n\n    public function assignPlan($planID)',
        test_file=CENSUS,
        filter='test_nothing_observes_the_user_model',
    ),

    # ---- an observer that removes rows --------------------------------------------------------
    Mutation(
        name='an-observer-starts-removing-rows',
        path=OBSERVER,
        old='class OrderObserver\n{',
        new='class OrderObserver\n{\n    public function pruneSomething($model): void { $model->children()->delete(); }\n',
        test_file=CENSUS,
        filter='test_no_observer_or_listener_removes_a_row',
    ),

    # ---- THE PAIR. The same mutation against both tests; see the module docblock. -------------
    Mutation(
        name='schedule-gains-an-undeclared-command',
        path=CONSOLE,
        old="Schedule::command('zid:process-events')->everyMinute()->withoutOverlapping();",
        new="Schedule::command('zid:process-events')->everyMinute()->withoutOverlapping();\nSchedule::command('subscription:tidy')->daily();",
        test_file=CENSUS,
        filter='test_every_scheduled_command_is_declared_and_removes_no_row',
    ),
    # SURVIVED when written, CAUGHT since the 2026-12-01 narrowing. See the module docblock: both
    # results are the point, and the first is why the second exists.
    Mutation(
        name='schedule-gains-an-undeclared-command-vs-the-word-list',
        path=CONSOLE,
        old="Schedule::command('zid:process-events')->everyMinute()->withoutOverlapping();",
        new="Schedule::command('zid:process-events')->everyMinute()->withoutOverlapping();\nSchedule::command('subscription:tidy')->daily();",
        test_file=GUARD,
        filter='test_the_schedule_runs_no_plan_limit_prune',
    ),

    # ---- the reflection links must FAIL CLOSED, not fail open --------------------------------
    # Both cross-file reads are by reflection on a private const. A renamed const would make a
    # `getConstant()` read return false and could leave the assertion comparing against nothing --
    # the census-finds-nothing-and-passes shape. Each read is guarded by an assertArrayHasKey, and
    # these two mutations are what prove those guards bite.
    Mutation(
        name='the-declared-command-map-is-renamed',
        path=CENSUS,
        old='    private const DECLARED_SCHEDULED_COMMANDS = [',
        new='    private const DECLARED_SCHEDULED_COMMANDS_RENAMED = [',
        test_file=GUARD,
        filter='test_the_schedule_runs_no_plan_limit_prune',
    ),
    Mutation(
        name='the-guards-removal-verb-const-is-renamed',
        path=GUARD,
        old='    private const REMOVAL_VERBS = [',
        new='    private const REMOVAL_VERBS_RENAMED = [',
        test_file=CENSUS,
        filter='test_the_removal_verb_list_has_not_drifted_from_the_existing_guard',
    ),

    # ---- the shared vocabulary cannot drift ---------------------------------------------------
    Mutation(
        name='the-removal-verb-lists-drift',
        path=CENSUS,
        old="        'delete', 'forceDelete', 'forceDeleteQuietly', 'deleteQuietly',\n        'truncate', 'destroy', 'detach', 'dissociate',",
        new="        'delete', 'forceDelete', 'forceDeleteQuietly', 'deleteQuietly',\n        'truncate', 'destroy', 'detach',",
        test_file=CENSUS,
        filter='test_the_removal_verb_list_has_not_drifted_from_the_existing_guard',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
