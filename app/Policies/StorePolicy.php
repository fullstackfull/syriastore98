<?php

namespace App\Policies;

use App\Models\Store;
use App\Models\User;

/**
 * WHO MAY REWRITE A MERCHANT'S IDENTITY.  `P2.5-K-04`, owner decision 2026-11-30.
 * =================================================================================================
 *
 * THE RULING, verbatim from `docs/development/OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30
 * (batch six)* table: **"Decline §8.1; the grant stays; gate the merchant-identity door."** Three
 * parts. (1) Directive §8.1 of `docs/security/P0-USER-DELETION-CASCADE.md` -- create one Laratrust
 * role `platform-operator` carrying exactly `Edit User` -- is **declined as superseded**, so that
 * role is not created anywhere. (2) The operator's automatic per-login user-management grant *"is
 * intended and stays -- an operator who cannot manage users cannot run the platform; the 'narrow
 * it' option was offered and not taken"*, so `Utility::addNewData()` is untouched. (3) This class:
 * *"`StoreController::edit()`/`update()` gets a permission and a policy: it rewrites a merchant's
 * NAME and EMAIL gated on `type == 'super admin'` alone, and in this codebase that string
 * comparison is the only control on the door. Identity change with no permission, no policy and no
 * audit basis."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE DOOR WRITES, measured through the real route before this policy existed
 * -------------------------------------------------------------------------------------------------
 *
 * `PUT /stores/{id}` takes five columns across two tables in one request, for an actor holding an
 * EMPTY permission set:
 *
 *     users.name    'ORIG MERCHANT'        -> 'REWRITTEN MERCHANT'
 *     users.email   'orig-m@example.test'  -> 'attacker@example.test'
 *     stores.name   'ORIG STORE'           -> 'REWRITTEN STORE'
 *     stores.slug   'orig-slug'            -> 'rewritten-store'
 *     stores.email  'orig-s@example.test'  -> 'attacker@example.test'
 *     audit_logs    0 rows                 -> 0 rows
 *
 * and `GET /stores/{userId}/edit` answered 200 with the identity form. The e-mail is an
 * account-takeover primitive -- change the address, then drive password reset against the new one --
 * and the slug is the storefront's public identity, the key every storefront handler resolves its
 * tenant from (`getStore($slug)`, `getRouteStoreId()`).
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO LIMBS, IN THIS ORDER, AND THE ORDER IS THE OWNER'S OWN DECISION
 * -------------------------------------------------------------------------------------------------
 *
 *   1. THE PERMISSION FIRST, AND IT IS `Edit User` RATHER THAN A NEW NAME. This door rewrites
 *      `users.name` and `users.email` -- the same two columns `UserController::update()` writes
 *      behind `UserPolicy::update()`, whose own first line is
 *      `if (! $actor->isAbleTo('Edit User')) return false;`. Using the web's own ability rather
 *      than inventing a name is what stops the two identity doors drifting about who may act, and
 *      the ORDERING is not a style choice: it is the owner's recorded decision of 2026-11-10,
 *      quoted in §8.1 -- *"Do not grant operators unrestricted user-editing privileges. Preserve
 *      least-privilege authorization. Use existing explicit roles and permissions. Do not reorder
 *      the policy merely to bypass a permission denial."* `CrossTenantPolicyGridTest::test_an
 *      _operator_without_edit_user_may_not_update_anyone` pins that asymmetry on the sibling door
 *      and `test_an_operator_holding_edit_user_may_still_do_the_work` pins its other half.
 *
 *      SO THE USUAL "OPERATOR FIRST" RULE IS DELIBERATELY NOT APPLIED HERE, and the reason is
 *      recorded because it reads like the defect CLAUDE.md warns about. That rule exists because
 *      `isAbleTo()` alone REFUSES the platform operator in an OR-composition -- there is no
 *      super-admin bypass in this codebase. This is an AND-composition of two requirements, the
 *      shape the owner chose for `UserPolicy::update()`, and the operator is not locked out of it
 *      in practice: `Utility::addNewData()` grants `Edit User` to the role named `super admin` and
 *      runs on EVERY SUCCESSFUL LOGIN, which is the very grant part (2) of this decision affirms.
 *      Read from `AuthenticatedSessionController::store()`, where the call sits after
 *      `authenticate()`; the one early return above it is gated on `type == 'admin'` and an
 *      unverified e-mail, so it is a MERCHANT's branch and never an operator's. The grant is
 *      conditional on a role row named `super admin` existing and being assigned, which the
 *      production dump records for user 1 (`PHASE-2.5-FINAL-ACCEPTANCE-REPORT.md` §6.4: role 1,
 *      75 permissions, `Edit User` among them). Where that role does NOT exist this door closes --
 *      declared rather than hidden, and it is the same lockout the owner already accepted on the
 *      sibling door rather than a new class of one.
 *      An operator who does not hold it cannot edit a `users` row through the other door either, so
 *      this adds no new lockout class. `P25K04StoreIdentityPolicyTest::test_the_grant_that_stays
 *      _is_untouched` drives `addNewData()` and reads the grant back rather than asserting it.
 *
 *   2. THE OPERATOR TEST, BYTE-IDENTICAL TO WHAT SHIPPED. `StoreController` compared
 *      `$actor->type == 'super admin'` and its own docblock records why it is NOT
 *      `UserPolicy::isOperator()`: that helper normalises case and a trailing space to match
 *      MySQL's `utf8mb4_unicode_ci`, so switching to it would ADMIT a `'Super Admin'` row this door
 *      currently refuses. That is a broadening, and the owner instruction of 2026-11-11 is *"Do not
 *      broaden operator permissions."* The disagreement between this comparison and the engine's
 *      collation is real and stays REPORTED rather than resolved, exactly as that docblock left it;
 *      `test_the_operator_test_is_not_broadened` drives all four variants so a later cleanup cannot
 *      resolve it in the admitting direction without going red.
 *
 * SO THIS POLICY CAN ONLY REFUSE MORE THAN THE DOOR DID. Every principal the shipped comparison
 * refused is still refused, and the single principal it admitted is now also asked for a permission.
 *
 * `$store` IS NOT A TENANT PREDICATE, and that absence is part (2) of the decision rather than an
 * omission: the operator legitimately administers ANY merchant's store, and the *"narrow it"* option
 * was offered to the owner and not taken. The parameter exists so the call site can name its
 * subject -- `edit()` is reached with a USER id and may resolve no store at all, so it is nullable
 * and the ability is equally askable of `Store::class`. `test_the_store_subject_does_not_narrow_the
 * _operator` pins the absence, so adding a limb here is a visible decision rather than a quiet one.
 */
