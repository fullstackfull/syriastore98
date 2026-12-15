<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Store;
use App\Policies\UserPolicy;

/**
 * `SUPPORT-001` — WHICH STORES' TICKETS THE ACTING PRINCIPAL MAY SEE, FOR THE DESK'S THREE SCREENS.
 * =================================================================================================
 *
 * EXTRACTED FROM `SupportTicketController` VERBATIM on 2026-12-06, when the support QUEUE screen
 * became a third caller. Both methods came with their docblocks, including the measured account of
 * the cross-tenant reads that existed before the predicate did; only the visibility widened,
 * `private` to `protected`, which a trait needs. No answer changed.
 *
 * WHY A SECOND TRAIT RATHER THAN ADDING THESE TO {@see ResolvesActingTenantRoot}. That trait's own
 * header states, as a decision, that `actingTenantStoreIds()` and `confineToTenant()` *"stay
 * [in the controller], because they are about STORES, which the ticket screen needs because a
 * ticket carries `store_id` and the team screen does not"*. That reasoning still holds: a support
 * TEAM is keyed on the tenant root precisely because `support_tickets.store_id` is nullable, so the
 * team screen must carry no store predicate, and putting these two methods on the trait it uses
 * would offer it one. The queue screen needs both questions, so it uses both traits — which is the
 * arrangement that leaves each claim true instead of editing one into a half-truth.
 *
 * THE ALTERNATIVE WAS A SECOND COPY, which is this repository's most-repeated lesson in the
 * opposite direction: *"a second copy of a rule is the copy nobody updates."* A copy of
 * `actingTenantStoreIds()` would have been a second place for the P1-SEC-67b condition to be right
 * today and wrong after the next change to it.
 */
trait ConfinesSupportTicketsToTenant
{
    /**
     * THE STORE IDS THIS PRINCIPAL MAY ACT WITHIN -- `null` for the operator's deliberate bypass,
     * and an EMPTY ARRAY meaning REFUSE.
     *
     * WHY THIS EXISTS, AND IT CORRECTS A CLAIM OF MINE. Both `SupportTicketController` and
     * `TicketStatusChangeAudienceTest` stated that these doors are tenant-safe because
     * `SupportTicket` is in `config/tenancy.php`'s `scoped_models` and registers `StoreScope`. That
     * holds only FOR A PRINCIPAL THAT RESOLVES A TENANT. Independent review challenged it and
     * execution settled it against me: `StoreScope` adds NO predicate on two paths --
     * `MODE_SUPER_ADMIN` (deliberate) and `MODE_UNRESOLVED`, which falls to
     * `applyNullTenantPolicy()` and `null_tenant => 'open'`, which adds nothing. That second one is
     * precisely CLAUDE.md's standing warning: never let the scope be the only tenant check.
     *
     * A `web` principal resolves no tenant when `getCurrentStore()` answers null -- an empty
     * `current_store` AND no store of their own. `UserController` copies the creator's
     * `current_store` onto a new sub-user and the operator's own column is normally empty, so an
     * operator-created staff row starts in exactly that state. Measured before this fix, as a staff
     * member of tenant A against tenant B: the status writer answered `{"status":"success"}` and
     * changed B's row, `edit()` returned 200 with B's ticket TITLE and BODY in the page, and
     * `destroy()` removed B's row.
     *
     * THE TENANT IS DERIVED FROM THE PRINCIPAL'S ROOT, NOT FROM `current_store`, which is what makes
     * this a confinement rather than a lockout: a staff member with an empty column whose tenant
     * does own stores still works normally. `creatorId()` is the user's own id for `admin` and
     * `created_by` for everyone else, and the root must be a type-`admin` merchant -- the P1-SEC-67b
     * rule, because every merchant has `created_by = 1` and a merchant who demotes their own `type`
     * would otherwise resolve the OPERATOR as their root and inherit the operator's stores.
     *
     * IT IS DELIBERATELY NOT `->where('store_id', getCurrentStore())`. That helper returns the
     * hardcoded `1` for the operator, so it would silently confine the platform operator to store 1
     * -- the exact failure `StoreScope`'s operator bypass was written to avoid.
     *
     * `D-P6-14`, whether the status writer should have a permission gate at all, is UNCHANGED and
     * still the owner's. This closes a tenancy hole and decides no audience.
     *
     * @return array<int, int>|null
     */
    protected function actingTenantStoreIds(): ?array
    {
        $user = auth('web')->user();

        /*
         * UNREACHABLE BY CONSTRUCTION ON THESE ROUTES, AND NO TEST COVERS IT -- said here because a
         * mutation flipping this to `return null` (fail open) SURVIVED, and the honest reading of
         * that is "dead defensive code", not "tested". Every route on this controller carries `auth`
         * (`routes/web.php` group), so an anonymous request never arrives, and `CustomAuth` logs a
         * `Customer` into the `customers` guard rather than `web`. The branch is kept because it
         * costs nothing and because `auth('web')->user()` is typed `?Authenticatable`, not `?User`.
         */
        if (! $user instanceof \App\Models\User) {
            return [];
        }

        if (UserPolicy::isOperator($user)) {
            return null;
        }

        $root = $this->actingTenantRoot();

        if ($root === null) {
            return [];
        }

        return Store::withoutGlobalScopes()
            ->where('created_by', $root->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Narrow a ticket query to the acting principal's tenant. Callers refuse on an empty set. */
    protected function confineToTenant($query, ?array $storeIds)
    {
        return $storeIds === null ? $query : $query->whereIn('store_id', $storeIds);
    }
}
