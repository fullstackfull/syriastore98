<?php

namespace Tests\Unit\Control;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\Unit\Saas\SubscriptionLifecycleDestroysNothingTest;

/**
 * `CTRL-004` — WHO ELSE COULD REMOVE A FEATURE'S DATA WHEN ITS AVAILABILITY STOPS?
 * =================================================================================================
 *
 * The recovered obligation, verbatim from `DECISION-ID-REGISTER.md` §06-H:
 *
 *   «عدم حذف بيانات ميزة بمجرد إيقاف إتاحتها.»
 *   *Do NOT delete a feature's data merely because its availability was disabled.*
 *
 * `DisablingAvailabilityNeverDeletesDataTest` drives the controller and asserts the rows survive.
 * **What nothing asserted is that the controller is the only actor.** `PHASE-06-OPS-CTRL-ROW-DRAFTS.md`
 * named that as the whole of what `CTRL-004` still owes: *"the existing test proves
 * `PlatformFeatureControlController::state` removes nothing, and nothing proves no OTHER actor
 * does."* This is that census, and it is the third of this shape — after
 * `DowngradeActorCensusTest` (`SAAS-006`) and the schedule declaration read by reflection.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ANSWER: TWO REMOVERS, BOTH IN ONE FILE, AND BOTH REMOVE AVAILABILITY RATHER THAN DATA
 * -------------------------------------------------------------------------------------------------
 *
 * Measured over **5,400-plus methods** in `app/`: exactly two methods are aware of the disable path
 * and remove a row, and both are in `App\Support\Control\FeatureControl` —
 *
 *   `withdraw()`              removes a `platform_feature_flag_targets` row: an allow/deny rule.
 *   `removeFromPilotGroup()`  removes a `platform_pilot_group_members` row: one store's membership.
 *
 * **Both are availability, not data, and that distinction is the requirement.** A targeting rule IS
 * the statement of who may use a feature; withdrawing it is *stopping availability*, which is the
 * thing `CTRL-004` permits — what it forbids is deleting the feature's own record or anything a
 * merchant created *because* availability stopped. The same reading `SAAS-003`/`SAAS-006` apply to
 * `user_active_modules`: module entitlement IS the plan, so recomputing it on a plan change is the
 * plan change.
 *
 * So `test_the_declared_removals_touch_only_the_availability_tables` is not a formality: without it,
 * declaring a method would excuse whatever it deletes, which is CLAUDE.md's *"an exemption so broad
 * it excuses every case"*.
 *
 * AND `disable()` ITSELF REMOVES NOTHING, asserted directly. That is `CTRL-004` at its narrowest:
 * the method whose entire job is to stop a feature's availability must not delete a row.
 *
 * -------------------------------------------------------------------------------------------------
 *  MY FIRST SIGNAL SET WAS SHORT BY ONE, AND THE ONE IT MISSED WAS A REAL REMOVER
 * -------------------------------------------------------------------------------------------------
 *
 * Recorded because it is the same failure this whole family of censuses exists to prevent, and
 * because measuring BEFORE asserting is the only reason it was caught rather than shipped.
 *
 * The first `DISABLE_SIGNALS` carried the three TABLE names (`platform_feature_flags`,
 * `platform_feature_flag_targets`, `platform_pilot_group_members`) and the `PlatformFeatureFlag`
 * class. It found **one** remover. `removeFromPilotGroup()` names the **class**
 * `PlatformPilotGroupMember` and the **column** `pilot_group`, and never the table — so the method
 * whose name is literally "remove from pilot group" was invisible to a census hunting for removers
 * on the disable path. `PlatformFeatureFlag` happened to cover `PlatformFeatureFlagTarget` only
 * because one is a substring of the other, which is luck and not design.
 *
 * The signal set therefore names **both the class and the table for all three**, and
 * `test_premise_the_signals_reach_every_control_model` asserts each of the three models is reached
 * **by a signal naming it**, so a model added to this mechanism without a signal reddens the premise
 * rather than silently halving the census.
 *
 * -------------------------------------------------------------------------------------------------
 *  MECHANICS
 * -------------------------------------------------------------------------------------------------
 *
 * The scanner is `Tests\Support\ScansPhpMethods` — PHP's own tokeniser, brace matching, comments
 * dropped **by token type**. It is a trait and not a copy for the reason this file applies to the
 * verb list: two copies of a scanner that must agree drift silently, and whichever is subtly wrong
 * keeps passing. Its docblock records the regex version of it reporting four sites where there were
 * two.
 *
 * THE COMMENT-STRIPPING IS PROVED IN BOTH DIRECTIONS BY A MUTANT PAIR, which is worth knowing
 * because the stripping is the thing most likely to be "simplified" away later. In
 * `mutate-disable-path-actor-census.py`: adding `// touches PlatformFeatureFlag` to a scheduled
 * command's source **SURVIVES** -- prose about a flag is not awareness of one -- while adding a
 * line of real code that queries the model **is CAUGHT**. The pair was written as the comment form
 * alone first and reported SURVIVED, which is how it became a pair rather than a passing claim.
 *
 * The removal vocabulary is read by reflection from `SubscriptionLifecycleDestroysNothingTest`,
 * which is where it originates — **not** from `DowngradeActorCensusTest`, which reads the same
 * origin. Three files, one declaration, no chain: a chain would let the middle link drift and the
 * ends still agree with it.
 *
 * A plain `TestCase`: this reads source and boots nothing.
 */
