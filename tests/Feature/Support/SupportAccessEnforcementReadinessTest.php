<?php

namespace Tests\Feature\Support;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessAudit;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * WHAT MAKES `support_access.enforce => true` SAFE TO SWITCH ON.
 * =================================================================================================
 *
 * `SUPPORT-004` (b). The requirement row records enforcement as OFF by default with a stated
 * reason: *"`true` with an empty grant table would refuse EVERY support login on first deploy"*.
 * That reason is real, and left alone it makes the safe default the permanently-off one — the
 * mechanism is built, measured, and can never be turned on, because the day it is turned on is
 * always a day the table is empty.
 *
 * This file is the mechanism that removes the reason, and it is driven at the REAL door
 * (`GET store/{id}/login-with-admin`), not against the predicate in isolation.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DEFECT THIS FILE WAS WRITTEN FOR, WHICH IS LIVE IN THE SHIPPED DEFAULT MODE
 * -------------------------------------------------------------------------------------------------
 *
 * `SUPPORT-004` (c) records that the migration is **NOT applied to production**. And
 * `StoreController::LoginWithAdmin()` calls `SupportAccessGate::impersonationDecision()`
 * UNCONDITIONALLY — above the `isEnforced()` test, not inside it. So on a production deploy of this
 * branch, with the migration unapplied, `SupportAccessGrant::query()` runs against a table that
 * does not exist and the support login door answers a **500**, in `enforce => false` mode, with no
 * audit row and no refusal — the one mode whose whole contract is *"the access proceeds exactly as
 * it does today"*.
 *
 * So the flip was not merely unsafe; the door was already broken on the deploy path, and flipping
 * `enforce` would have changed a crash into a different crash rather than into enforcement.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FOUR STATES, AND WHY EMPTINESS IS NOT ONE OF THEM
 * -------------------------------------------------------------------------------------------------
 *
 *   MEASURING   `enforce => false`. Admit, and write `support_access_ungranted`. Unchanged.
 *   INERT       `enforce => true` and the schema is ABSENT. Admit, and say so loudly. Enforcement
 *               that cannot be honoured must not be performed: a refusal here would lock every
 *               support agent out of the platform for a reason no operator could diagnose.
 *   GRACE       `enforce => true`, schema present, and the configured start instant is still in the
 *               future. Admit, and record the grace. This is the first-deploy window: the owner
 *               flips the flag, merchants get a stated period to consent and operators to request,
 *               and nothing breaks while they do.
 *   ENFORCING   `enforce => true`, schema present, grace elapsed or unset. Refuse.
 *
 * **AN EMPTY GRANT TABLE IS `ENFORCING`, NOT `INERT`, AND THAT IS THE LOAD-BEARING LINE IN THIS
 * FILE.** Readiness is SCHEMA PRESENCE ONLY. Making emptiness fail open would read as the kinder
 * choice and would be a permanent bypass of the entire requirement: the table is empty until the
 * first grant, so enforcement would never begin — and worse, an operator could revoke the last
 * grant to switch enforcement off from inside the product. `config/support_access.php` already
 * refuses a zero approver requirement rather than letting an unset value become unlimited access;
 * this is the same rule one level up. `test_an_empty_grant_table_is_ready_so_enforcement_still_refuses`
 * is the assertion, and it is a REGRESSION guard rather than new behaviour: it passes before this
 * slice and must never stop passing.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE REFUSAL IS KEYED ON ITS REASON
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: a 302 from a missing row and a 302 from a gate are the same status and opposite facts.
 * Every case below asserts the session error MESSAGE and whether the `web` guard now holds the
 * MERCHANT — the thing that actually happened or did not — never a bare status.
 */
