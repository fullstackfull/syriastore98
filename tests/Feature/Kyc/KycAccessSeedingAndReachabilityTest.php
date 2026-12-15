<?php

namespace Tests\Feature\Kyc;

use App\Classes\Menu;
use App\Events\CompanyMenuEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Utility;
use App\Services\Kyc\KycAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Kyc\MakesKycFixtures;
use Tests\TestCase;

/**
 * `KYC-001` / `GAP-379` — A MERCHANT CAN FIND THEIR OWN VERIFICATION SCREEN, AND DELEGATE IT.
 * =================================================================================================
 *
 * `GAP-379` recorded two things keeping `GET verification` (`kyc.index`) out of the merchant's
 * sidebar, and BOTH were about the feature rather than about navigation:
 *
 *   1. `config('kyc.document_kinds')` shipped empty, so every upload was refused and an entry would
 *      advertise a feature nobody could use. Spent: owner decision `J31` (2026-11-30) named four
 *      `individual` and five `company` kinds under the `store_syria` authority.
 *   2. `Manage Store Verification` was created by no seeder, so an entry gated on it was invisible
 *      to everyone — the merchant included — while an ungated one reached `abort(403)` for staff.
 *      Paid by the change this file covers: the ROW is seeded and granted to nobody.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE MENU IS BUILT HERE RATHER THAN A PAGE REQUESTED
 * -------------------------------------------------------------------------------------------------
 *
 * The question is *which principals get the entry*, and a rendered page answers it only for whoever
 * the request happened to be. `getMenu()`'s own branch sends `type === 'super admin'` to a different
 * event entirely, so firing `CompanyMenuEvent` against a `Menu` built for a named principal is the
 * narrowest instrument that can ask the question once per principal. It also keeps CLAUDE.md's rule
 * in view: a status-code assertion over a sidebar photographs the screen, not the entry.
 *
 * AND THE REFUSALS ARE KEYED ON THE ENTRY'S ABSENCE *PLUS* THE PRESENCE OF A CONTROL ENTRY, because
 * an empty menu and a menu missing one item are the same assertion otherwise — a listener that threw,
 * a module gate that refused everything, or a principal with no store would all read as "correctly
 * hidden". The control is `mobilescreensetting`, and the choice is load-bearing rather than arbitrary:
 * the first draft used `settings`, which carries `'permission' => 'Manage Setting'`, and BOTH negative
 * cases failed on the premise — staff with no role and a merchant with no role hold no Laratrust
 * permission at all under `RefreshDatabase`, so the control was absent for the same reason the subject
 * was and proved nothing in either direction. `mobilescreensetting` is the same module (`Base`) with an
 * EMPTY permission, so it clears both gates for every principal, which is what a premise has to do.
 */
class KycAccessSeedingAndReachabilityTest extends TestCase
{
    use MakesKycFixtures;
    use RefreshDatabase;

    /** The entry under test, and the neighbour that proves the menu was really built. */
    private const ENTRY = 'storeverification';

    private const CONTROL_ENTRY = 'mobilescreensetting';

    /**
     * Build the merchant sidebar registry for one principal.
     *
     * @return array<string, array<string, mixed>>  name => entry
     */
    private function merchantMenuFor(?User $user): array
    {
        if ($user === null) {
            Auth::guard('web')->logout();
        } else {
            $this->actingAs($user);
        }

        $menu = new Menu($user);
        event(new CompanyMenuEvent($menu));

        $registry = [];

        foreach ($menu->menu as $entry) {
            if (! empty($entry['name'])) {
                $registry[$entry['name']] = $entry;
            }
        }

        return $registry;
    }

    // ---------------------------------------------------------------------------------------------
    // the premise this whole file rests on
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_owner_named_document_kinds_so_the_merchant_journey_is_not_inert(): void
    {
        $kinds = config('kyc.document_kinds');

        $this->assertNotEmpty(
            $kinds['individual']['store_syria'] ?? [],
            'GAP-379\'s first blocker was that every upload was refused for want of a kind list. '
            . 'If this is empty again the navigation entry advertises a feature nobody can use and '
            . 'should come out with it'
        );
        $this->assertNotEmpty($kinds['company']['store_syria'] ?? []);

        /*
         * THE OTHER FOUR CELLS STAY EMPTY, and this case says so rather than leaving a reader to
         * infer that `J31` was answered in full. `KycDocumentKindsDecisionTest` owns that property;
         * this restates only the half this file's reasoning depends on, so a lane that fills one of
         * them cannot read "the journey is live" here as permission.
         */
        $this->assertSame([], $kinds['individual']['payment_provider'] ?? ['not-empty']);
        $this->assertSame([], $kinds['company']['government_licence'] ?? ['not-empty']);
    }

