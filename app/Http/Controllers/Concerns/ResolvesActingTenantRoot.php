<?php

namespace App\Http\Controllers\Concerns;

/**
 * `SUPPORT-001` — WHO IS IN THE ACTING PRINCIPAL'S TENANT, FOR THE SUPPORT DESK'S TWO SCREENS.
 * =================================================================================================
 *
 * EXTRACTED FROM `SupportTicketController` WITHOUT CHANGING ONE OF ITS ANSWERS, for the reason that
 * controller's own docblock gives for having extracted `actingTenantRoot()` out of
 * `actingTenantStoreIds()` in the first place: *"a second copy of a rule is the copy nobody
 * updates."* `SUPPORT-001`'s team screen asks exactly the same two questions the ticket screen
 * asks — which merchant is at the root of this tenant, and which panel users may be given work —
 * and a second copy of the P1-SEC-67b condition is a copy that will be right today and wrong after
 * the next change to it.
 *
 * THE METHODS ARE VERBATIM. Their docblocks came with them, including the measured notes about why
 * the root must be a type-`admin` row, why a suspended or unpermissioned colleague is deliberately
 * NOT filtered out, and why `withoutGlobalScopes()` is written on a model that carries no scope.
 * Only the visibility widened, `private` to `protected`, which a trait needs.
 *
 * WHAT IS **NOT** HERE: `actingTenantStoreIds()` and `confineToTenant()`. They answer about STORES,
 * which the ticket screen needs because a ticket carries `store_id` and the team screen does not —
 * teams are keyed on the tenant ROOT precisely because `support_tickets.store_id` is nullable and
 * null-store rows exist (the team migration's header has the full argument). Moving them here would
 * put a store predicate in front of a screen that must not have one.
 *
 * SO WHERE THEY LIVE NOW: {@see ConfinesSupportTicketsToTenant}, a SECOND trait, created 2026-12-06
 * when the support queue screen became a third caller of them. The queue needs both questions and
 * uses both traits, which keeps the decision above intact rather than editing it into a
 * half-truth — and keeps the ticket desk off a second copy of the P1-SEC-67b condition.
 */
trait ResolvesActingTenantRoot
{
    /**
     * THE TYPE-`admin` MERCHANT AT THE ROOT OF THE ACTING PRINCIPAL'S TENANT, or null.
     *
     * EXTRACTED FROM {@see actingTenantStoreIds()} WITHOUT CHANGING ONE OF ITS ANSWERS, and the
     * reason to extract rather than restate is this repository's most-repeated lesson: a second copy
     * of a rule is the copy nobody updates. `SUPPORT-001`'s assignment door needs the ROOT itself
     * (to ask which users belong to this tenant) where the three older doors need its STORES, and
     * the P1-SEC-67b condition below is the load-bearing half for both.
     *
     * WHY THE ROOT MUST BE TYPE `admin`. Every merchant has `created_by = 1`, and a merchant can
     * demote their own `type` through the product -- which drops `creatorId()` to 1 and used to make
     * `sameTenant()` true against EVERY merchant (`docs/security/P0-USER-DELETION-CASCADE.md` §7).
     * So `created_by = 1` is not a tenant, and a root that is not a type-`admin` row resolves
     * nothing rather than resolving the operator.
     *
     * THE OPERATOR BRANCH STAYS IN THE CALLER, deliberately: `actingTenantStoreIds()` answers `null`
     * for the operator BEFORE asking for a root, because `null` there means "add no predicate" and
     * the operator has no tenant root to find. Moving that branch in here would make this method
     * answer a question it is not asked.
     */
    protected function actingTenantRoot(): ?\App\Models\User
    {
        $user = auth('web')->user();

        if (! $user instanceof \App\Models\User) {
            return null;
        }

        $root = $user->creatorId();

        if (empty($root)) {
            return null;
        }

        $rootUser = \App\Models\User::withoutGlobalScopes()->find($root);

        if (! $rootUser || strtolower(trim((string) $rootUser->type)) !== 'admin') {
            return null;
        }

        return $rootUser;
    }


    /**
     * THE PANEL USERS THE ACTING PRINCIPAL MAY NAME AS AN ASSIGNEE — the tenant root and everyone
     * the root created.
     *
     * DERIVED FROM THE PRINCIPAL'S ROOT AND FROM NOTHING THE REQUEST SAID.
     * {@see actingTenantRoot()} requires that root to be a type-`admin` row, which is the P1-SEC-67b
     * condition: every merchant has `created_by = 1`, so without it a merchant who demoted their own
     * `type` would resolve the OPERATOR as their root and this list would become every panel user on
     * the platform.
     *
     * `withoutGlobalScopes()` because `User` carries no `StoreScope` at all (CLAUDE.md's table), so
     * the call states that the absence of a predicate here is known rather than assumed — the
     * confinement is the `created_by` / `id` pair, which is a real tenant predicate.
     *
     * TWO THINGS DELIBERATELY NOT FILTERED, both for the same reason the migration refuses a foreign
     * key on `assigned_to`: a suspended colleague and a colleague with no support permission are
     * FACTS A MERCHANT SHOULD SEE AND ACT ON, not rows to hide. Hiding them would silently change who
     * can be given work, which is a product decision nobody has made. An operator row is excluded,
     * through `UserPolicy::isOperator()` rather than a second spelling of the string test — belt and
     * braces, since a type-`admin` root can own no operator.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\User>
     */
    protected function assignableUsers()
    {
        $root = $this->actingTenantRoot();

        if ($root === null) {
            return collect();
        }

        return \App\Models\User::withoutGlobalScopes()
            ->where(function ($query) use ($root) {
                $query->where('created_by', $root->id)->orWhere('id', $root->id);
            })
            ->orderBy('name')
            ->get()
            ->reject(fn ($candidate) => \App\Policies\UserPolicy::isOperator($candidate))
            ->values();
    }

    /**
     * The same set as ids. ONE SOURCE: the dropdown the merchant sees and the predicate the door
     * applies are the same query, so a candidate the screen offers cannot be one the door refuses
     * and — the direction that matters — a candidate the screen does not offer cannot be accepted.
     *
     * @return list<int>
     */
    protected function assignableUserIds(): array
    {
        return $this->assignableUsers()
            ->map(fn ($candidate) => (int) $candidate->id)
            ->all();
    }
}
