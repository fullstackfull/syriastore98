<?php

namespace Tests\Feature\Support;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\SupportAccessConsent;
use App\Support\SupportAccess\SupportAccessQueue;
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
}
