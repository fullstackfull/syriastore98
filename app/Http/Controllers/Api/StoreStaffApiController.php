<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `STAFF-001` — THE MERCHANT'S OWN TEAM, ON A PHONE. READ ONLY, NO PII ON THE WIRE.
 * =================================================================================================
 *
 * The merchant web panel has had staff management since the WorkDo base (`users` resource,
 * {@see \App\Http\Controllers\UserController::index()}): a roster of the colleagues a merchant has
 * invited, each with the role that decides what they may do. The admin API had NO door for it and
 * the admin app NO screen, so a merchant away from a browser could not even see who was on their
 * team or what each could touch. This is that door — the READ half only; inviting, editing and
 * enabling a login stay on the web, which is the more sensitive surface and the one this door
 * deliberately does not reach.
 *
 * -------------------------------------------------------------------------------------------------
 * NO PERSONAL DATA TRAVELS. A COLLEAGUE'S NAME, ROLE AND STATUS — NEVER THEIR EMAIL OR PHONE.
 * -------------------------------------------------------------------------------------------------
 *
 * The web roster shows name, email and role. This door surfaces the NAME (needed to tell one
 * colleague from another and shown on the web roster), the ROLE NAMES (what they may do — the whole
 * point of the roster), the account `type`, and two status flags. It deliberately omits email,
 * phone, password and every other identifier: a merchant managing their team on the phone needs to
 * see WHO is on it and WHAT they can do, not to carry their colleagues' contact details on a mobile
 * client. Changing an address or a password — the operations that actually need the email — stay on
 * the web panel. So the envelope carries no contact PII by the construction of the keys it projects.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY AND AUTHORIZATION — THE MOST DEFECT-PRONE SURFACE IN THIS CODEBASE, SO NAMED LIMB BY LIMB.
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **THE GATE MIRRORS THE WEB, PLUS A TENANT-OWNER PASS THAT EXCLUDES THE PLATFORM OPERATOR.**
 *      The web `index` gates on `isAbleTo('Manage User')`. A tenant OWNER whose seeded `admin` role
 *      predates that permission name would be locked out of their own team, so — like the sibling
 *      report/marketing doors — a tenant-owner limb is added. BUT `User::creatorId()` returns
 *      `$this->id` for BOTH `admin` AND `super admin`, so `creatorId() === id` alone would admit the
 *      PLATFORM OPERATOR through the owner limb (the exact shape `UserPolicy::sameTenant()` was
 *      hardened against — `created_by = 1` is not a tenant). The owner limb therefore ALSO requires
 *      `type === 'admin'`, never `super admin`. The operator is not served here at all; platform
 *      staff live on `OperatorStaffController`, a different surface with a different gate.
 *   2. **THE ROSTER IS SCOPED BY TWO NAMED PREDICATES, NEVER BY A GLOBAL SCOPE.** `User` is in no
 *      `config/tenancy.php` `scoped_models` list, so no global scope adds a `store_id` for anybody
 *      and `null_tenant => 'open'` adds none either — a forgotten predicate would sum the whole
 *      platform's users and present them as this merchant's team. So the query names BOTH
 *      `created_by = $principal->creatorId()` (the tenant root, resolved from the principal's OWN
 *      row, never from request input) AND `current_store = $storeId` (the store resolved by
 *      {@see AdminApiStore::forPrincipal()} among the principal's own stores only). Both are the
 *      web twin's own predicates.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the tokenable
 * class, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * and a non-`User` is refused here before any permission is asked.
 *
 * READ ONLY. Every refusal is HTTP 200 + `status: 0` keyed on `data.outcome`, never a 401 (the
 * shipped app force-clears its session on one).
 *
 * @see \App\Http\Controllers\UserController::index()  the web twin this mirrors
 */
class StoreStaffApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's `index` action requires. No new name. */
    public const PERMISSION = 'Manage User';

    /** A caller who is not an authorised merchant/owner for this store's team. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** A principal (or operator) that resolves to no store of their own. */
    private const OUTCOME_NO_STORE = 'no_store';

    /**
     * `GET api/admin/store-staff` — the colleagues of this store, each with their roles and status.
     *
     *     store_id   optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang       optional; the language the refusal sentences come back in.
     *
     * READ ONLY. No contact PII travels.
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
         * THE WEB TWIN'S OWN TWO PREDICATES. `created_by` is the principal's tenant root (resolved
         * from the principal's own row) and `current_store` is the store resolved above; `User` is
         * unscoped, so these two ARE the tenancy control. `with('roles')` eager-loads to one query
         * for the whole page, as the web roster does.
         */
        $staff = User::with('roles')
            ->where('created_by', $principal->creatorId())
            ->where('current_store', $storeId)
            ->orderBy('name')
            ->get();

        return $this->success([
            'staff' => $staff->map(fn (User $u) => $this->projectStaff($u, $principal))->values()->all(),
            'store_id' => $storeId,
            'locale' => AdminApiStore::locale($request, $principal),
        ], 'store_staff');
    }

    /**
     * The web `index` predicate, plus the tenant-owner pass that EXCLUDES the platform operator.
     *
     * A tenant owner is a type-`admin` row that is its own tenant root (`creatorId() === id`). A
     * `super admin` also answers `creatorId() === id`, which is why the owner limb's `type` check is
     * not optional.
     *
     * THE PLATFORM OPERATOR IS REFUSED UP FRONT, AND THIS IS LOAD-BEARING, NOT BELT-AND-BRACES.
     * The `super admin` role is SEEDED with `Manage User` ({@see \App\Models\Utility} `addNewData()`),
     * so `isAbleTo('Manage User')` is TRUE for the operator — the permission limb alone would admit
     * them. And {@see AdminApiStore::forPrincipal()}'s operator branch resolves an UNSCOPED store set,
     * so an admitted operator naming `?store_id=<any tenant>` would read that tenant's owner-admin row
     * (its `creatorId()` is its own id `1`, the `created_by = 1` anti-pattern CLAUDE.md records). Staff
     * management is tenant-scoped and the operator's own staff live on `OperatorStaffController`, a
     * different surface — so the operator is not served here, by this guard and not merely by intent.
     * An authz review found the first draft, which had only the owner-limb `type` check, admitted the
     * operator through the permission limb; a door test now seeds the operator WITH `Manage User` and
     * a selected store so it fails without this line.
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
     * One colleague as it travels: who they are and what they may do, never how to reach them.
     *
     * @return array{id: int, name: string, type: string, roles: list<string>, login_enabled: bool, is_active: bool, is_self: bool}
     */
    private function projectStaff(User $user, User $principal): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'type' => (string) $user->type,
            'roles' => $user->roles->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
            'login_enabled' => (bool) $user->is_enable_login,
            'is_active' => (bool) $user->is_active,
            // So the app can mark the signed-in colleague's own row rather than offer to act on it.
            'is_self' => (int) $user->id === (int) $principal->id,
        ];
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence — a client must not branch on
     * translated prose. A non-`User` principal is passed as null so no locale is read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