class StorePolicy
{
    /** The ability name, so a call site cannot misspell it silently. */
    public const ABILITY_ADMINISTER_IDENTITY = 'administerIdentity';

    /**
     * The permission this door requires, ON TOP OF operator status.
     *
     * `UserPolicy::update()`'s own name for the same two columns. Seeded by `Utility::addNewData()`
     * and granted to the role named `super admin` on every successful login -- the grant part (2)
     * of this decision affirms.
     */
    public const PERMISSION = 'Edit User';

    /**
     * May this actor rewrite a merchant's name, e-mail, store name and storefront slug?
     *
     * @param  \App\Models\Store|null  $store  the subject when the call site has one; see the class
     *                                         docblock for why it is not read as a tenant predicate
     */
    public function administerIdentity(User $actor, ?Store $store = null): bool
    {
        /* Limb 1 -- least privilege, the owner's decision of 2026-11-10. Before operator status, and
           the class docblock records why that is not the operator-first defect it resembles. */
        if (! $actor->isAbleTo(self::PERMISSION)) {
            return false;
        }

        /* Limb 2 -- the shipped comparison, unchanged. NOT UserPolicy::isOperator(): normalising it
           would ADMIT a 'Super Admin' row this door refuses today, which is a broadening. */
        return $actor->type == 'super admin';
    }
}