final class DisablePathActorCensusTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    /**
     * Every way SQL deletion is reachable from Eloquent and the query builder.
     *
     * Asserted identical to `SubscriptionLifecycleDestroysNothingTest::REMOVAL_VERBS` by
     * `test_the_removal_verb_list_has_not_drifted_from_the_existing_guard`.
     *
     * @var list<string>
     */
    private const REMOVAL_VERBS = [
        'delete', 'forceDelete', 'forceDeleteQuietly', 'deleteQuietly',
        'truncate', 'destroy', 'detach', 'dissociate',
    ];

    /**
     * What makes a method AWARE of a feature's availability.
     *
     * BOTH THE CLASS AND THE TABLE FOR ALL THREE MODELS, plus the state constants and the rollout
     * column. See the class docblock: a table-only set missed `removeFromPilotGroup()`, which is a
     * real remover.
     *
     * @var list<string>
     */
    private const DISABLE_SIGNALS = [
        'PlatformFeatureFlag',
        'platform_feature_flags',
        'PlatformFeatureFlagTarget',
        'platform_feature_flag_targets',
        'PlatformPilotGroupMember',
        'platform_pilot_group_members',
        'pilot_group',
        'STATE_OFF',
        'STATE_LIMITED',
        'rollout_percentage',
    ];

    /** The three models the control mechanism is made of. @var list<string> */
    private const CONTROL_MODELS = [
        'PlatformFeatureFlag',
        'PlatformFeatureFlagTarget',
        'PlatformPilotGroupMember',
    ];

    /**
     * The only methods in `app/` that are aware of the disable path AND remove a row.
     *
     * Asserted in both directions: a new one reddens this file until somebody says what it removes
     * and why that is availability rather than data, and a declared one that stops removing reddens
     * it too, because the declaration would then describe code that no longer exists.
     *
     * @var array<string, string>
     */
    private const DECLARED_REMOVERS = [
        'FeatureControl::withdraw' =>
            'removes one platform_feature_flag_targets row -- an allow/deny rule for a plan, store '
            . 'or pilot group. A targeting rule IS the statement of who may use the feature, so '
            . 'withdrawing it is STOPPING AVAILABILITY, which CTRL-004 permits. It deletes no '
            . "feature record and nothing a merchant created.",
        'FeatureControl::removeFromPilotGroup' =>
            'removes one platform_pilot_group_members row -- a single store\'s membership of one '
            . 'pilot group. Same reading: membership is availability. A pilot group IS its '
            . 'membership (there is no parent table), so this is how a group shrinks, not how data '
            . 'is destroyed.',
    ];

    /**
     * The only two models either declared remover may delete from.
     *
     * `PlatformFeatureFlag` is deliberately NOT here: deleting the flag would delete the feature's
     * own record, which is the thing CTRL-004 forbids most directly.
     *
     * @var list<string>
     */
    private const AVAILABILITY_MODELS = [
        'PlatformFeatureFlagTarget',
        'PlatformPilotGroupMember',
    ];

    /** @return array<string, string> `Class::method => body` for every disable-aware method */
    private function disableAwareMethods(): array
    {
        return $this->methodsNaming(self::DISABLE_SIGNALS);
    }

    /** @return list<string> the removal verbs present in a body */
    private function removalsIn(string $body): array
    {
        $verbs = [];

        foreach (self::REMOVAL_VERBS as $verb) {
            if (str_contains($body, '->' . $verb . '(')) {
                $verbs[] = $verb;
            }
        }

        return $verbs;
    }

    /**
     * PREMISE: the scan really read the application and really found the disable path.
     *
     * Without this every assertion below is vacuously green on an empty set — the failure mode
     * CLAUDE.md names first, and the one a census is most prone to.
     */
    #[Test]
    public function test_premise_the_scan_reads_the_application_and_finds_the_disable_path(): void
    {
        $files = $this->applicationFiles();

        $this->assertGreaterThan(300, count($files),
            'the census found almost no application files, so every assertion here is vacuous. '
            . 'Found ' . count($files) . '.');

        $aware = $this->disableAwareMethods();

        $this->assertGreaterThan(10, count($aware),
            'almost nothing in app/ is aware of a feature flag, which cannot be true: the control '
            . 'mechanism, its controller and its overview all read one. Found ' . count($aware) . '.');

        /* The method the whole requirement turns on must be in the set BY NAME, so a rename cannot
           make this file pass vacuously. */
        foreach (['FeatureControl::disable', 'FeatureControl::withdraw'] as $expected) {
            $this->assertArrayHasKey($expected, $aware,
                $expected . ' is no longer a disable-aware method. If it moved or was renamed, this '
                . 'census needs re-deriving before it means anything.');
        }
    }

    /**
     * PREMISE: EVERY CONTROL MODEL IS REACHED BY A SIGNAL NAMING IT.
     *
     * This exists because the first signal set did not, and the method it missed was a real remover
     * (see the class docblock). A model added to this mechanism without a signal would halve the
     * census silently; this makes it redden instead.
     */
    #[Test]
    public function test_premise_the_signals_reach_every_control_model(): void
    {
        foreach (self::CONTROL_MODELS as $model) {
            $this->assertFileExists(
                $this->repositoryRoot() . '/app/Models/' . $model . '.php',
                $model . ' is declared as a control model and the file is not there.'
            );

            $this->assertContains($model, self::DISABLE_SIGNALS,
                $model . ' is a control model and no signal names it, so a remover that reaches it '
                . 'through the CLASS rather than the table would be invisible to this census. That '
                . 'is exactly how the first version of this file missed '
                . 'FeatureControl::removeFromPilotGroup().');
        }
    }

    /**
     * THE CENSUS: every disable-aware remover is one of the declared two.
     *
     * Both directions.
     */
    #[Test]
    public function test_every_disable_aware_remover_is_declared(): void
    {
        $measured = [];

        foreach ($this->disableAwareMethods() as $identity => $body) {
            if ($this->removalsIn($body) !== []) {
                $measured[] = $identity;
            }
        }

        sort($measured);
        $declared = array_keys(self::DECLARED_REMOVERS);
        sort($declared);

        $this->assertSame($declared, $measured,
            "A method that is aware of a feature's availability and removes a row is the exact\n"
            . "shape CTRL-004 forbids: a feature's data deleted because its availability stopped.\n\n"
            . 'Declared: ' . implode(', ', $declared) . "\n"
            . 'Measured: ' . implode(', ', $measured) . "\n\n"
            . "If a new one appeared, READ IT before classifying it. If it removes only a targeting\n"
            . "rule or a pilot-group membership it is an AVAILABILITY change and belongs in\n"
            . "DECLARED_REMOVERS with that stated. If it removes a feature record, or anything a\n"
            . 'merchant created, it is a defect and not a declaration.');
    }

    /**
     * AND THE DECLARED REMOVALS TOUCH ONLY THE AVAILABILITY MODELS.
     *
     * The declaration above is prose; this is the assertion behind it. Without it, declaring a
     * method would be enough to excuse whatever it deletes.
     */
    #[Test]
    public function test_the_declared_removals_touch_only_the_availability_models(): void
    {
        $aware = $this->disableAwareMethods();

        foreach (array_keys(self::DECLARED_REMOVERS) as $identity) {
            $this->assertArrayHasKey($identity, $aware,
                $identity . ' is declared as a disable-aware remover and is not one any more.');

            $lines = preg_split('/\R/', $aware[$identity]) ?: [];
            $removalLines = [];

            foreach ($lines as $line) {
                if ($this->removalsIn($line) !== []) {
                    $removalLines[] = trim($line);
                }
            }

            $this->assertNotEmpty($removalLines,
                $identity . ' is declared as removing something and no removal line was found, so '
                . 'this assertion is vacuous for it.');

            /*
             * THE SUBJECT IS RESOLVED FROM THE WHOLE METHOD BODY, NOT FROM THE REMOVAL LINE.
             * Both removers read the row into a variable first (`$existing->delete()`,
             * `$member->delete()`), so the line itself names no model and a line-scoped assertion
             * would be vacuous — it would pass for a removal of anything at all. The body must name
             * an availability model and must NOT name the flag model as a deletion subject.
             */
            $namesAnAvailabilityModel = false;

            foreach (self::AVAILABILITY_MODELS as $model) {
                if (str_contains($aware[$identity], $model . '::')) {
                    $namesAnAvailabilityModel = true;
                }
            }

            $this->assertTrue($namesAnAvailabilityModel,
                $identity . " removes a row and its body queries none of the availability models (\n  "
                . implode(', ', self::AVAILABILITY_MODELS) . "\n), so what it deletes is not "
                . "established. CTRL-004 permits removing a targeting rule or a pilot-group\n"
                . 'membership, because those ARE availability. It forbids removing the feature '
                . 'record or anything a merchant created.');

            $this->assertStringNotContainsString('PlatformFeatureFlag::query()->' , $aware[$identity],
                $identity . ' queries the feature flag model itself in a method that removes a row. '
                . "Deleting a feature's own record because its availability stopped is the thing\n"
                . 'CTRL-004 forbids most directly.');
        }
    }

    /**
     * DISABLING A FEATURE REMOVES NOTHING. `CTRL-004` at its narrowest.
     *
     * `disable()` and the `transition()` every state change funnels through are read directly: the
     * methods whose entire job is to stop a feature's availability must not delete a row. This is
     * separate from the census above on purpose — the census would pass if `disable()` were
     * *declared*, and declaring it is exactly what must never happen.
     */
    #[Test]
    public function test_disabling_a_feature_removes_nothing(): void
    {
        $methods = [];

        foreach ($this->methodsIn('app/Support/Control/FeatureControl.php') as $method) {
            $methods[$method['name']] = $method['body'];
        }

        foreach (['disable', 'transition', 'release', 'releaseFully', 'define'] as $name) {
            $this->assertArrayHasKey($name, $methods,
                'FeatureControl::' . $name . '() is gone or renamed. It is one of the state-writing '
                . 'methods this case exists to hold; re-point it rather than dropping it.');

            $verbs = $this->removalsIn($methods[$name]);

            $this->assertSame([], $verbs,
                'FeatureControl::' . $name . '() removes rows (' . implode(', ', $verbs) . ").\n\n"
                . "CTRL-004: «عدم حذف بيانات ميزة بمجرد إيقاف إتاحتها» -- do NOT delete a feature's\n"
                . "data merely because its availability was disabled. These are the methods that\n"
                . 'change a feature\'s availability, and none of them may delete anything. Declaring '
                . 'one in DECLARED_REMOVERS is not an option here.');
        }
    }

    /**
     * NOTHING RUNS AS A CONSEQUENCE OF A FEATURE-STATE WRITE.
     *
     * The same question `DowngradeActorCensusTest` asks of `User`: an observer or model-event hook
     * on a control model would run on every state change, and a census that reads only the writing
     * methods could never see it prune anything.
     */
    #[Test]
    public function test_nothing_observes_the_feature_control_models(): void
    {
        $provider = $this->sourceWithoutComments('app/Providers/AppServiceProvider.php');

        foreach (self::CONTROL_MODELS as $model) {
            $this->assertStringNotContainsString($model . '::observe(', $provider,
                $model . ' is now observed. Read the observer: it runs on every feature-state '
                . 'write, and the census above reads only the writing methods, so it cannot see an '
                . 'observer remove a row.');

            $source = $this->sourceWithoutComments('app/Models/' . $model . '.php');

            foreach ([
                'protected static function booted',
                'static::updated(',
                'static::saved(',
                'static::saving(',
                'static::updating(',
                'static::deleting(',
                'static::deleted(',
                'static::creating(',
            ] as $hook) {
                $this->assertStringNotContainsString($hook, $source,
                    'app/Models/' . $model . '.php now registers a model-event hook (' . $hook
                    . '). It will run on every feature-state write. Read it against CTRL-004 '
                    . 'before removing this assertion.');
            }
        }
    }

    /**
     * NO SCHEDULED COMMAND IS AWARE OF THE DISABLE PATH.
     *
     * A scheduled remover runs with nobody watching, which is why `EX-011` and `SAAS-006` are read
     * against the schedule at all. Here the question is narrower and so is the answer: if no
     * scheduled command's class names a control signal, none of them can act on a feature's
     * availability, whatever it removes.
     *
     * THE COMMAND SET IS READ BY REFLECTION from `DowngradeActorCensusTest`, which is where it is
     * declared, so a new scheduled command reddens that file's census AND reaches this one without
     * a second list to maintain.
     */
    #[Test]
    public function test_no_scheduled_command_is_aware_of_the_disable_path(): void
    {
        $constants = (new \ReflectionClass(\Tests\Unit\Saas\DowngradeActorCensusTest::class))
            ->getConstants();

        $this->assertArrayHasKey('SCHEDULED_COMMAND_FILES', $constants,
            'DowngradeActorCensusTest::SCHEDULED_COMMAND_FILES is gone or renamed. It is the one '
            . 'declaration of the scheduled command classes; re-point this rather than keeping a '
            . 'second copy.');

        $files = $constants['SCHEDULED_COMMAND_FILES'];

        $this->assertNotEmpty($files,
            'the scheduled command map is empty, which makes this case vacuous.');

        foreach ($files as $command => $relative) {
            $source = $this->sourceWithoutComments($relative);
            $signals = [];

            foreach (self::DISABLE_SIGNALS as $signal) {
                if (str_contains($source, $signal)) {
                    $signals[] = $signal;
                }
            }

            $this->assertSame([], $signals,
                $command . ' (' . $relative . ') is aware of a feature flag ('
                . implode(', ', $signals) . "). A scheduled command runs with nobody watching, so\n"
                . "read it against CTRL-004: it must not remove a feature's data when its\n"
                . 'availability stops. If it only READS a flag, say so here with its evidence.');
        }
    }

    /**
     * THE REMOVAL VOCABULARY HAS NOT DRIFTED FROM ITS ORIGIN.
     *
     * Read from `SubscriptionLifecycleDestroysNothingTest`, where the list originates, and not from
     * `DowngradeActorCensusTest`, which reads the same origin. Three files, one declaration, no
     * chain — a chain would let the middle link drift while both ends still agreed with it.
     */
    #[Test]
    public function test_the_removal_verb_list_has_not_drifted_from_the_existing_guard(): void
    {
        $constants = (new \ReflectionClass(SubscriptionLifecycleDestroysNothingTest::class))
            ->getConstants();

        $this->assertArrayHasKey('REMOVAL_VERBS', $constants,
            'SubscriptionLifecycleDestroysNothingTest::REMOVAL_VERBS is gone or renamed. It is the '
            . 'origin of this vocabulary for three files; re-point this assertion rather than '
            . 'deleting it.');

        $this->assertSame($constants['REMOVAL_VERBS'], self::REMOVAL_VERBS,
            "The removal-verb lists have drifted.\n\n"
            . 'Origin: ' . implode(', ', $constants['REMOVAL_VERBS']) . "\n"
            . 'Ours:   ' . implode(', ', self::REMOVAL_VERBS) . "\n\n"
            . 'Whichever is shorter is now letting a removal verb through unexamined.');
    }
}
