<?php

namespace Tests\Feature\Control;

use App\Models\PlatformFeatureFlag;
use App\Models\PlatformFeatureFlagTarget;
use App\Models\Plan;
use App\Support\Control\FeatureControl;
use App\Support\Control\FeatureDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-371` / `CTRL-002` — AN OPERATOR'S EXPLICIT `deny` MUST SURVIVE A FAILED READ.
 * =================================================================================================
 *
 * «إطلاق تدريجي وإيقاف آمن» — *gradual rollout and **safe disable***.
 * `docs/development/master-plan/DECISION-ID-REGISTER.md` §06-H, `CTRL-002`.
 *
 * THE DEFECT, QUOTED FROM THE ROW THAT RAISED IT. `GAP-371`, found by the independent
 * `tenant-authz-reviewer` pass the CTRL workstream asked for and could not run itself:
 *
 *   > *"`targets()` catches `\Throwable` and returns `[]`; `decide()` then looks for a `deny`
 *   > target in an empty array, finds none, and for `state === 'on'` answers `Allowed`. So a read
 *   > failure on `platform_feature_flag_targets` AFTER the flag row read succeeded — a lock-wait
 *   > timeout, a dropped connection between two statements, a revoked `SELECT` on that one table,
 *   > the table dropped after `tablesExist()` memoised true — turns a store the operator explicitly
 *   > DENIED into an allowed one."*
 *
 * `FeatureControl`'s own class docblock states the rule the catch did not keep: *"Fail closed
 * INSIDE a declared flag; fail NotControlled when no flag is declared. Those are different failures
 * and they get different answers on purpose."* And it states step 3 as *"a matching `deny` target →
 * `Denied`, **even when the state is `on`**"*. `flag()`'s fail-open to `NotControlled` is correct
 * and argued in its own comment; `targets()` inherited the posture without the argument, and its
 * comment discusses only the log wording — so the direction was **unexamined rather than decided**.
 *
 * THE SAME SHAPE, SMALLER, IN `subject()`: its catch leaves `plan = null, groups = []`, so a plan-
 * or pilot-axis **deny** also stops applying. That method's docblock claims *"narrowing the subject
 * is the only direction that changes nothing the operator did not ask for"*, which is true for
 * `allow` and **false for `deny`** — the sentence and the behaviour are both corrected, and
 * {@see test_a_subject_that_cannot_be_read_still_allows_where_no_deny_rides_on_it} is the half that
 * keeps the corrected sentence honest rather than replacing one over-claim with another.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THE FAILURE IS PRODUCED, AND WHY IT IS THE REAL MECHANISM RATHER THAN A MOCK.
 *
 * `targets()` has no `tablesExist()` guard of its own — it queries straight — and `tablesExist()`
 * is memoised in the container for the unit of work. So warming that memo and then dropping the one
 * table reproduces the row's fourth case exactly: *"the table dropped after `tablesExist()` memoised
 * true"*. The flag row still reads, the subject still resolves, and only the targets read throws.
 * Nothing is mocked and no seam is added for the test, which matters because the thing under test is
 * a `catch` block and a mocked query would prove only that the mock was wired.
 *
 * `FeatureControl::pilotGroupMembers()` is what warms the memo: it calls `tablesExist()` and
 * touches none of the flag, subject or target memo slots, so the rest of the decision is still cold
 * when the table goes.
 *
 * WHY `decide()` HAVING NO PRODUCTION CALLER IS THE ARGUMENT FOR FIXING IT NOW, not against. The
 * row says so in terms: *"That is also why it must be fixed now rather than later: the moment a flag
 * gates a money path, this is that path's failure mode."* A fail-open corrected while nothing
 * depends on it costs nothing; corrected afterwards it is a behaviour change on a live surface.
 */
final class FeatureControlFailsClosedInsideAFlagTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const FEATURE = 'premium-insights';

    protected function setUp(): void
    {
        parent::setUp();

        FeatureControl::forget();

        /* The resolver walks `stores.created_by` → `users.plan_id`, and with the two id sequences
           aligned a lookup keyed on the wrong one gives the right answer by accident —
           `FeatureControlResolutionTest` lost a mutation to exactly that. */
        $this->makePlatformAdmin();
        $this->makeMerchant();
        $this->makeMerchant();
    }

    // ---------------------------------------------------------------------------------------------
    // fixtures
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function storeOnPlan(?Plan $plan = null): array
    {
        $merchant = $this->makeMerchant();

        if ($plan instanceof Plan) {
            $merchant->plan_id = $plan->id;
            $merchant->save();
        }

        $store = $this->makeStore($merchant);

        $this->assertSame(
            $merchant->id,
            (int) DB::table('stores')->where('id', $store->id)->value('created_by'),
            'PREMISE: the fixture store is not owned by the fixture merchant, so the plan axis '
            . 'cannot resolve and every plan assertion here would be vacuous.'
        );

        $this->assertNotSame($merchant->id, $store->id,
            'PREMISE: the store id equals its owner\'s user id, so a lookup keyed on the wrong one '
            . 'cannot be told from the right one.');

        return [$merchant, $store];
    }

    private function plan(string $name): Plan
    {
        return Plan::create([
            'name' => $name,
            'price' => 5,
            'duration' => 'Month',
            'max_stores' => 5,
            'max_products' => 100,
            'max_users' => 5,
            'modules' => 'Marketing',
            'themes' => 'stylique',
            'storage_limit' => '1024',
        ]);
    }

    /**
     * Warm `tablesExist()`'s memo, then make the named table unreadable.
     *
     * A RENAME AND NOT A DROP, AND THE DIFFERENCE COST A WRONG READING BEFORE IT WAS FOUND.
     *
     * `Schema::drop('users')` on SQLite with `PRAGMA foreign_keys` on performs the implicit
     * row-removal that foreign keys are resolved against, so every `ON DELETE SET NULL` pointing at
     * it fires: measured, `stores.created_by` came back **NULL** afterwards. `subject()` then never
     * reached the `users` read at all — `$ownerId === null` skips it — so nothing threw, `resolved`
     * stayed true, and the case failed against a CORRECT fix while appearing to measure a
     * fail-open. The instrument had changed the fixture out from under the thing it was measuring.
     *
     * `Schema::rename()` makes the same read throw `no such table` and touches no other row, which
     * is what the row's fourth case describes: *"the table dropped after `tablesExist()` memoised
     * true"*. The memo is warmed through `pilotGroupMembers()`, which calls `tablesExist()` and
     * touches none of the flag, subject or target memo slots — so the rest of the decision is still
     * cold when the table goes.
     */
    private function breakTheReadOf(string $table): void
    {
        FeatureControl::forget();

        $this->assertSame([], FeatureControl::pilotGroupMembers('nobody-is-in-this-group'),
            'PREMISE: warming the schema memo returned members for a group that does not exist.');

        Schema::rename($table, $table . '_unreachable');

        $this->assertFalse(Schema::hasTable($table),
            "PREMISE: `{$table}` is still readable, so no read below can fail.");

        /* THE READ MUST REALLY THROW. Without this the whole file can pass or fail for the wrong
           reason, which is exactly what the drop did: a table that is merely absent is not the
           same as a query that raises, and `subject()` has branches that never reach the query. */
        try {
            DB::table($table)->count();
            $this->fail("PREMISE: reading `{$table}` did not throw, so no catch block is exercised.");
        } catch (\Illuminate\Database\QueryException) {
            // as intended
        }
    }

    // ---------------------------------------------------------------------------------------------
    // THE DEFECT — a deny that stops applying because a read failed
    // ---------------------------------------------------------------------------------------------

    /**
     * THE OPERATOR SAID "EVERYONE EXCEPT THIS STORE". THE STORE GOT THE FEATURE.
     */
    #[Test]
    public function test_a_store_deny_holds_when_the_target_table_cannot_be_read(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::deny(self::FEATURE, PlatformFeatureFlagTarget::TYPE_STORE, $store->id);

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'PREMISE: the deny does not even hold on a readable database, so the case below is not '
            . 'measuring the catch block.');

        $this->breakTheReadOf('platform_feature_flag_targets');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'A failed read of `platform_feature_flag_targets` turned a store the operator '
            . 'explicitly DENIED into an allowed one. `FeatureControl`\'s own docblock states the '
            . 'rule this breaks: "Fail closed INSIDE a declared flag; fail NotControlled when no '
            . 'flag is declared." The flag IS declared here, so the answer must be Denied.');
    }

    /**
     * AND THE BOOLEAN FORM MUST NOT HAND THE FAILURE BACK TO THE CALLER'S DEFAULT.
     *
     * `enabled()` answers the caller's `$default` for `NotControlled` only. A caller that passes
     * `true` — a feature switched on for everyone except a named store — would otherwise get `true`
     * for the denied store, which is the defect wearing the convenience wrapper. This is the form a
     * real gate will use, so it needs its own case.
     */
    #[Test]
    public function test_the_boolean_form_does_not_fall_back_to_the_callers_default(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::deny(self::FEATURE, PlatformFeatureFlagTarget::TYPE_STORE, $store->id);

        $this->breakTheReadOf('platform_feature_flag_targets');

        $this->assertFalse(FeatureControl::enabled(self::FEATURE, $store->id, true),
            'A caller whose default is `true` was told the feature is on for a store the operator '
            . 'denied, because a declared flag answered NotControlled on a failed read.');
    }

    /**
     * THE PLAN AXIS, THROUGH THE OTHER CATCH. `subject()` resolves the plan through
     * `stores.created_by` → `users.plan_id`; a failed read there leaves `plan = null`, and a
     * plan-targeted deny then matches nothing.
     */
    #[Test]
    public function test_a_plan_deny_holds_when_the_subject_cannot_be_read(): void
    {
        $plan = $this->plan('Growth');
        [, $store] = $this->storeOnPlan($plan);

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::deny(self::FEATURE, PlatformFeatureFlagTarget::TYPE_PLAN, (string) $plan->id);

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'PREMISE: the plan deny does not hold on a readable database.');

        /* `users` is where the plan comes from. Dropping it makes `subject()`'s try block throw
           after the owner id has been read, which is the partial failure the catch was written
           for — and the one its docblock describes as changing nothing. */
        $this->breakTheReadOf('users');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'A failed subject read made a PLAN-targeted deny stop applying, so every store on a '
            . 'plan the operator excluded was admitted. `subject()`\'s docblock claimed "narrowing '
            . 'the subject is the only direction that changes nothing the operator did not ask '
            . 'for" — true for `allow`, false for `deny`.');
    }

    /** The pilot axis, same catch, through the pilot-membership read. */
    #[Test]
    public function test_a_pilot_group_deny_holds_when_the_membership_cannot_be_read(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::addToPilotGroup('quarantined', $store->id);
        FeatureControl::deny(self::FEATURE, PlatformFeatureFlagTarget::TYPE_PILOT_GROUP, 'quarantined');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'PREMISE: the pilot deny does not hold on a readable database.');

        $this->breakTheReadOf('platform_pilot_group_members');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'A failed pilot-membership read made a PILOT-targeted deny stop applying, so a store '
            . 'the operator had quarantined was admitted.');
    }

    // ---------------------------------------------------------------------------------------------
    // THE CONTROLS — a guard that refuses everybody is indistinguishable from one that works
    // ---------------------------------------------------------------------------------------------

    /**
     * AN UNDECLARED KEY STILL ANSWERS `NotControlled` ON A BROKEN DATABASE, which is `flag()`'s
     * fail-open and is CORRECT. It is the half of this class's rule that must NOT change: a guard
     * that cannot reach its own flag must not refuse a whole surface, and every caller's own
     * default has to keep applying.
     */
    #[Test]
    public function test_an_undeclared_key_is_still_not_controlled_on_a_broken_database(): void
    {
        [, $store] = $this->storeOnPlan();

        $this->breakTheReadOf('platform_feature_flag_targets');

        $this->assertSame(
            FeatureDecision::NotControlled,
            FeatureControl::decide('nothing-declares-this', $store->id),
            'A key with no flag row answered something other than NotControlled on a database '
            . 'whose control plane cannot be read. That is the fail-open `flag()` argues for and '
            . 'it must survive this change — otherwise adopting the plane one surface at a time '
            . 'stops being safe.'
        );

        $this->assertTrue(FeatureControl::enabled('nothing-declares-this', $store->id, true),
            'and a caller whose default is `true` for an ungoverned key no longer gets it');
    }

    /** A declared flag with no deny target at all is still Allowed when the reads succeed. */
    #[Test]
    public function test_a_flag_with_no_deny_target_is_still_allowed(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);

        $this->assertSame(FeatureDecision::Allowed, FeatureControl::decide(self::FEATURE, $store->id),
            'the fix refuses a store the operator never denied, which would make "safe disable" '
            . 'mean "disabled"');
    }

    /** Step 2 is untouched: `off` is still Denied before any target is read. */
    #[Test]
    public function test_the_kill_switch_still_answers_denied(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::disable(self::FEATURE);

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id));

        $this->breakTheReadOf('platform_feature_flag_targets');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id),
            'step 2 must answer before any target is read, so a broken target table cannot change '
            . 'what the kill switch does');
    }

    /**
     * THE SENTENCE THE `subject()` CORRECTION HAS TO KEEP TRUE.
     *
     * Its docblock's claim is right wherever no `deny` rides on the plan or pilot axis: narrowing
     * the subject then really does change nothing the operator did not ask for, and a feature the
     * operator switched on for everybody must NOT go dark because a plan lookup failed. Without
     * this case the fix could be "deny on any subject failure", which trades a fail-open for a
     * platform-wide fail-closed and would read as success on every case above.
     */
    #[Test]
    public function test_a_subject_that_cannot_be_read_still_allows_where_no_deny_rides_on_it(): void
    {
        $plan = $this->plan('Growth');
        [, $store] = $this->storeOnPlan($plan);

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        /* An ALLOW on the plan axis, and no deny anywhere. */
        FeatureControl::allow(self::FEATURE, PlatformFeatureFlagTarget::TYPE_PLAN, (string) $plan->id);

        $this->breakTheReadOf('users');

        $this->assertSame(FeatureDecision::Allowed, FeatureControl::decide(self::FEATURE, $store->id),
            'a failed plan lookup switched off a feature the operator had released to everybody. '
            . 'The fix must fail closed only where a deny could have been hidden, not on every '
            . 'subject failure — otherwise one unreadable table takes every controlled feature '
            . 'down, which is the outcome `subject()`\'s catch was written to avoid.');
    }

    /**
     * AND A STORE-AXIS DENY IS UNAFFECTED BY A SUBJECT FAILURE, because the store id is the
     * argument rather than something read: `subject()` returns it without a query. So a subject
     * failure must not be treated as "the store axis is unknown" either.
     */
    #[Test]
    public function test_a_store_deny_still_holds_through_a_subject_failure(): void
    {
        [, $store] = $this->storeOnPlan();

        FeatureControl::define(self::FEATURE, 'Premium insights');
        FeatureControl::releaseFully(self::FEATURE);
        FeatureControl::deny(self::FEATURE, PlatformFeatureFlagTarget::TYPE_STORE, $store->id);

        $this->breakTheReadOf('users');

        $this->assertSame(FeatureDecision::Denied, FeatureControl::decide(self::FEATURE, $store->id));
    }

    /**
     * THE CLASS'S OWN STATED GUARANTEE, READ FROM THE SOURCE.
     *
     * `GAP-371`'s finding was that the code contradicted a sentence in its own docblock. A fix that
     * changed the behaviour and left the sentence — or changed the sentence and left the behaviour —
     * would reproduce the finding in the other direction, which is how this repository's stale
     * figures happen. So the claim is asserted to still be made.
     */
    #[Test]
    public function test_the_class_still_states_the_rule_this_file_enforces(): void
    {
        $source = (string) file_get_contents(base_path('app/Support/Control/FeatureControl.php'));

        $this->assertStringContainsString(
            'Fail closed INSIDE a declared flag; fail NotControlled when no flag is declared.',
            $source,
            'The class no longer states the rule these cases enforce. If the rule changed, these '
            . 'cases are wrong and must be rewritten deliberately rather than deleted.'
        );

        $this->assertStringNotContainsString(
            'Narrowing the subject is the only direction',
            $source,
            '`subject()` still claims that narrowing the subject "is the only direction that '
            . 'changes nothing the operator did not ask for". `GAP-371` refuted that for `deny`, '
            . 'and the behaviour is now different — so the sentence is a false claim about the '
            . 'method directly beneath it.'
        );
    }
}
