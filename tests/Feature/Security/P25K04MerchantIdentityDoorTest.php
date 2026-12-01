<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * `P2.5-K-04` — THE MERCHANT-IDENTITY DOOR, DRIVEN THROUGH THE REAL ROUTES.
 * =================================================================================================
 *
 * THE RULING, verbatim from `docs/development/OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30
 * (batch six)* table: **"Decline §8.1; the grant stays; gate the merchant-identity door."** Part (3)
 * is this door: *"`StoreController::edit()`/`update()` gets a permission and a policy: it rewrites a
 * merchant's NAME and EMAIL gated on `type == 'super admin'` alone, and in this codebase that string
 * comparison is the only control on the door. Identity change with no permission, no policy and no
 * audit basis."*
 *
 * `tests/Unit/Security/P25K04StoreIdentityPolicyTest` pins the POLICY and the other two parts of the
 * decision. This file pins the DOOR, because a policy nothing calls is not a control.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT `PUT /stores/{id}` ACTUALLY WRITES, measured on `355e932a6` before the gate
 * -------------------------------------------------------------------------------------------------
 *
 * Four columns across two tables, in one request: `users.name`, `users.email`, `stores.name`,
 * `stores.slug` and `stores.email`. The e-mail is an account-takeover primitive — change the
 * address, then drive password reset against the new one — and the slug is the storefront's public
 * identity, the key every storefront handler resolves its tenant from (`getStore($slug)`).
 *
 * An operator holding NO permission at all took all five, answered `302` to the referer with
 * `success: User Successfully Updated!`, and wrote NOTHING to `audit_logs`. That is the state the
 * decision describes, and `test_the_operator_without_the_permission_is_refused` is its inverse.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THIS FILE AVOIDS PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * THE MIDDLEWARE DOES NOT ANSWER FOR THE HANDLER, and that is checked rather than assumed. Measured
 * from the booted router, both routes carry exactly `web, auth, xss, setlocate, verified` — no
 * `abort()`ing authorization middleware — so the handler really runs and its refusal is observable.
 * `CLAUDE.md` records the opposite case (`PlanController::planDisable`) as a gate whose HTTP tests
 * were green against a handler that admitted the wrong principal. The `xss` middleware DOES carry an
 * updater gate that fires for `type == 'super admin'` and would redirect every operator case to
 * `LaravelUpdater::welcome` under `RefreshDatabase`; `SecurityTestCase::satisfyUpdaterGate()` is
 * what stops that, and `test_the_premise_the_operator_reaches_the_handler_at_all` asserts the
 * landed path rather than the status code, because a redirect to the updater is also a 302.
 *
 * EVERY REFUSAL IS KEYED ON THE ROW, NOT THE STATUS. `edit()` and `update()` answer
 * `redirect()->back()` for a permission failure, for an unresolvable id and for a failed validator,
 * so a 302 is three opposite facts. Each case reads the four columns raw.
 *
 * READ RAW. `Store` and `User` are `Cachable` and the suite runs under `CACHE_STORE=array`, so every
 * assertion about what was written goes through `DB::table()`.
 */
class P25K04MerchantIdentityDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const ORIGINAL_MERCHANT_NAME = 'P25K04 Original Merchant';
    private const ATTEMPTED_NAME = 'P25K04 Rewritten Merchant';
    private const ATTEMPTED_STORE_NAME = 'P25K04 Rewritten Store';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget('admin_details');
        config(['laratrust.cache.enabled' => false]);
    }

    // ---------------------------------------------------------------------------------------------
    //  FIXTURES
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(): array
    {
        $merchant = $this->makeMerchant([
            'name' => self::ORIGINAL_MERCHANT_NAME,
            'email' => 'p25k04-merchant-' . $this->uniqueFixtureRef() . '@example.test',
        ]);
        $store = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store->fresh()];
    }

    private function grantEditUser(User $user): User
    {
        $this->grantPermission($user, 'Edit User');

        return User::find($user->id);
    }

    private function postUpdate(User $actor, Store $store, string $email)
    {
        return $this->actingAs($actor)->from('/stores')->put('/stores/' . $store->id, [
            'name' => self::ATTEMPTED_NAME,
            'storename' => self::ATTEMPTED_STORE_NAME,
            'email' => $email,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    //  RAW READS
    // ---------------------------------------------------------------------------------------------

    private function userRow(User $user): object
    {
        return DB::table('users')->where('id', $user->id)->first();
    }

    private function storeRow(Store $store): object
    {
        return DB::table('stores')->where('id', $store->id)->first();
    }

    private function auditRowsFor(Store $store): array
    {
        return DB::table('audit_logs')
            ->where('subject_type', Store::class)
            ->where('subject_id', $store->id)
            ->get()
            ->all();
    }

    /** The identity is exactly where it was, in both tables. */
    private function assertTheIdentityDidNotMove(User $merchant, Store $store, object $userBefore, object $storeBefore, string $because): void
    {
        $user = $this->userRow($merchant);
        $row = $this->storeRow($store);

        $this->assertSame($userBefore->name, $user->name,
            $because . ' -- users.name is now ' . var_export($user->name, true) . '.');
        $this->assertSame($userBefore->email, $user->email,
            $because . ' -- users.email is now ' . var_export($user->email, true)
            . ', which is the account-takeover primitive: change the address, then drive password '
            . 'reset against it.');
        $this->assertSame($storeBefore->name, $row->name,
            $because . ' -- stores.name is now ' . var_export($row->name, true) . '.');
        $this->assertSame($storeBefore->slug, $row->slug,
            $because . ' -- stores.slug is now ' . var_export($row->slug, true)
            . ', and the slug is the key every storefront handler resolves its tenant from.');
        $this->assertSame($storeBefore->email, $row->email,
            $because . ' -- stores.email is now ' . var_export($row->email, true) . '.');
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE OPERATOR REACHES THE HANDLER, and the LANDED PATH says so rather than the status code.
     *
     * `XSS::handle()`'s updater gate answers `redirect()->route('LaravelUpdater::welcome')` for a
     * `super admin` whenever a migration on disk is not recorded, which under `RefreshDatabase` is
     * every module migration. That is a 302 exactly like the handler's own refusal, so a status
     * assertion here would photograph the wrong screen.
     */
    public function test_the_premise_the_operator_reaches_the_handler_at_all(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->grantEditUser($this->makePlatformAdmin());

        $response = $this->actingAs($operator)->from('/stores')->get('/stores/' . $merchant->id . '/edit');

        $this->assertNotSame(
            route('LaravelUpdater::welcome'),
            $response->headers->get('Location'),
            'The `xss` updater gate redirected the operator before the handler ran, so every case '
            . 'in this file would be measuring the middleware. SecurityTestCase::satisfyUpdaterGate() '
            . 'is what prevents it.'
        );

        $this->assertSame(200, $response->getStatusCode(),
            'GET /stores/{userId}/edit did not render for a permitted operator. Landed at: '
            . var_export($response->headers->get('Location'), true));
    }

    /**
     * AND THE ROUTES CARRY NO `abort()`ING AUTHORIZATION MIDDLEWARE, so a handler-level refusal is
     * what an HTTP case in this file observes. Read from the booted router.
     */
    public function test_the_premise_the_doors_authorization_is_in_the_handler(): void
    {
        foreach ([
            'App\Http\Controllers\StoreController@edit',
            'App\Http\Controllers\StoreController@update',
        ] as $action) {
            $route = collect(app('router')->getRoutes()->getRoutes())
                ->first(fn ($r) => $r->getActionName() === $action);

            $this->assertNotNull($route, $action . ' is routed nowhere, so this file tests nothing.');

            $this->assertSame(
                ['web', 'auth', 'xss', 'setlocate', 'verified'],
                $route->gatherMiddleware(),
                $action . ' gained or lost middleware. If an authorization middleware now answers '
                . 'first, the handler checks in this file become invisible to an HTTP test -- the '
                . '`PlanController::planDisable` failure mode CLAUDE.md records -- and these cases '
                . 'must move to calling the handler directly.'
            );
        }
    }

    // =============================================================================================
    //  PART 3 -- the permission, measured at the door
    // =============================================================================================

    /**
     * THE DEFECT THE DECISION NAMES. An operator holding NOTHING rewrote a merchant's name and
     * e-mail, the store's name and the storefront's public slug.
     */
    public function test_the_operator_without_the_permission_is_refused(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->makePlatformAdmin();

        $this->assertSame([], $operator->allPermissions()->pluck('name')->all(),
            'Premise: this operator must hold nothing, or the case is not measuring the permission.');

        $userBefore = $this->userRow($merchant);
        $storeBefore = $this->storeRow($store);

        $because = 'P2.5-K-04: an operator holding NO permission at all rewrote a merchant\'s '
            . 'identity through PUT /stores/{id}, which before this gate was controlled by the '
            . 'string comparison `type == \'super admin\'` and nothing else';

        $response = $this->postUpdate($operator, $store, 'p25k04-attacker-' . uniqid() . '@example.test');

        $this->assertNotSame(500, $response->getStatusCode(),
            $because . ' -- the door answered 500, which is a crash and not a refusal.');

        $this->assertTheIdentityDidNotMove($merchant, $store, $userBefore, $storeBefore, $because);

        /* And the READ door is refused the same way, since the decision names edit() as well. */
        $read = $this->actingAs($operator)->from('/stores')->get('/stores/' . $merchant->id . '/edit');

        $this->assertSame(302, $read->getStatusCode(),
            $because . ' -- GET /stores/{userId}/edit rendered the identity form for an operator '
            . 'holding nothing. The decision names edit() and update() together.');
        $this->assertNotSame(route('LaravelUpdater::welcome'), $read->headers->get('Location'),
            $because . ' -- the refusal above is the updater gate, not this door\'s.');
        $this->assertSame(__('Permission denied.'), session('error'),
            $because . ' -- the refusal did not carry this door\'s own reason, so a 302 from a '
            . 'missing row and a 302 from the gate are indistinguishable.');
    }

    /**
     * AND THE DOOR IS GATED, NOT CLOSED. The owner's part (2) is explicit that *"an operator who
     * cannot manage users cannot run the platform"*, so the operator holding the permission the
     * platform hands them at every login must still be able to do the work.
     */
    public function test_the_operator_holding_the_permission_can_still_do_the_work(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->grantEditUser($this->makePlatformAdmin());
        $newEmail = 'p25k04-legit-' . uniqid() . '@example.test';

        $response = $this->postUpdate($operator, $store, $newEmail);

        $this->assertNotSame(500, $response->getStatusCode(),
            'The legitimate operator write answered 500. Body: ' . substr((string) $response->getContent(), 0, 300));

        $user = $this->userRow($merchant);
        $row = $this->storeRow($store);

        $this->assertSame(self::ATTEMPTED_NAME, $user->name,
            'The permitted operator could not rewrite users.name. The gate is too tight, which is '
            . 'a defect and not a fix -- the owner decided to GATE this door, not to remove it. '
            . 'session(error): ' . var_export(session('error'), true));
        $this->assertSame($newEmail, $user->email,
            'The permitted operator could not rewrite users.email.');
        $this->assertSame(self::ATTEMPTED_STORE_NAME, $row->name,
            'The permitted operator could not rewrite stores.name.');
        $this->assertSame($newEmail, $row->email,
            'The permitted operator could not rewrite stores.email.');
    }

    /**
     * A MERCHANT IS STILL REFUSED, and holding `Edit User` -- which every merchant can grant inside
     * their own tenant -- does not change that. This is the limb that makes the new permission an
     * ADDITION to the operator test rather than an alternative to it.
     */
    public function test_a_merchant_holding_edit_user_is_still_refused(): void
    {
        [$victim, $victimStore] = $this->merchantWithStore();
        [$attacker, ] = $this->merchantWithStore();
        $attacker = $this->grantEditUser($attacker);

        $this->assertTrue($attacker->isAbleTo('Edit User'),
            'Premise: the attacker must really hold `Edit User`, or this case passes on the '
            . 'permission limb instead of the operator one.');

        $userBefore = $this->userRow($victim);
        $storeBefore = $this->storeRow($victimStore);

        $because = 'P2.5-K-04: a MERCHANT holding `Edit User` -- a permission any merchant can grant '
            . 'themselves inside their own tenant -- rewrote another merchant\'s identity';

        $this->postUpdate($attacker, $victimStore, 'p25k04-cross-' . uniqid() . '@example.test');

        $this->assertTheIdentityDidNotMove($victim, $victimStore, $userBefore, $storeBefore, $because);
    }

    /** Tenant staff, likewise. */
    public function test_tenant_staff_holding_edit_user_are_still_refused(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $staff = $this->grantEditUser($this->makeStaff($merchant, ['current_store' => $store->id]));

        $userBefore = $this->userRow($merchant);
        $storeBefore = $this->storeRow($store);

        $because = 'P2.5-K-04: a `staff` row holding `Edit User` rewrote their own employer\'s '
            . 'identity and their storefront\'s public slug through the platform store door';

        $this->postUpdate($staff, $store, 'p25k04-staff-' . uniqid() . '@example.test');

        $this->assertTheIdentityDidNotMove($merchant, $store, $userBefore, $storeBefore, $because);
    }

    // =============================================================================================
    //  THE AUDIT BASIS -- the third phrase of the decision's own diagnosis
    // =============================================================================================

    /**
     * *"Identity change with no permission, no policy and no audit basis."* The first two are the
     * gate above; this is the third. `UserController::update()` already writes
     * `AuditLog::record('user_updated', ...)` for the same two columns through the other door, so
     * this is that door's own precedent rather than a new mechanism, and it changes no
     * authorization.
     */
    public function test_a_permitted_identity_change_is_recorded(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->grantEditUser($this->makePlatformAdmin());
        $newEmail = 'p25k04-audited-' . uniqid() . '@example.test';

        $this->assertSame([], $this->auditRowsFor($store),
            'Premise: no audit row for this store before the request.');

        $this->postUpdate($operator, $store, $newEmail);

        $rows = $this->auditRowsFor($store);

        $this->assertCount(1, $rows,
            'A merchant-identity change wrote ' . count($rows) . ' audit rows. The decision names '
            . '"no audit basis" as part of what is wrong with this door, and the sibling user door '
            . 'already records the same two columns.');

        $row = $rows[0];

        $this->assertSame('store_identity_updated', $row->action);
        $this->assertSame((int) $operator->id, (int) $row->user_id,
            'The audit row does not name the actor, so it is not an audit basis.');
        $this->assertSame(Store::class, (string) $row->subject_type);
        $this->assertSame((int) $store->id, (int) $row->subject_id,
            'The audit row does not name the store whose identity changed.');

        /*
         * `audit_logs.store_id` IS NULL, AND THAT IS ASSERTED RATHER THAN DESCRIBED.
         *
         * The first draft of the handler's comment claimed the row is "filed under the store the
         * change was made TO". Measured through this route, it is not: `AuditAttribution::
         * storeOfSubject()` reads `$subject->getAttribute('store_id')` and a `Store` row has no such
         * column, so the subject contributes nothing and the actor branch answers null on purpose
         * ("the operator is not a tenant"). The row is therefore attributable BY SUBJECT and NOT by
         * a store filter -- a real limit of this audit basis, pinned here so the next reader meets
         * the fact instead of the claim. Changing it would mean special-casing `Store` inside a
         * shared attribution helper that 18 other call sites read, which is wider than the owner's
         * decision authorises.
         */
        $this->assertNull($row->store_id,
            'audit_logs.store_id is now ' . var_export($row->store_id, true) . ' for a '
            . 'merchant-identity change. If the attribution helper was taught to special-case a '
            . '`Store` subject, that change affects every one of its call sites and this assertion '
            . 'and the handler comment beside it must move with it -- deliberately, not silently.');

        $old = json_decode((string) $row->old_values, true);
        $new = json_decode((string) $row->new_values, true);

        $this->assertIsArray($old, 'old_values is not JSON: ' . var_export($row->old_values, true));
        $this->assertIsArray($new, 'new_values is not JSON: ' . var_export($row->new_values, true));

        $this->assertSame(self::ORIGINAL_MERCHANT_NAME, $old['user_name'] ?? null,
            'The audit row does not record the merchant\'s PREVIOUS name, so the change cannot be '
            . 'reconstructed from it.');
        $this->assertSame($newEmail, $new['user_email'] ?? null,
            'The audit row does not record the new e-mail -- the column the decision calls the '
            . 'account-takeover primitive.');
        $this->assertSame($newEmail, $new['store_email'] ?? null);
        $this->assertSame(self::ATTEMPTED_STORE_NAME, $new['store_name'] ?? null);
        $this->assertArrayHasKey('store_slug', $new,
            'The audit row does not record the storefront slug, which this door rewrites.');
    }

    /** A REFUSAL IS NOT AN IDENTITY CHANGE, so it writes no row. */
    public function test_a_refused_attempt_records_nothing(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->makePlatformAdmin();

        $this->postUpdate($operator, $store, 'p25k04-refused-' . uniqid() . '@example.test');

        $this->assertSame([], $this->auditRowsFor($store),
            'A refused attempt wrote an identity-change audit row, so the log says a change '
            . 'happened that did not.');
    }

    // =============================================================================================
    //  WHAT THE GATE MUST NOT HAVE CHANGED
    // =============================================================================================

    /**
     * THE EXISTING REFUSALS ARE UNCHANGED. `update()` already refused an unresolvable store id and a
     * broken owner link, and those branches answer the SAME 302 as the new gate -- so this case
     * exists to keep the two distinguishable by their reason rather than by their status.
     */
    public function test_the_unresolvable_id_refusal_is_unchanged(): void
    {
        [$merchant, ] = $this->merchantWithStore();
        $operator = $this->grantEditUser($this->makePlatformAdmin());

        $response = $this->actingAs($operator)->from('/stores')->put('/stores/999999', [
            'name' => self::ATTEMPTED_NAME,
            'storename' => self::ATTEMPTED_STORE_NAME,
            'email' => 'p25k04-nobody-' . uniqid() . '@example.test',
        ]);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(__('Permission denied.'), session('error'),
            'The unresolvable-id branch stopped answering, so a 500 or a different message is now '
            . 'possible where this door used to refuse.');
    }

    /**
     * AND THE UNIQUENESS RULE ON THE E-MAIL IS UNCHANGED. It bounds the takeover primitive, and it
     * is reached only after the gate -- so a gate placed in the wrong order would have hidden it.
     */
    public function test_the_email_uniqueness_rule_still_fires_for_a_permitted_operator(): void
    {
        [$victim, ] = $this->merchantWithStore();
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->grantEditUser($this->makePlatformAdmin());

        $userBefore = $this->userRow($merchant);
        $storeBefore = $this->storeRow($store);

        $this->postUpdate($operator, $store, (string) $victim->email);

        $this->assertTheIdentityDidNotMove($merchant, $store, $userBefore, $storeBefore,
            'P2.5-K-04: the e-mail uniqueness rule stopped firing, so a permitted operator could '
            . 'set merchant B\'s address to merchant C\'s existing one and silently re-point a '
            . 'password-recovery flow at the wrong row');
    }
    // =============================================================================================
    //  THE HANDLERS, CALLED DIRECTLY -- the `GAP-307` discipline
    // =============================================================================================

    /**
     * `test_the_premise_the_doors_authorization_is_in_the_handler` above reads the booted router and
     * asserts that these two routes carry no `abort()`ing authorization middleware, so it notices
     * one ARRIVING. THIS case asks the other half of the question: it invokes both handlers with no
     * middleware in the path at all, so the refusal observed can only be the handler's own.
     *
     * That is the `GAP-307` discipline. `PlanController::planDisable` ADMITTED a `Customer` typed
     * `super admin` behind a gate whose HTTP tests were all green, because the middleware answered
     * 403 and the handler never ran -- the route returned 403 whether or not the handler checked
     * anything. Two independent instances on 2026-11-26.
     *
     * AND THE REFUSAL IS KEYED ON SOMETHING THAT DISTINGUISHES IT, WHICH MATTERS MORE HERE THAN
     * USUAL: `edit()`'s own unresolvable-id branch answers `redirect()->back()->with('error',
     * __('Permission denied.'))` -- the SAME status AND the SAME sentence as the gate. So the
     * reason string alone cannot tell the two apart, and this case separates them structurally
     * instead: the merchant and the store both EXIST (asserted from the raw tables first, so the
     * not-found branch cannot fire), and the permitted operator is driven through the identical
     * call and gets a VIEW rather than a redirect. A refusal that came from the missing-row branch
     * would refuse the permitted operator too.
     */
    public function test_the_handlers_themselves_refuse_when_called_directly(): void
    {
        [$merchant, $store] = $this->merchantWithStore();
        $operator = $this->makePlatformAdmin();

        $this->assertSame([], $operator->allPermissions()->pluck('name')->all(),
            'Premise: this operator must hold nothing, or the case is not measuring the permission.');
        $this->assertNotNull(DB::table('users')->where('id', $merchant->id)->first(),
            'Premise: the merchant row must EXIST, or `edit()`\'s unresolvable-id branch answers '
            . 'with the identical 302 and the identical `Permission denied.` sentence and this '
            . 'case cannot tell the two refusals apart.');
        $this->assertNotNull(DB::table('stores')->where('id', $store->id)->first(),
            'Premise: the store row must EXIST, for the same reason, at `update()`.');

        $userBefore = $this->userRow($merchant);
        $storeBefore = $this->storeRow($store);

        $controller = app(\App\Http\Controllers\StoreController::class);
        $because = 'P2.5-K-04, called directly: the handler admitted an operator holding NO '
            . 'permission when invoked without its middleware, so the HTTP cases above are '
            . 'photographing something else -- the `GAP-307` failure mode';

        $this->actingAs($operator);

        /* 1 -- the WRITE door. */
        $written = $controller->update(new \Illuminate\Http\Request([
            'name' => self::ATTEMPTED_NAME,
            'storename' => self::ATTEMPTED_STORE_NAME,
            'email' => 'p25k04-direct-' . $this->uniqueFixtureRef() . '@example.test',
        ]), $store->id);

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $written,
            $because . ' -- `update()` did not answer with a redirect at all.');
        $this->assertSame(__('Permission denied.'), $written->getSession()->get('error'),
            $because . ' -- the refusal did not carry this door\'s own reason.');
        $this->assertTheIdentityDidNotMove($merchant, $store, $userBefore, $storeBefore, $because);
        $this->assertSame(0, DB::table('audit_logs')->count(),
            $because . ' -- a refused attempt wrote an audit row, which records a change that did '
            . 'not happen.');

        /* 2 -- the READ door, which the decision names beside it. */
        $read = $controller->edit($merchant->id);

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $read,
            $because . ' -- `edit()` returned ' . get_debug_type($read) . ' rather than a refusal, '
            . 'so it rendered the identity form for an operator holding nothing.');
        $this->assertSame(__('Permission denied.'), $read->getSession()->get('error'),
            $because . ' -- the refusal did not carry this door\'s own reason.');

        /* 3 -- THE CONTROL, and it is what separates the gate from the missing-row branch: the
           SAME direct call, the SAME existing rows, an operator who holds `Edit User`. */
        $permitted = $this->grantEditUser($this->makePlatformAdmin());
        $this->actingAs($permitted);

        $allowed = $controller->edit($merchant->id);

        $this->assertNotInstanceOf(\Illuminate\Http\RedirectResponse::class, $allowed,
            'Called directly, `edit()` refused an operator HOLDING `Edit User` as well, so the two '
            . 'refusals above are not the gate -- they are the unresolvable-id branch, or a handler '
            . 'that refuses everybody. The owner\'s part (2) is explicit that an operator who '
            . 'cannot manage users cannot run the platform.');
        $this->assertInstanceOf(\Illuminate\View\View::class, $allowed,
            'Called directly, `edit()` answered ' . get_debug_type($allowed) . ' for a permitted '
            . 'operator rather than the identity form.');
    }
}
