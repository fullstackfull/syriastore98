<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessConsent;
use App\Support\SupportAccess\SupportAccessQueue;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE SAME ROOT CAUSE AS THE DOOR'S HTTP 500, ON THE TWO SCREENS.
 * =================================================================================================
 *
 * `SUPPORT-004` (c) records that the migration creating `support_access_grants` and
 * `support_access_approvals` is **NOT applied to production**. The code ships; the tables do not.
 *
 * `SupportAccessEnforcementReadinessTest` measured what that does to the impersonation door: a
 * **500**, in the shipped `enforce => false` mode, from `SupportAccessGate::activeGrant()` querying
 * a table that does not exist. Both support-access SCREENS read the same table through the same
 * kind of unguarded query, so both answer a 500 on that host:
 *
 *   the merchant's   `GET /support-access` → `SupportAccessConsent::grantsFor()`
 *   the operator's   `GET platform/support-access` → `SupportAccessQueue::grants()`
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY AN EMPTY LIST IS THE RIGHT ANSWER AND NOT A PAPERED-OVER ERROR
 * -------------------------------------------------------------------------------------------------
 *
 * Because it is TRUE. With no table there are no grants and none can be created, so "nobody has
 * support access to your stores" is exactly the state, and both screens already have a measured
 * empty state for it — no new string, no new layout, nothing to contrast-check. This is not a
 * `try/catch` hiding a fault: the authorization answers are unchanged (`SupportAccessGate` fails
 * closed, which `SupportAccessEnforcementReadinessTest` pins), and the fault itself is reported by
 * `php artisan support:access-arm` and by `support:access-gap`'s warning, which are the instruments
 * built to say so.
 *
 * **AND IT MUST NOT ADMIT ANYTHING.** The hazard in making a read fail soft is that a WRITE path
 * reads the soft failure as permission. Asserted below: with the schema absent the merchant's
 * consent POST and the operator's approve POST both still refuse, and neither reports success.
 */
