<?php

namespace Tests\Feature\Lynomia;

use App\Models\User;
use App\Models\userActiveModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;
use Workdo\LynomiaChat\app\Models\LynomiaStoreLink;

/**
 * P1-SEC-64b C-02 — `EnsureStoreOwnsLink` HELD THE LAST UNLISTED COPY OF THE `stores.created_by =
 * creatorId()` PREDICATE.
 * =================================================================================================
 *
 * The middleware authorises the STORE before it looks a link up, which is right and is the repair
 * its own docblock records — an earlier version authorised only the LINK and left the
 * foreign-store-with-no-link-yet case open, proven by provisioning a workspace onto another
 * tenant's store id. What the repair carried over unexamined is the identity it compares against:
 *
 *     $ownerId = (int) $user->creatorId();
 *     if (! $store || (int) $store->created_by !== $ownerId) { refuse }
 *
 * `User::creatorId()` answers `created_by` for any row whose `type` is not `admin`/`super admin`,
 * and every merchant's `created_by` is the platform operator. The product lets a merchant change
 * their own `type` to a role name they created — CLAUDE.md §1 records it as a supported action
 * whose prohibition the owner has reserved — so a self-demoted merchant's `$ownerId` becomes the
 * OPERATOR's id, and the store check then passes for **any store the operator created**. The link
 * lookup is handed the same id, so `LynomiaStoreLink::forOwnedStore($storeId, 1)` resolves the
 * platform's own connection.
 *
 * **THIS IS LATENT AND THE REASON IS WORTH STATING, BECAUSE IT IS NOT THE REASON THE WORK QUEUE
 * GAVE.** The queue called it *"shielded in a default install because `PlanModuleCheck:LynomiaChat`
 * resolves the operator's `user_active_modules` rows, which the seed leaves empty"* — true, and
 * data-dependent, i.e. a shield that an operator enabling the module for themselves removes. The
 * harder precondition is the POINTER: `StoreController::changeStore()` refuses a demoted row (it
 * uses `merchantTenantRoot()`, P1-SEC-67b), and before the demotion the merchant does not own the
 * operator's store either, so `current_store` has to arrive there out of band — the stale and
 * contaminated pointers P1-SEC-66 records. So: closed for legacy and out-of-band rows rather than
 * against a live product path, exactly like `RolePolicy::tenantOwner()`'s storeless limb, and
 * closed anyway because "unusual" is not "impossible" and because leaving one unlisted copy of a
 * predicate the rest of the application has standardised is how the class comes back.
 *
 * **WHAT THE NARROWING MUST NOT COST, and both halves are controls below.** `merchantTenantRoot()`
 * answers null for the operator too — their own row is `super admin`, not `admin` — so a bare
 * substitution would lock the platform out of its own Lynomia connection. The middleware therefore
 * falls back to the operator's own id when `isOperator()` is true, which is the SAME NUMBER
 * `creatorId()` already gave them: the operator's behaviour is byte-identical, and a merchant's
 * and their staff's are too.
 */
class LynomiaDemotedMerchantStoreOwnershipTest extends SecurityTestCase
{
    use RefreshDatabase;
    use InteractsWithLynomia;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `SecurityTestCase::setUp()` has already run `satisfyUpdaterGate()` -- which this file
         * needs, because CLAUDE.md §1 records that `XSS::handle()`'s updater gate fires for
         * `type == 'super admin'` ONLY and, under `RefreshDatabase`, redirects the OPERATOR to
         * `LaravelUpdater::welcome` before any route in this module is reached. Without it the
         * operator control below reads *"locked out of their own store"* against correct code:
         * measured, and it is why every other operator case in this directory calls its controller
         * directly instead of driving HTTP.
         *
         * AND THAT HELPER POISONS THE MODULE MEMO, WHICH IS THE OTHER HALF CLAUDE.md §1 NAMES AND
         * THE ONE THAT COST THE MOST TIME HERE. `satisfyUpdaterGate()` reads
         * `ModuleFacade::allModules()`, and `Module::find()` is `Cache::rememberForever`, so the
         * module list is memoised EMPTY before `bootLynomiaHarness()` writes the
         * `add_on_managers` row -- and `PlanModuleCheck` then refuses every merchant with
         * `__('Permission denied ')`, a message that names the PERMISSION gate while the MODULE
         * gate is what answered. Two controls read red against correct code until the memo was
         * dropped. The flush goes AFTER the row is written and after the gate has done its
         * bookkeeping, so the next read re-queries with the row present.
         */
        $this->bootLynomiaHarness();