    // ---------------------------------------------------------------------------------------------
    // the permission row
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_staff_permission_is_seeded_as_a_row_and_granted_to_no_role(): void
    {
        $this->assertNull(
            Permission::query()->where('name', KycAccess::PERMISSION)->first(),
            'premise: nothing has created the row before the seeder runs, so the assertion below '
            . 'measures the seeder rather than the fixture'
        );

        /*
         * THE SHARED GLOBAL `admin` ROLE HAS TO EXIST OR THE SECOND HALF OF THIS CASE IS VACUOUS,
         * AND A MUTATION PROVED IT. `addNewData()`'s granting loop is
         * `if ($companyRole && ! $companyRole->hasPermission($op))` with
         * `$companyRole = Role::where('name','LIKE','admin')->first()` — null under
         * `RefreshDatabase`, which has no seeder. So the mutation that moves this name into
         * `$companyNewPermission` — the one change that would really hand every merchant a grant
         * over identity papers — SURVIVED the first version of this test: nothing was granted
         * because there was nothing to grant to. The role is created here so the dangerous path is
         * live and the assertion below bites.
         *
         * `store_id => null` IS THE REAL SHAPE, not a convenience. `PermissionTableSeeder` creates
         * this role with a null `store_id` and `RegisteredUserController` attaches EVERY
         * self-registered merchant to that one row, which is why a grant here would not be "one
         * role" but every merchant on the platform at once.
         */
        $companyRole = Role::forceCreate([
            'name' => 'admin',
            'display_name' => 'Company',
            'guard_name' => 'web',
            'created_by' => 1,
            'store_id' => null,
        ]);

        Utility::addNewData();

        $permission = Permission::query()->where('name', KycAccess::PERMISSION)->first();

        $this->assertNotNull(
            $permission,
            KycAccess::PERMISSION . ' is created by no seeder, so KycAccess\'s staff limb is a '
            . 'permanent refusal and a merchant can never delegate their own verification'
        );

        /*
         * GRANTED TO NOBODY. This is the half that makes seeding safe, and it is asserted rather
         * than described: `$arrPermissions` creates rows, `$companyNewPermission` and
         * `$superadminNewPermission` grant them, and this name is deliberately in the first list
         * only. Moving it into either of the other two would hand every merchant — and every holder
         * of the shared global `admin` role — a grant over identity papers that nobody asked for.
         */
        $holders = Role::query()
            ->get()
            ->filter(fn (Role $role): bool => $role->hasPermission(KycAccess::PERMISSION))
            ->map(fn (Role $role): string => (string) $role->name)
            ->values()
            ->all();

        $this->assertSame([], $holders,
            'a role now carries ' . KycAccess::PERMISSION . '. Seeding the ROW is what makes the '
            . 'name grantable; granting it is the merchant\'s decision, not the seeder\'s');

        /*
         * PREMISE FOR THE ASSERTION ABOVE: the granting loop really ran against this role. Without
         * this, a seeder that stopped granting ANYTHING would satisfy the empty-set assertion.
         */
        $this->assertTrue($companyRole->fresh()->hasPermission('Manage Store Setting'),
            'premise: addNewData() did not grant the shared `admin` role its ordinary permissions, '
            . 'so the empty holder set above says nothing about this one name');
    }