class SupportAccessEnforcementReadinessTest extends SecurityTestCase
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

        config()->set('support_access.max_duration_minutes', 1440);
        config()->set('support_access.emergency.required_approvals', 2);
        config()->set('support_access.enforcement_starts_at', null);

        // PREMISE: the policy admits this pairing, so everything below measures the ENFORCEMENT
        // layer and not `UserPolicy::impersonate` -- both of which refuse with `redirect()->back()`.
        $this->assertTrue($this->operator->canImpersonate(), 'PREMISE: the operator cannot impersonate.');
        $this->assertTrue($this->merchant->canBeImpersonated(), 'PREMISE: the merchant is not impersonable.');

        $this->requireTable('support_access_grants');
        $this->requireTable('support_access_approvals');
    }

    private function takeRoute(User $target): string
    {
        return route('login.with.admin', Crypt::encrypt($target->id));
    }

    private function actions(): array
    {
        return AuditLog::query()->withoutGlobalScopes()->orderBy('id')->pluck('action')->all();
    }

    /**
     * Simulate `SUPPORT-004` (c): the code is deployed and the migration is not applied.
     *
     * DDL IS TRANSACTIONAL ON SQLITE, so `RefreshDatabase`'s surrounding transaction restores both
     * tables at the end of the test. Asserted below rather than assumed -- if this ever stopped
     * holding, every later test in the process would run against a missing table and the failures
     * would point anywhere but here.
     */
    private function unapplyTheMigration(): void
    {
        Schema::drop('support_access_approvals');
        Schema::drop('support_access_grants');

        $this->assertFalse(
            Schema::hasTable('support_access_grants'),
            'PREMISE: the grants table was not dropped, so this test is not measuring the '
            . 'unapplied-migration case at all.'
        );
    }

    // =============================================================================================
    //  INERT -- enforcement that cannot be honoured is not performed, and is not silent
    // =============================================================================================

    /**
     * THE LIVE DEFECT, IN THE SHIPPED DEFAULT MODE.
     *
     * `enforce => false` promises the access "proceeds exactly as it does today". With the
     * migration unapplied it answered a 500 instead, because `impersonationDecision()` is called
     * above the `isEnforced()` test. This is the regression that reaches production first, since
     * (c) says the migration is not applied there.
     */
    public function test_the_shipped_default_mode_survives_an_unapplied_migration(): void
    {
        config()->set('support_access.enforce', false);
        $this->unapplyTheMigration();

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertRedirect('dashboard');
        $this->assertSame(
            $this->merchant->id,
            auth('web')->id(),
            'the unenforced mode no longer admits the support login when the grant migration is '
            . 'unapplied. That mode promises the access proceeds exactly as it does today, and '
            . 'SUPPORT-004 (c) records the migration is NOT applied to production.'
        );
    }

    /**
     * ENFORCEMENT THAT CANNOT BE HONOURED MUST NOT REFUSE.
     *
     * With no schema there is no way to express a consent, so refusing would lock every support
     * agent out of every merchant with no path to a grant -- the lockout the default-off state
     * exists to avoid, arriving the moment the owner flips the flag on a host whose migrations are
     * behind.
     */
    public function test_enforcement_does_not_refuse_when_the_mechanism_cannot_be_honoured(): void
    {
        config()->set('support_access.enforce', true);
        $this->unapplyTheMigration();

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertRedirect('dashboard');
        $this->assertSame(
            $this->merchant->id,
            auth('web')->id(),
            'enforcement refused the support login while the grant schema was absent. No consent '
            . 'can exist without the table, so this refuses every support agent on every merchant '
            . 'with no path to a grant.'
        );
    }

    /** An inert enforcement is recorded, so "we switched it on" and "it is doing nothing" differ. */
    public function test_an_inert_enforcement_is_recorded_rather_than_silent(): void
    {
        config()->set('support_access.enforce', true);
        $this->unapplyTheMigration();

        $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $this->assertContains(
            SupportAccessAudit::NOT_READY,
            $this->actions(),
            'enforcement was configured ON, could not be honoured, and admitted the access without '
            . 'recording that. An operator reading the trail would believe support access was '
            . 'governed by consent when it was not governed at all.'
        );
    }

    /**
     * THE GAP FIGURE MUST NOT COUNT AN UNDEPLOYED MECHANISM AS A MISSING CONSENT.
     *
     * `SUPPORT-004` (d) makes the gap countable: in `false` mode every ungranted support login
     * writes `support_access_ungranted`, and `php artisan support:access-gap` reads those rows.
     * **That figure is the input to the owner's enforcement decision**, so what it counts matters
     * as much as that it exists.
     *
     * With the schema absent, every access is ungranted BY CONSTRUCTION -- no consent can be
     * expressed, so no grant can exist. Writing `ungranted` there would report "support reached
     * merchant data without consent" for an access where the mechanism was simply not deployed, and
     * the owner would read a 100% gap as evidence about operator behaviour. They are different
     * facts and the trail must not conflate them.
     */
    public function test_an_absent_schema_is_not_counted_as_a_missing_consent(): void
    {
        config()->set('support_access.enforce', false);
        $this->unapplyTheMigration();

        $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $actions = $this->actions();

        $this->assertContains(SupportAccessAudit::NOT_READY, $actions);
        $this->assertNotContains(
            SupportAccessAudit::UNGRANTED,
            $actions,
            'an access taken while the grant schema was absent was recorded as a MISSING CONSENT. '
            . 'No consent can exist without the table, so this inflates the one figure the owner '
            . 'reads to decide whether to enforce -- it would report a total gap as evidence about '
            . 'operator behaviour when the mechanism was never deployed.'
        );
    }

    // =============================================================================================
    //  EMPTINESS IS NOT UNREADINESS -- the bypass this design must not have
    // =============================================================================================

    /**
     * REGRESSION GUARD, NOT NEW BEHAVIOUR. Passes before this slice and must never stop.
     *
     * If readiness ever grew to mean "there are grants", the table being empty until the first
     * grant would mean enforcement never begins, and revoking the last grant would switch
     * enforcement off from inside the product.
     */
    public function test_an_empty_grant_table_is_ready_so_enforcement_still_refuses(): void
    {
        config()->set('support_access.enforce', true);

        $this->assertSame(
            0,
            SupportAccessGrant::query()->count(),
            'PREMISE: the grant table is not empty, so this case does not measure emptiness.'
        );

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertSessionHas('error');
        $this->assertStringContainsString(
            'consent',
            (string) session('error'),
            'the refusal did not name consent as the reason, so it may be a refusal from a '
            . 'different branch of the handler'
        );
        $this->assertNotSame(
            $this->merchant->id,
            auth('web')->id(),
            'an EMPTY grant table waved the support login through while enforcement was on. '
            . 'Emptiness must never be readiness: the table is empty until the first grant, so '
            . 'this would mean enforcement never begins and that revoking the last grant disables '
            . 'it from inside the product.'
        );
    }

    // =============================================================================================
    //  GRACE -- the first-deploy window that makes the flip survivable
    // =============================================================================================

    /** Within the window the flag is on, the access proceeds, and the grace is on the record. */
    public function test_within_the_grace_window_enforcement_admits_and_records_the_grace(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', now()->addDays(7)->toIso8601String());

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertRedirect('dashboard');
        $this->assertSame(
            $this->merchant->id,
            auth('web')->id(),
            'the grace window did not admit the access, so flipping enforce => true still breaks '
            . 'every support login on the first deploy and the window buys nothing.'
        );
        $this->assertContains(
            SupportAccessAudit::GRACE,
            $this->actions(),
            'the access was admitted inside the grace window without recording it, so the window '
            . 'cannot be measured and nobody can tell when it is safe to let it close.'
        );
    }

    /** And when the window closes, it really closes. */
    public function test_after_the_grace_window_enforcement_refuses(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', now()->subMinute()->toIso8601String());

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertSessionHas('error');
        $this->assertStringContainsString('consent', (string) session('error'));
        $this->assertNotSame(
            $this->merchant->id,
            auth('web')->id(),
            'the grace window had elapsed and the access was still admitted, so the window never '
            . 'closes and enforcement is permanently off by configuration.'
        );
    }

    // =============================================================================================
    //  THE POLICY STILL RUNS FIRST IN EVERY NEW MODE -- every principal driven
    // =============================================================================================

    /**
     * THE TWO NEW ADMITTING STATES MUST NOT LEAK PAST `UserPolicy::impersonate`.
     *
     * This slice's whole mechanism is "sometimes admit an access that enforcement would refuse", so
     * the question a reviewer asks is whether admitting-by-MODE can admit someone the POLICY
     * refuses. Structurally it cannot — `authorize('impersonate', $user)` runs ABOVE the
     * enforcement branch in `LoginWithAdmin()`, and the grant mechanism is documented as strictly
     * narrowing — but "structurally it cannot" is the claim, not the evidence, and the existing
     * coverage drives this only in the `false` mode, which is the one mode my change leaves alone.
     *
     * EVERY PRINCIPAL, IN BOTH NEW MODES. A merchant and a merchant's STAFF member, against another
     * merchant; and the operator against another operator. **403, never 401** — the shipped Flutter
     * admin app force-logs-out on any 401, so a refusal that changed status would be a user-visible
     * regression on a path that app calls.
     *
     * @dataProvider newlyAdmittingModes
     */
    public function test_no_new_mode_admits_a_principal_the_policy_refuses(string $label): void
    {
        config()->set('support_access.enforce', true);

        if ($label === 'grace') {
            config()->set('support_access.enforcement_starts_at', now()->addDays(7)->toIso8601String());
        } else {
            $this->unapplyTheMigration();
        }

        $victim = $this->makeMerchant();
        $this->makeStore($victim, ['default_language' => 'en']);
        $staff = $this->makeStaff($this->merchant);
        $otherOperator = $this->makePlatformAdmin();
        (new User)->flushCache();

        foreach ([
            'a merchant' => $this->merchant,
            'a merchant\'s staff member' => $staff,
        ] as $who => $actor) {
            $this->actingAs($actor)
                ->get($this->takeRoute($victim))
                ->assertForbidden();

            $this->assertSame(
                (int) $actor->id,
                (int) auth('web')->id(),
                $who . ' became another merchant in the ' . $label . ' mode. The enforcement mode '
                . 'decides whether a CONSENT is required; it must never decide whether the '
                . 'impersonation POLICY applies, and authorize() runs above it for that reason.'
            );
        }

        // And an operator is still not impersonable by another operator.
        $this->actingAs($this->operator)
            ->get($this->takeRoute($otherOperator))
            ->assertForbidden();
    }

    /** @return array<string, array{0: string}> */
    public static function newlyAdmittingModes(): array
    {
        return ['grace' => ['grace'], 'not ready' => ['not_ready']];
    }

    /**
     * A grace window does not widen a CONSENTED access, and does not stop one being counted.
     *
     * The positive control for the grace state: inside the window a real grant must still be the
     * thing that admits, and must still record a USE rather than a grace.
     */
    public function test_inside_the_grace_window_a_consented_grant_is_still_used_and_counted(): void
    {
        config()->set('support_access.enforce', true);
        config()->set('support_access.enforcement_starts_at', now()->addDays(7)->toIso8601String());

        $grant = SupportAccessGrants::request(
            $this->operator,
            (int) $this->store->id,
            AccessKind::SUPPORT,
            SupportAccessScope::FULL,
            'The merchant asked for help with their checkout.',
            60
        );
        SupportAccessGrants::consent($grant, $this->merchant);

        $response = $this->actingAs($this->operator)->get($this->takeRoute($this->merchant));

        $response->assertRedirect('dashboard');

        $actions = $this->actions();

        $this->assertContains(
            SupportAccessAudit::USED,
            $actions,
            'a consented grant inside the grace window did not record a use, so the grace state '
            . 'is swallowing the per-use trail the merchant is promised.'
        );
        $this->assertNotContains(
            SupportAccessAudit::GRACE,
            $actions,
            'a CONSENTED access was recorded as a grace admission. The grace row would then count '
            // The gap report reads these rows; a grace row here inflates the figure the owner
            // reads when deciding whether to let the window close.
            . 'accesses that were properly authorised, and overstate the remaining gap.'
        );
    }
}