        Cache::flush();

        $this->fakeLynomia();
    }

    // ------------------------------------------------------------------ the finding

    public function test_a_demoted_merchant_cannot_provision_the_operators_store(): void
    {
        [$operator, $operatorStore, $merchant] = $this->operatorStoreAndADemotedMerchantPointedAtIt();

        $this->assertSame((int) $operator->id, (int) User::find($merchant->id)->creatorId(),
            'PREMISE: the demotion must have moved the merchant\'s root onto the operator. Without '
            . 'that this case is an ordinary foreign-store refusal, which '
            . 'LynomiaCommerceActivationTest::test_a_merchant_cannot_connect_commerce_for_another_'
            . 'tenants_store already covers.');
        $this->assertSame((int) $operatorStore->id, (int) User::find($merchant->id)->current_store,
            'PREMISE: and the pointer must name the operator\'s store, or the middleware refuses on '
            . 'the store limb for the ordinary reason.');

        $response = $this->actingAs(User::find($merchant->id))->post('/lynomia/connect/provision');

        // THE ROW FIRST AND THE STATUS SECOND. A 302 here is also what a successful provision
        // returns, and CLAUDE.md §1 records that a 302 from a gate and a 302 from a handler are the
        // same status and opposite facts -- so the assertion that names the harm fails first.
        $this->assertNull(LynomiaStoreLink::withoutGlobalScopes()->where('store_id', $operatorStore->id)->first(),
            'A MERCHANT WHO DEMOTED THEIR OWN `type` PROVISIONED A LYNOMIA WORKSPACE ONTO THE '
            . 'PLATFORM OPERATOR\'S STORE. `EnsureStoreOwnsLink` compared `Store.created_by` with '
            . '`creatorId()`, and the demotion moved that answer onto the operator -- whose own '
            . 'stores carry exactly that id. `lynomia_store_links.store_id` is UNIQUE, so the row '
            . 'also makes the operator permanently unable to connect that store themselves.');

        $response->assertSessionHas('error', __('You do not have access to this store.'));
    }

    /**
     * AND THE READ SIDE WITH IT. `forOwnedStore($storeId, $ownerId)` is handed the same moved
     * identity, so a demoted merchant reached the platform's OWN existing connection — a different
     * exposure from the write above, because here the link already exists.
     */
    public function test_a_demoted_merchant_cannot_open_the_operators_existing_workspace(): void
    {
        [$operator, $operatorStore, $merchant] = $this->operatorStoreAndADemotedMerchantPointedAtIt();

        $link = LynomiaStoreLink::create([
            'store_id' => $operatorStore->id,
            'owner_user_id' => $operator->id,
            'state' => 'active',
            'link_mode' => 'provisioned',
            'lynomia_account_id' => 7001,
        ]);

        $this->assertNotNull($link->fresh(), 'premise: the operator holds a live link for their own store.');

        $response = $this->actingAs(User::find($merchant->id))->get('/lynomia/open');

        $location = (string) $response->headers->get('Location');

        // THE HARM FIRST. A refusal and a success are BOTH 302 here, and the success target is the
        // one that matters: measured before the fix, this answered
        // `https://lynomia.test/app/login?email=…&sso_auth_token=…` -- a single sign-on grant into
        // the PLATFORM OPERATOR's own workspace, handed to a merchant who had demoted their own
        // `type`. That is a credential, not a listing, and it is why the work queue's LOW grading
        // for this row is corrected rather than inherited.
        $this->assertStringNotContainsString('sso_auth_token', $location,
            'A DEMOTED MERCHANT WAS ISSUED AN SSO TOKEN INTO THE PLATFORM OPERATOR\'S LYNOMIA '
            . 'WORKSPACE. `EnsureStoreOwnsLink` authorised the store from `Store.created_by` '
            . 'against `creatorId()`, which the demotion moved onto the operator, and then handed '
            . 'the same id to `LynomiaStoreLink::forOwnedStore()` -- so the platform\'s own link '
            . 'resolved and `openWorkspace()` signed the caller in.');
        $this->assertStringNotContainsString(self::FAKE_BASE, $location,
            'and the redirect must not reach the Lynomia installation at all.');

        $response->assertSessionHas('error', __('You do not have access to this store.'));
    }

    // ------------------------------------------------------------------ the controls

    /**
     * AN UNDEMOTED MERCHANT STILL PROVISIONS THEIR OWN STORE. Narrowing a tenant predicate is how a
     * lockout ships, so the ordinary path is asserted beside the refusal.
     */
    public function test_the_control_an_undemoted_merchant_still_provisions_their_own_store(): void
    {
        [$owner, $store] = $this->entitledTenant();

        $response = $this->actingAs(User::find($owner->id))->post('/lynomia/connect/provision');

        $response->assertSessionMissing('error');
        $this->assertNotNull(LynomiaStoreLink::withoutGlobalScopes()->where('store_id', $store->id)->first(),
            'An ordinary merchant was refused their own store. `merchantTenantRoot()` answers a '
            . 'type-`admin` row\'s own id, which is what `creatorId()` answered too, so this path '
            . 'must be unchanged.');
    }

    /**
     * AND SO DOES A MERCHANT'S STAFF, which is the delegation the middleware's docblock names as
     * intended: `creatorId()` resolves staff to their owning admin, and `merchantTenantRoot()`
     * answers the same id for exactly the same reason.
     */
    public function test_the_control_a_merchants_staff_still_reach_the_merchants_store(): void
    {
        [$owner, $store] = $this->entitledTenant();
        $staff = $this->staffOf(User::find($owner->id));
        // The staff member's own role carries no permission (that is staffOf()'s shape), so this
        // grant is the first for that pair and does not collide.
        $this->grantLynomiaPermission($staff, ['Manage Lynomia Chat']);

        $response = $this->actingAs(User::find($staff->id))->post('/lynomia/connect/provision');

        $response->assertSessionMissing('error');
        $this->assertNotNull(LynomiaStoreLink::withoutGlobalScopes()->where('store_id', $store->id)->first(),
            'A merchant\'s own staff were refused the merchant\'s store. That delegation is the '
            . 'middleware\'s stated design and the narrowing must preserve it.');
    }

    /**
     * THE OPERATOR KEEPS THEIR OWN CONNECTION, and this is the control the fix exists around rather
     * than merely alongside: `merchantTenantRoot()` answers NULL for a `super admin`, so a bare
     * substitution would have locked the platform out of its own store. The fallback answers the
     * operator's own id — the same number `creatorId()` gave them — so nothing about their path
     * moves.
     */
    public function test_the_control_the_operator_still_provisions_their_own_store(): void
    {
        $operator = $this->operator();
        $operatorStore = $this->storeFor($operator);
        // `entitle()` grants the module AND all eight permissions; calling
        // grantLynomiaPermission() after it inserts the same (permission, role) pair twice and
        // dies on the unique index -- measured.
        $this->entitle($operator);

        $response = $this->actingAs(User::find($operator->id))->post('/lynomia/connect/provision');

        $response->assertSessionMissing('error');
        $this->assertNotNull(LynomiaStoreLink::withoutGlobalScopes()->where('store_id', $operatorStore->id)->first(),
            'THE PLATFORM OPERATOR WAS LOCKED OUT OF THEIR OWN STORE. `merchantTenantRoot()` is '
            . 'null for a `super admin` row, so this is the case a bare substitution breaks.');
    }

    /**
     * THE COST, MEASURED RATHER THAN CLAIMED AWAY.
     *
     * The middleware's docblock originally said the narrowing changed *"only the answer for a
     * principal with no merchant tenant at all"*. It changes one more: THE STAFF OF A SELF-DEMOTED
     * MERCHANT lose this module for their own employer's store. Their `created_by` still names the
     * employer, so `creatorId()` matched `Store.created_by` and they passed; `merchantTenantRoot()`
     * answers null because the employer's row is no longer type `admin`.
     *
     * Reported by the independent tenancy review OF THE FIX, not by a test, which is exactly why it
     * is pinned here: a cost nothing measures is a cost the next reader rediscovers as a bug
     * report. It is accepted (the same fork P1-SEC-67c subsection i records for
     * `getAdminAllSetting()`, fail-closed), and this case exists so that accepting it is a
     * decision somebody made rather than a silence. If a later change restores the access, this
     * case goes RED and says so — which is the right outcome and not a regression.
     */
    public function test_the_cost_staff_of_a_self_demoted_merchant_are_refused(): void
    {
        [$owner, $store] = $this->entitledTenant();
        $staff = $this->staffOf(User::find($owner->id));
        $this->grantLynomiaPermission($staff, ['Manage Lynomia Chat']);

        // The employer demotes themselves. Nothing about the staff row moves.
        $employer = User::find($owner->id);
        $employer->type = 'Shop Manager';
        $employer->save();
        (new User)->flushCache();

        $actor = User::find($staff->id);

        $this->assertSame((int) $employer->getKey(), (int) $actor->creatorId(),
            'PREMISE: the staff member must still resolve to the employer under the OLD rule, or '
            . 'this measures something other than the narrowing.');
        $this->assertSame((int) $employer->getKey(), (int) $store->created_by,
            'PREMISE: and the store must genuinely be the employer\'s, so the refusal is the new '
            . 'limb and not an ordinary foreign store.');

        $response = $this->actingAs($actor)->post('/lynomia/connect/provision');

        $response->assertSessionHas('error', __('You do not have access to this store.'));
        $this->assertNull(LynomiaStoreLink::withoutGlobalScopes()->where('store_id', $store->id)->first(),
            'THE ACCEPTED COST IS NO LONGER WHAT THIS TEST RECORDS. Staff of a self-demoted '
            . 'merchant reached the store again. That is not a security regression on its own, but '
            . 'the middleware\'s docblock, P1-SEC-67c subsection i and this case all describe the '
            . 'refusal as the behaviour -- so whichever changed must be re-measured, not patched.');
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * The operator with a store of their own, and a merchant who has demoted themselves and whose
     * `current_store` names it.
     *
     * The POINTER IS WRITTEN DIRECTLY, and that is the honest shape rather than a shortcut:
     * `StoreController::changeStore()` refuses a demoted row, so the product does not put it there
     * — this reproduces the stale and contaminated `current_store` values P1-SEC-66 records, which
     * is the population the finding applies to. A test that drove `changeStore()` would measure
     * that handler's already-closed gate instead of this middleware's.
     *
     * The OPERATOR IS ENTITLED TOO, because `PlanModuleCheck` resolves the module list of the
     * tenant OWNER — which, for a demoted merchant, is the operator. Without it the request never
     * reaches `EnsureStoreOwnsLink` and the case is a false green behind the module gate: CLAUDE.md
     * §1 records that shape, and this project has met it twice.
     *
     * @return array{0: User, 1: \App\Models\Store, 2: User}
     */
    private function operatorStoreAndADemotedMerchantPointedAtIt(): array
    {
        $operator = $this->operator();
        $operatorStore = $this->storeFor($operator);

        $merchant = $this->merchant(['created_by' => $operator->id]);
        $this->storeFor($merchant);
        $this->entitle($merchant);

        // The owner's entitlement, resolved through creatorId() once the merchant is demoted.
        userActiveModule::updateOrCreate(['user_id' => $operator->id, 'module' => 'LynomiaChat'], []);

        $demoted = User::find($merchant->id);
        $demoted->type = 'Shop Manager';
        $demoted->current_store = $operatorStore->id;
        $demoted->save();
        (new User)->flushCache();

        return [$operator, $operatorStore, User::find($merchant->id)];
    }
}