    #[Test]
    public function test_seeding_is_idempotent_so_the_login_path_cannot_duplicate_the_row(): void
    {
        /*
         * `addNewData()` runs on EVERY login (`AuthenticatedSessionController::store()`), so a
         * non-idempotent entry is a row per sign-in rather than a one-off.
         */
        Utility::addNewData();
        Utility::addNewData();

        $this->assertSame(
            1,
            Permission::query()->where('name', KycAccess::PERMISSION)->count(),
            'the permission row is duplicated on a second run, and addNewData() runs on every login'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // reachability, principal by principal
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_merchant_who_owns_the_store_gets_the_entry(): void
    {
        [$merchant] = $this->kycMerchantWithStore();

        $menu = $this->merchantMenuFor($merchant);

        $this->assertArrayHasKey(self::ENTRY, $menu,
            'the merchant has no way to reach their own verification screen — GAP-379');
        $this->assertSame('kyc.index', $menu[self::ENTRY]['route']);
        $this->assertSame(__('Verification'), $menu[self::ENTRY]['title']);
        $this->assertNull($menu[self::ENTRY]['parent'], 'a child entry renders no icon at all');
    }

    #[Test]
    public function test_staff_without_the_permission_do_not_get_the_entry(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $staff = $this->kycStaff($merchant, $store);

        $menu = $this->merchantMenuFor($staff);

        $this->assertArrayHasKey(self::CONTROL_ENTRY, $menu,
            'premise: the menu really was built for this principal, so the absence below is the '
            . 'entry being hidden and not the listener failing');
        $this->assertArrayNotHasKey(self::ENTRY, $menu,
            'staff with no verification permission are shown a link that answers abort(403)');
    }

    #[Test]
    public function test_staff_holding_the_permission_for_their_own_store_get_the_entry(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $staff = $this->kycStaff($merchant, $store);
        $this->grantKycPermission($staff, KycAccess::PERMISSION, (int) $store->id);

        $menu = $this->merchantMenuFor($staff->fresh());

        $this->assertArrayHasKey(self::ENTRY, $menu,
            'the delegation the seeded permission exists for does not reach the sidebar');
    }

    #[Test]
    public function test_a_user_who_owns_no_store_does_not_get_the_entry(): void
    {
        /*
         * A `type`-`admin` row with no store at all. `ownStore()` answers null for them, and the
         * handler would `abort(403)` on exactly that branch, so the entry must not appear. This is
         * a real product state: a merchant exists before their first store does.
         */
        $storeless = User::create([
            'name' => 'Storeless Merchant',
            'email' => 'kyc-storeless-' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => bcrypt('secret-' . bin2hex(random_bytes(4))),
            'type' => 'admin',
            'language' => 'en',
            'created_by' => 1,
        ]);

        $menu = $this->merchantMenuFor($storeless);

        $this->assertArrayHasKey(self::CONTROL_ENTRY, $menu, 'premise: the menu was built');
        $this->assertArrayNotHasKey(self::ENTRY, $menu);
    }

    #[Test]
    public function test_the_entry_is_not_offered_to_staff_of_another_merchant(): void
    {
        [$merchantA, $storeA] = $this->kycMerchantWithStore();
        [$merchantB, $storeB] = $this->kycMerchantWithStore();

        /*
         * Store B's employee, granted the permission for store B, asked about their OWN menu. The
         * entry is legitimate for them — what must not happen is store A's papers becoming
         * reachable, and that is `KycAccessGateTest`'s property, driven on the gate itself. This
         * case pins the half the sidebar can get wrong: the entry resolves to no store id of its
         * own, so it cannot carry one principal's store into another's screen.
         */
        $staffB = $this->kycStaff($merchantB, $storeB);
        $this->grantKycPermission($staffB, KycAccess::PERMISSION, (int) $storeB->id);

        $menu = $this->merchantMenuFor($staffB->fresh());

        $this->assertArrayHasKey(self::ENTRY, $menu);
        $this->assertSame('kyc.index', $menu[self::ENTRY]['route'],
            'the entry must name the route and let the handler resolve the store from the '
            . 'principal; a store id in the href would be a request-supplied tenant predicate');

        $this->assertFalse(
            KycAccess::permitsOwnDocuments($staffB->fresh(), (int) $storeA->id),
            'premise: the gate still refuses the other merchant\'s store, so the entry above is '
            . 'reachability and not access'
        );
        $this->assertNotSame((int) $merchantA->id, (int) $staffB->id);
    }

    // ---------------------------------------------------------------------------------------------
    // placement
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_entry_is_placed_in_a_zone_rather_than_falling_into_more(): void
    {
        $zones = config('merchant-navigation.zones');

        $placed = null;

        foreach ($zones as $name => $definition) {
            if (in_array(self::ENTRY, $definition['items'] ?? [], true)) {
                $placed = $name;
            }
        }

        $this->assertSame('administration', $placed,
            self::ENTRY . ' is named by no zone, so it is drawn under "More" below Administration, '
            . 'away from Subscription and Plan — the standing it belongs with');
    }
}