class SupportAccessScreensSurviveAnUnappliedMigrationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->makePlatformAdmin();
        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        (new User)->flushCache();

        $this->requireTable('support_access_grants');
    }

    private function unapplyTheMigration(): void
    {
        Schema::drop('support_access_approvals');
        Schema::drop('support_access_grants');

        $this->assertFalse(
            Schema::hasTable('support_access_grants'),
            'PREMISE: the grants table was not dropped, so nothing below measures the unapplied '
            . 'migration case.'
        );
    }

    public function test_the_merchant_consent_screen_renders_an_empty_state(): void
    {
        $this->unapplyTheMigration();

        $response = $this->actingAs($this->merchant)->get(route('support-access.index'));

        $response->assertOk();
    }

    public function test_the_operator_queue_renders_an_empty_state(): void
    {
        $this->unapplyTheMigration();

        $response = $this->actingAs($this->operator)->get(route('platform.support_access.index'));

        $response->assertOk();
    }

    /** The predicates answer an empty collection rather than raising. */
    public function test_both_predicates_answer_empty_rather_than_raising(): void
    {
        $this->unapplyTheMigration();

        $this->assertCount(0, SupportAccessConsent::grantsFor($this->merchant));
        $this->assertCount(0, SupportAccessQueue::grants());
        $this->assertNull(SupportAccessQueue::grantFor(1));
    }

    /**
     * A SOFT READ MUST NOT BECOME A SOFT WRITE.
     *
     * The grant id is one that cannot exist, so a handler that treated "not found" as "proceed"
     * would be caught here too. Neither POST may report success.
     */
    public function test_no_write_path_reports_success_while_the_schema_is_absent(): void
    {
        $this->unapplyTheMigration();

        $consent = $this->actingAs($this->merchant)
            ->post(route('support-access.consent', 1));

        $this->assertNull(
            session('success'),
            'the merchant consent POST reported SUCCESS while the grant table did not exist, so a '
            . 'read made to fail soft has been read by a write path as permission'
        );

        $approve = $this->actingAs($this->operator)
            ->post(route('platform.support_access.approve', 1));

        $this->assertNull(
            session('success'),
            'the operator approval POST reported SUCCESS while the grant table did not exist'
        );

        // And neither crashed: a 500 here would be the same defect this file is about.
        $this->assertNotSame(500, $consent->getStatusCode());
        $this->assertNotSame(500, $approve->getStatusCode());
    }

    /**
     * THE CREATION DOOR, WHICH IS THE ONE THAT WAS STILL 500ING.
     *
     * `POST platform/support-access` passes its validator -- `store_id` exists, the kind, scope and
     * duration are all well formed -- and then called `SupportAccessGrant::create()` with no
     * schema guard, so with the migration unapplied the operator got an **HTTP 500** from a
     * `QueryException` where every READ path on this rail answered an empty state. The handler
     * catches `InvalidArgumentException` only, so the guard had to be in
     * `SupportAccessGrants::request()` and had to throw that.
     *
     * FOUND BY AN INDEPENDENT REVIEW OF THE SLICE, not by this file -- which had asserted the
     * consent and approve POSTs and simply did not drive this one. That is the shape worth
     * remembering: the case list was "the write paths", and it was short by the write path that
     * creates the row.
     *
     * FIVE CLAIMS, AND THE FIRST THREE WERE NOT ENOUGH -- an independent review of this slice said
     * so and was right. "Not a 500, no success flash, the table still absent" is satisfied by ANY
     * 302 that never reaches the handler at all: the `['auth','xss','setlocate','verified']` stack
     * answers one, and so does a validator rejection. The case would then be green against a
     * guard that had been deleted, which is this repository's own rule about keying a refusal
     * assertion on the REASON rather than the status.
     *
     * So it now pins the signature only this handler emits: the `error` flash, and the words of
     * the message `store()` flashes when it catches the `InvalidArgumentException` the guard
     * throws. That string is reachable from nowhere else on this route, and a redirect from the
     * middleware stack carries no flash at all.
     *
     * The request is a VALID one, deliberately: a malformed one would have been refused by the
     * validator above the guard and would prove nothing about it.
     */
    public function test_the_creation_door_refuses_rather_than_raising_while_the_schema_is_absent(): void
    {
        $this->unapplyTheMigration();

        $response = $this->actingAs($this->operator)->post(route('platform.support_access.store'), [
            'store_id' => $this->store->id,
            'kind' => AccessKind::SUPPORT,
            'scope' => SupportAccessScope::FULL,
            'reason' => 'A valid request, so the refusal under test is the schema guard and not the validator.',
            'duration_minutes' => 30,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'the operator creation POST answered a 500 with the migration unapplied. Every read '
            . 'path on this rail answers an empty state on the same condition; this one reached '
            . '`SupportAccessGrant::create()`. The guard belongs in `SupportAccessGrants::request()` '
            . 'and must throw `InvalidArgumentException`, which is the only refusal '
            . '`SupportAccessOperatorController::store()` catches.');

        $this->assertNull(session('success'),
            'the creation POST reported SUCCESS while the grant table did not exist, so an '
            . 'operator was told a request had been recorded that cannot exist.');

        $response->assertSessionHas('error');

        $this->assertStringContainsString(
            'could not be recorded',
            (string) session('error'),
            'the refusal carries no `error` flash naming the failure, so this case cannot tell '
            . '`SupportAccessOperatorController::store()` catching the schema guard apart from a '
            . 'redirect that never reached the handler -- the middleware stack and a validator '
            . 'rejection both answer a flashless 302 and would satisfy every other assertion here.'
        );

        $this->assertFalse(Schema::hasTable('support_access_grants'),
            'the table came back during the request, so the two assertions above measured a '
            . 'different world than the one this case is about.');
    }

    /**
     * THE PREMISE OF EVERY CASE ABOVE: `RefreshDatabase` PUTS THE TABLES BACK.
     *
     * `unapplyTheMigration()` drops two real tables inside a transaction-wrapped test. If that
     * rollback ever stopped restoring them -- a change of driver, a `DDL` that commits -- every
     * later test in the process would run against a schema missing them and fail in places that
     * have nothing to do with support access. Asserting it here says so once, in the file that
     * does the dropping.
     */
    public function test_the_dropped_tables_are_restored_for_the_next_test(): void
    {
        $this->assertTrue(Schema::hasTable('support_access_grants'),
            'the grants table is absent at the START of a case that never dropped it, so a '
            . 'previous case\'s drop outlived its test and the rest of this process is measuring '
            . 'an unapplied migration it did not ask for.');

        $this->assertTrue(Schema::hasTable('support_access_approvals'),
            'the approvals table is absent at the START of a case that never dropped it.');
    }
}
