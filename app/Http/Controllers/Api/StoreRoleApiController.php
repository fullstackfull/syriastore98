<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\Role;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `ROLE-001` — THE STORE'S ROLES AND WHAT EACH MAY DO, ON A PHONE. READ ONLY, NO PII.
 * =================================================================================================
 *
 * The companion to {@see StoreStaffApiController}. The staff roster says WHO is on the team; this
 * says WHAT each role may do — the authorization model made visible. The merchant web panel has had
 * the `roles` resource since the WorkDo base ({@see \App\Http\Controllers\RoleController::index()}),
 * but the admin app had no way to see a role's permissions, so a merchant looking at a colleague's
 * "Manager" badge on the team screen could not tell what "Manager" actually permits. This door
 * answers that, READ ONLY: creating and editing a role stay on the web, which is the more sensitive
 * surface — a role defines what colleagues may touch — and NOT one to widen from a mobile client.
 *
 * -------------------------------------------------------------------------------------------------
 * ONLY ROLE AND PERMISSION NAMES TRAVEL — THERE IS NO PERSONAL DATA ON THIS SURFACE AT ALL.
 * -------------------------------------------------------------------------------------------------
 *
 * A role is a name, a display name and the set of permission names it grants. None of that is
 * personal data, so the envelope carries no PII by its nature; it is configuration, like a tax rule.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND THE OPERATOR BOUNDARY — THE SAME DISCIPLINE AS THE STAFF DOOR.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **GATE: `Manage Role`, the web twin's own name, plus the tenant-owner pass that EXCLUDES the
 *      platform operator.** As on the staff door, `User::creatorId()` returns `$this->id` for a
 *      `super admin` too, so the owner limb requires `type === 'admin'`; and because the `super admin`
 *      role is seeded with every permission ({@see \App\Models\Utility} `addNewData()`), the
 *      permission limb would ALSO admit the operator — so the operator is refused UP FRONT with
 *      {@see UserPolicy::isOperator()}. The operator's own roles are not a merchant concern and are
 *      never listed here; the `super admin` ROLE is excluded from the result by name as well.
 *   2. **SCOPED BY `created_by = creatorId()`, the web twin's own predicate.** `Role` is in no
 *      `config/tenancy.php` `scoped_models` list and carries no `StoreScope`, so `created_by` — the
 *      tenant root resolved from the principal's OWN row, never request input — is the whole tenancy
 *      control. A merchant reads only the roles their own tenant created.
 *
 * **`custom.auth` IS NOT THE GATE** (a `Customer`/`DeliveryBoy` token passes it; `auth('web')` stays
 * null). READ ONLY. Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, never a 401.
 *
 * @see \App\Http\Controllers\RoleController::index()  the web twin this mirrors
 * @see \App\Http\Controllers\Api\StoreStaffApiController  the roster companion
 */
class StoreRoleApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's `index` action requires. No new name. */
    public const PERMISSION = 'Manage Role';

    /** The operator role, never listed to a merchant. */
    private const OPERATOR_ROLE = 'super admin';

    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';
    private const OUTCOME_NO_STORE = 'no_store';

    /**
     * `GET api/admin/store-roles` — the tenant's roles, each with its permission names.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY. No PII travels.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        if (! $this->permits($principal)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        /*
         * THE WEB TWIN'S OWN PREDICATE: `created_by = creatorId()` is the tenant control (`Role` is
         * unscoped), and the `super admin` role is excluded by name so the operator's role is never
         * shown. `with('permissions')` eager-loads to one query for the whole page.
         */
        $roles = Role::with('permissions')
            ->where('created_by', $principal->creatorId())
            ->where('name', '!=', self::OPERATOR_ROLE)
            ->orderBy('name')
            ->get();

        return $this->success([
            'roles' => $roles->map(fn (Role $r) => $this->projectRole($r))->values()->all(),
            'store_id' => $storeId,
            'locale' => AdminApiStore::locale($request, $principal),
        ], 'store_roles');
    }

    /**
     * `Manage Role`, plus the tenant-owner pass, with the platform operator refused up front — the
     * same discipline {@see StoreStaffApiController::permits()} documents at length (the operator
     * holds every permission by seeding and `creatorId() === id` answers true for a `super admin`,
     * so without this guard both limbs would admit them).
     */
    private function permits(User $principal): bool
    {
        if (UserPolicy::isOperator($principal)) {
            return false;
        }

        $isTenantOwner = strtolower(trim((string) $principal->type)) === 'admin'
            && $principal->creatorId() === $principal->id;

        return $isTenantOwner || $principal->isAbleTo(self::PERMISSION);
    }

    /**
     * One role as it travels: its name, its display name and the permission names it grants. Names
     * only — no personal data exists on this surface.
     *
     * @return array{id: int, name: string, display_name: string, permissions: list<string>, permission_count: int}
     */
    private function projectRole(Role $role): array
    {
        $permissions = $role->permissions->pluck('name')->map(fn ($n) => (string) $n)->values()->all();

        return [
            'id' => (int) $role->id,
            'name' => (string) $role->name,
            'display_name' => (string) ($role->display_name ?? $role->name),
            'permissions' => $permissions,
            'permission_count' => count($permissions),
        ];
    }

    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
