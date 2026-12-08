<?php

namespace Tests\Unit\Saas;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `EX-011` / SAAS-003 / SAAS-006 — THE STANDING GUARD, NOT THE CURRENT STATE.
 * ===========================================================================
 *
 * `SubscriptionDataPreservationTest` drives the lifecycle transitions and asserts the rows survive.
 * That catches a deletion on the paths it drives. THIS catches one on a path nobody has written
 * yet — a `plans:enforce-limits` command, a "tidy up after cancellation" job — by refusing a
 * destructive statement inside the funnel every transition already goes through.
 *
 * `User::assignPlan()` IS THAT FUNNEL, measured: every expiry, upgrade, downgrade, trial start,
 * refund and reactivation path in this codebase reaches it. `Auth\AuthenticatedSessionController`,
 * `Auth\RegisteredUserController` (x2), `Http\Middleware\SetLocate`, `PlanController::refund`,
 * `PlanController::planTrial`, `StoreController::activePlan`, `PlanRequestController::acceptRequest`,
 * `BankTransferController::orderapprove`, `Services\Payments\Reconciliation\PlanPurchaseSettlement`
 * and every gateway callback call it. So a guard on this one method covers them all.
 *
 * THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE. CLAUDE.md records a census keyed on dangerous
 * spellings reporting ONE dynamic raw-SQL site where there were FIFTEEN, because the list was short
 * by the spellings nobody thought of — and that happened after a live cross-tenant injection had
 * already been found among them. So this does not hunt for `->delete()`, `forceDelete`, `truncate`
 * and friends: it takes EVERY statement in `assignPlan()` that could destroy a row and requires it
 * to be one of the two the method is allowed to make. An unthought-of spelling is caught by
 * default, because the allowed list names its TARGET rather than its verb.
 *
 * COMMENTS ARE STRIPPED, for the reason that has bitten this repository eight times: the docblocks
 * inside `assignPlan()` discuss the `userActiveModule` delete at length, and this file's own prose
 * above names every verb it refuses.
 */
final class SubscriptionLifecycleDestroysNothingTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Statements `assignPlan()` is allowed to make that remove rows, each quoted exactly.
     *
     * ONE ENTRY, AND IT IS AN ENTITLEMENT ROW RATHER THAN CONTENT. `user_active_modules` records
     * which addon modules a subscriber may use; recomputing it on a plan change is the plan change.
     * No row a merchant created — a store, a product, an order, a customer, a ticket, a staff
     * account — may be removed by any of them, which is `EX-011` and SAAS-006 verbatim.
     *
     * @var list<string>
     */
    private const PERMITTED_REMOVALS = [
        "userActiveModule::where('user_id', \$this->id)->where('module', \$moduleName)->delete()",
    ];

    /**
     * Every PHP token sequence that can remove rows. Not a list of "dangerous things" — a list of
     * the ways SQL deletion is reachable from Eloquent and the query builder at all, so that the
     * assertion below is "every removal is permitted" rather than "no bad word appears".
     *
     * @var list<string>
     */
    private const REMOVAL_VERBS = [
        'delete', 'forceDelete', 'forceDeleteQuietly', 'deleteQuietly',
        'truncate', 'destroy', 'detach', 'dissociate',
    ];

    private function assignPlanSource(): string
    {
        $source = $this->sourceWithoutComments('app/Models/User.php');

        $start = strpos($source, 'public function assignPlan(');
        $this->assertNotFalse($start, 'premise: User::assignPlan() exists and is spelled this way');

        // To the next method declaration at class-body indentation. `assignPlan()` is followed by
        // `currentPlan()`, so the window is the whole method and nothing after it.
        $end = strpos($source, "\n    public function ", $start + 10);
        $this->assertNotFalse($end, 'premise: another method follows assignPlan()');

        return substr($source, $start, $end - $start);
    }

    /**
     * THE GUARANTEE. Every row-removing statement in `assignPlan()` is one of the permitted ones.
     */
    #[Test]
    public function test_assign_plan_removes_nothing_but_the_entitlement_rows(): void
    {
        $body = $this->assignPlanSource();

        $found = [];
        foreach (self::REMOVAL_VERBS as $verb) {
            $offset = 0;
            while (($at = strpos($body, '->' . $verb . '(', $offset)) !== false) {
                // The statement this call belongs to: back to the previous `;`, `{` or `}`.
                $statementStart = max(
                    strrpos(substr($body, 0, $at), ';') ?: 0,
                    strrpos(substr($body, 0, $at), '{') ?: 0,
                    strrpos(substr($body, 0, $at), '}') ?: 0
                );
                // TO THE END OF THE STATEMENT, not to the end of the call. The first version
                // sliced `$at + strlen($verb) + 2` and lost the closing paren, so the extracted
                // text could never match the permitted list and the guard failed on correct
                // source -- a census that cannot reproduce the thing it permits is a census that
                // gets loosened.
                $statementEnd = strpos($body, ';', $at);
                $statement = trim(substr(
                    $body,
                    $statementStart + 1,
                    ($statementEnd === false ? strlen($body) : $statementEnd) - $statementStart - 1
                ));
                $found[] = preg_replace('/\s+/', ' ', $statement);
                $offset = $at + 1;
            }
        }

        foreach ($found as $statement) {
            $this->assertContains(
                $statement,
                self::PERMITTED_REMOVALS,
                "User::assignPlan() may not remove rows here: `{$statement}`.\n"
                . "EX-011 forbids deleting store data when a subscription ends and SAAS-006 forbids\n"
                . "deleting content that exceeds a downgraded plan's limits. Deactivate the row\n"
                . '(`is_active = 0`) as the two existing cascades do, or escalate to the owner.'
            );
        }
    }

    /**
     * THE PREMISE, WHICH IS THE HALF THAT ROTS. If the permitted statement ever stops appearing —
     * renamed, reformatted, moved out — the assertion above becomes vacuous and passes forever over
     * an empty set. CLAUDE.md records exactly this failure mode ("a census that reads comments can
     * be satisfied by prose"), so the ratchet is asserted in both directions.
     */
    #[Test]
    public function test_the_permitted_statement_is_really_in_the_method(): void
    {
        $body = $this->assignPlanSource();

        foreach (self::PERMITTED_REMOVALS as $statement) {
            $this->assertStringContainsString(
                $statement,
                preg_replace('/\s+/', ' ', $body),
                'the permitted-removals list must describe the method as it is, or the guard above '
                . 'is measuring an empty set'
            );
        }
    }

    /**
     * THE THREE AUTH EXPIRY SITES REMOVE NOTHING AT ALL. They are where a "wipe it on expiry"
     * change would most naturally be written — the handler already knows the subscription ended —
     * and unlike `assignPlan()` they have no legitimate removal to allow.
     */
    #[Test]
    public function test_no_expiry_handler_removes_a_row(): void
    {
        $files = [
            'app/Http/Controllers/Auth/AuthenticatedSessionController.php',
            'app/Http/Controllers/Auth/RegisteredUserController.php',
            'app/Http/Middleware/SetLocate.php',
        ];

        foreach ($files as $file) {
            $source = $this->sourceWithoutComments($file);

            foreach (self::REMOVAL_VERBS as $verb) {
                $this->assertStringNotContainsString(
                    '->' . $verb . '(',
                    $source,
                    $file . " must not remove rows: EX-011 forbids deleting store data when a\n"
                    . 'subscription ends, and these are the handlers that notice it has.'
                );
            }
        }
    }

    /**
     * NO SCHEDULED TASK PRUNES BY PLAN LIMIT. `routes/console.php` is the whole schedule — there is
     * no `app/Console/Kernel.php` on Laravel 11 — so this reads the one file that could introduce a
     * recurring deletion nobody drives in a test.
     *
     * -------------------------------------------------------------------------------------------
     *  THIS CASE WAS KEYED ON SIX DANGEROUS WORDS, AND A ONE-LINE MUTATION PROVED IT INSUFFICIENT
     * -------------------------------------------------------------------------------------------
     *
     * The list was `prune`, `cleanup`, `clean-up`, `purge`, `wipe`, `expire`. MEASURED 2026-12-01
     * by `tests/Support/bin/mutate-downgrade-actor-census.py`: adding
     * `Schedule::command('subscription:tidy')->daily()` to the schedule left this case **GREEN**,
     * because `tidy` is not one of the six.
     *
     * **AND THE WORD IS IN THIS FILE'S OWN DOCBLOCK.** The paragraph at the top names *"a 'tidy up
     * after cancellation' job"* as an example of exactly what this guard exists to catch — so the
     * one spelling the author had already written down is the one the list did not carry. That is
     * CLAUDE.md's rule in its sharpest form: *a list of dangerous spellings is always short by the
     * one nobody thought of*, and here they HAD thought of it.
     *
     * It is also the rule this file's own docblock states, three paragraphs above, and applies
     * correctly to `assignPlan()` — *THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE* — and did
     * not apply here.
     *
     * TWO READINGS NOW, AND THE FIRST IS THE AUTHORITATIVE ONE. The safe set: every command the
     * schedule registers must be DECLARED, so an undeclared one reddens this whatever it is called.
     * The word list is kept as a cheap second reading — it costs nothing and a second reading of
     * the same property is not waste — but it is no longer the only thing standing here.
     *
     * THE DECLARATION IS READ BY REFLECTION FROM `DowngradeActorCensusTest`, NOT COPIED. That file
     * enumerates the same set, and for the reason this file already applies to the removal
     * vocabulary: two copies of a census's subject set drift, and the drift is silent — whichever
     * file has the shorter list keeps passing while a new command goes unexamined in it. One
     * declaration, read from both.
     */
    #[Test]
    public function test_the_schedule_runs_no_plan_limit_prune(): void
    {
        $schedule = $this->sourceWithoutComments('routes/console.php');

        /*
         * READING 1 -- THE SAFE SET. Every registered command must be declared.
         */
        $declaration = new \ReflectionClass(DowngradeActorCensusTest::class);
        $constants = $declaration->getConstants();

        $this->assertArrayHasKey('DECLARED_SCHEDULED_COMMANDS', $constants,
            'DowngradeActorCensusTest::DECLARED_SCHEDULED_COMMANDS is gone or renamed. It is the '
            . 'one declaration of the scheduled command set and this case reads it rather than '
            . 'keeping a second copy; re-point this assertion rather than deleting it.');

        preg_match_all("/Schedule::command\(\s*'([^']+)'/", $schedule, $matches);

        $registered = $matches[1];
        sort($registered);

        $declared = array_keys($constants['DECLARED_SCHEDULED_COMMANDS']);
        sort($declared);

        /* PREMISE: the schedule was really read. Zero registered commands would make the
           comparison below pass against an emptied declaration too. */
        $this->assertNotEmpty($registered,
            'no scheduled command was found in routes/console.php. Either the schedule moved or '
            . 'the pattern stopped matching, and either makes reading 1 vacuous.');

        $this->assertSame($declared, $registered,
            "The scheduled command set changed.\n\nDeclared: " . implode(', ', $declared)
            . "\nRegistered: " . implode(', ', $registered) . "\n\n"
            . "routes/console.php is the whole schedule -- Laravel 11 has no Console/Kernel.php --\n"
            . "so a recurring deletion nobody drives in a test has to arrive here. EX-011 and\n"
            . "SAAS-006 forbid pruning merchant content by subscription state: read the new command\n"
            . 'against them, then declare it in DowngradeActorCensusTest with what it does.');

        /*
         * READING 2 -- the original word list, kept, and now applied to WHAT READING 1 HAS NOT
         * ALREADY ACCOUNTED FOR.
         *
         * `J85` SCHEDULED `kyc:expire` ON 2026-12-02 AND THE WORD LIST FIRED ON ITS NAME, which is
         * the case's own instruction arriving: *"if this command does something else, add it here
         * with its evidence."* The evidence is below. What is NOT done is the obvious thing --
         * dropping `expire` from the list -- because that would blind the reading for every future
         * command, which is the opposite of what the instruction asks for.
         *
         * SO THE DECLARED NAMES ARE REMOVED FROM THE SOURCE BEFORE THE SCAN, AND THAT IS A
         * COMPOSITION OF THE TWO READINGS RATHER THAN A RELAXATION OF EITHER. For a command that IS
         * declared, reading 1 has already done something strictly stronger than looking at its
         * name: it required a written declaration of what the command does, and then read the
         * command's own CLASS FILE for every removal verb in `REMOVAL_VERBS`. A word in a name is a
         * weaker test of the same property, applied to a thing already tested better. For a command
         * that is NOT declared, nothing is removed and the word list has exactly the force it had --
         * and reading 1 fails first anyway. A bare `purge` written anywhere else in the file is
         * still caught, because only the command names are removed.
         *
         * `kyc:expire`'s EVIDENCE, since that is what was asked: `KycRenewal::sweep()` moves an
         * `approved` document or verification whose `expires_on` has passed into `expired` and
         * writes one `audit_logs` row per transition. It is a status transition and an insert; it
         * deletes nothing, reads no plan, no limit and no entitlement, and touches no subscription
         * state. `KycExpirySweepCadenceTest::test_the_sweep_changes_no_entitlement_answer` drives
         * the three shapes a record can have before and after a sweep and asserts the entitlement
         * answers are identical, so the sweep is bookkeeping rather than a control -- the opposite
         * direction from the pruning `EX-011` and `SAAS-006` forbid.
         */
        $withoutDeclaredNames = strtolower($schedule);

        foreach ($declared as $command) {
            $withoutDeclaredNames = str_replace(strtolower($command), '', $withoutDeclaredNames);
        }

        foreach (['prune', 'cleanup', 'clean-up', 'purge', 'wipe', 'expire'] as $word) {
            $this->assertStringNotContainsString(
                $word,
                $withoutDeclaredNames,
                "routes/console.php schedules a command whose name suggests it removes things, and\n"
                . "it is not in DowngradeActorCensusTest::DECLARED_SCHEDULED_COMMANDS.\n"
                . 'EX-011 and SAAS-006 forbid pruning merchant content by subscription state; if '
                . 'this command does something else, declare it there with what it does -- which '
                . 'also puts its class file under the removal-verb check -- and add its evidence to '
                . 'the note above.'
            );
        }
    }
}
