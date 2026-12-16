<?php

namespace App\Support\Saas;

use App\Models\User;
use App\Policies\UserPolicy;

/**
 * WHOSE PLAN AND WHOSE COUNTERS A PIECE OF USAGE BELONGS TO -- `P1-SEC-64b (f)`, row 2.
 *
 * THE DEFECT THIS EXISTS FOR, MEASURED THROUGH `POST /product` BEFORE IT DID.
 * ==========================================================================================
 *
 * `User::creatorId()` returns `$this->id` for type `admin`/`super admin` and `created_by` for
 * everything else, and EVERY merchant's `created_by` is the platform operator. The product supports
 * a merchant changing their own `users.type` to a role name they created (CLAUDE.md records it as a
 * supported action; forbidding it is the owner's fork, `P01-SECURITY-WORK-QUEUE` f)(2)), so a
 * merchant can move their own `creatorId()` onto the operator. The whole SaaS quota layer then
 * answers about the operator:
 *
 *   the allowance   `ProductController::store()` read `$creator = User::find($user->creatorId())`
 *                   and compared `$creator->plan_id`'s `max_products` against
 *                   `$user->countProducts()`, which resolved the same owner. MEASURED: a merchant
 *                   capped at one product, already holding one, demoted themselves and the door
 *                   created a second -- the operator's plan said `-1` and the operator owned zero
 *                   products in that store. The same three lines are in `WoocomProductController`
 *                   and `ShopifyProductController`, and in two VENDORED modules that are not ours
 *                   to edit (see RESIDUAL below).
 *   the counter     `Utility::updateStorageLimit(Auth::user()->creatorId(), $bytes)` reads the
 *                   presented account's `plans.storage_limit` AND increments that account's
 *                   `users.storage_limit`, which holds CONSUMED mebibytes. MEASURED: the operator's
 *                   figure went 0 -> 0.001326 on a demoted merchant's product upload, while the
 *                   merchant's never moved -- so their own storage allowance was unbounded in
 *                   practice and the operator's consumed figure carried a tenant's files.
 *
 * NOTHING CROSSES A TENANT BOUNDARY HERE -- the product is still written into the merchant's own
 * store. What crosses is the COMMERCIAL boundary, which is the severity the queue gives this row
 * (MEDIUM) and the severity this class claims.
 *
 * WHY A CLASS AND NOT A SWEEP OF THE CALL SITES.
 * ==========================================================================================
 *
 * The storage counter is reached from about FIFTY call sites and TWENTY-FOUR OF THEM ARE INSIDE
 * `packages/workdo/`, which this project does not edit. A call-site sweep is therefore structurally
 * incapable of closing it: the vendored half would stay wrong. So the rewrite lives at the one point
 * every caller passes through -- inside `Utility`'s three storage methods -- and every vendored
 * uploader is corrected without being touched.
 *
 * TWO QUESTIONS, TWO METHODS, because they are genuinely different: {@see forActor()} is given a
 * PRINCIPAL, {@see forPresentedId()} is given an id a caller computed. Only the second can be wrong
 * about who is acting, and only the second is allowed to rewrite anything.
 *
 * THE SHAPE IS `StoredUpload::mayTouchStoreFolder()`'s, DELIBERATELY. P1-SEC-67d closed the sibling
 * sink -- the upload PATH check -- with the rule "the exemption is the operator ACTING, not the
 * operator's ID", and this is the same rule applied to the operator's QUOTA. Keeping one shape for
 * both means a reader who has understood one has understood the other.
 *
 * RESIDUAL, stated rather than left to be discovered. `AuctionProductController:104` and
 * `DigitalProductController:88` read `User::find($user->creatorId())->plan_id` themselves, inside
 * `packages/workdo/`, so their product CAP still resolves the operator for a demoted merchant.
 * Their product COUNT does not -- it goes through `User::countProducts()`, which this class fixes --
 * and their uploads do not, for the reason above. Closing the last limb means editing a vendored
 * module, which is outside this project's boundaries; it is recorded in the queue's §f table.
 */
final class QuotaOwner
{
    /**
     * The account whose plan and counters this ACTOR's usage belongs to.
     *
     * Four answers, and the fourth is the fix:
     *
     *   the platform operator        themselves. `creatorId()` already answers this, and an operator
     *                                must keep their own quota -- `UserPolicy::merchantTenantRoot()`
     *                                is NULL for them, so a naive substitution would have locked the
     *                                operator out of their own allowance.
     *   a merchant (type `admin`)    themselves, unchanged.
     *   a merchant's staff           their merchant, unchanged -- this is the delegation the whole
     *                                `creatorId()` reading exists for, and a blunt actor bound would
     *                                break it (`FinancePermissionGrantTest` pins the same property
     *                                for permissions).
     *   anybody else                 THEMSELVES, never the operator. That is a demoted merchant, and
     *                                staff the operator created -- indistinguishable by `creatorId()`,
     *                                which is why one rule covers both.
     *
     * THEMSELVES AND NOT NULL, and the difference matters. Null would make `PlanEntitlements`
     * answer "no readable plan", which under `SAAS-001`'s recorded ruling is the same as "out of
     * allowance" -- a refusal. For a demoted merchant that would be a lockout from their own paid
     * account, since the demotion leaves `users.plan_id` exactly where it was. Resolving to the
     * actor keeps the account that pays, enforces whatever plan that account holds, and never
     * silently moves usage onto a different account, which is the principle
     * `PlanEntitlements::tenantRoot()`'s own unreadable-creator fallback already states.
     *
     * IT MAY RETURN THE VERY INSTANCE IT WAS GIVEN, SO A CALLER THAT MUTATES MUST RE-READ THE ROW.
     * Three of the four answers above are `$actor` itself. A caller handed `Auth::user()` therefore
     * gets an object loaded at the start of the request, and WRITING through it overwrites anything
     * a service has saved to that row meanwhile -- measured on exactly this path: the storage
     * credit-back in `AppSettingController::uploadThemeMedia()` wrote a pre-charge figure over the
     * charge `Utility::updateStorageLimit()` had just saved (1.000095 -> 0.0). That site reads the
     * row again with `User::find()`; so must any other writer. This method answers WHICH ACCOUNT,
     * never WHICH INSTANCE TO WRITE THROUGH.
     *
     * THE PARAMETER IS UNTYPED ON PURPOSE. `Auth::user()` is a `Customer` on a route whose guard is
     * `customers` (CLAUDE.md: `actingAs($c, 'customers')` makes it the DEFAULT guard), and a
     * `?User` hint turns that into a TypeError on a money path. A non-`User` principal has no
     * merchant quota, so it answers null and the caller's existing null branch decides.
     *
     * @param  mixed  $actor
     */
    public static function forActor($actor): ?User
    {
        if (! $actor instanceof User) {
            return null;
        }

        if (UserPolicy::isOperator($actor)) {
            return $actor;
        }

        $root = UserPolicy::merchantTenantRoot($actor);

        if ($root === null) {
            return $actor;
        }

        if ((int) $root === (int) $actor->getKey()) {
            return $actor;
        }

        return User::find($root) ?? $actor;
    }

    /**
     * The account an id a CALLER computed should really charge.
     *
     * Returns the value it was given unless ALL of the following hold, in which case it returns the
     * acting principal's own quota owner:
     *
     *   1. the id names the PLATFORM OPERATOR. Any other id is somebody's genuine owner -- a
     *      merchant, a merchant's staff, `$store->created_by`, `$customer->creatorId()` -- and is
     *      returned untouched, so nothing normal passes through any of the tests below.
     *   2. a `User` is signed into the `web` guard. The console, a queue job and a storefront
     *      request with no panel session are all unchanged; a `Customer` is on another guard and is
     *      not a `User`. `CustomAuth` signs an admin-API token's `User` into the default guard,
     *      which IS `web`, so the panel and the admin API arrive here the same way -- the guard is
     *      read BY NAME for the reason CLAUDE.md gives: `auth()->user()` on an `auth:customers`
     *      route would be a `Customer`.
     *   3. that principal is NOT an operator. A second operator account acting while the first
     *      one's id is presented is still an operator acting, and keeps the operator's quota.
     *
     * ONE EDGE, AND IT FAILS TOWARDS THE ACTOR, which is the same edge `StoredUpload` records: a
     * storefront request from a browser that ALSO holds a non-operator panel session is treated as
     * that panel user, so a shopper's upload in the operator's own store would be charged to the
     * panel user instead of the operator. It is a figure, not an access decision, and the
     * alternative -- trusting a presented id -- is the defect.
     *
     * @param  mixed  $presentedId
     * @return mixed  the id to charge; the input unchanged in every ordinary case
     */
    public static function forPresentedId($presentedId)
    {
        if ($presentedId === null || $presentedId === '') {
            return $presentedId;
        }

        $presented = User::find($presentedId);

        if (! $presented instanceof User || ! UserPolicy::isOperator($presented)) {
            return $presentedId;
        }

        $actor = auth('web')->user();

        if (! $actor instanceof User || UserPolicy::isOperator($actor)) {
            return $presentedId;
        }

        $owner = self::forActor($actor);

        return $owner instanceof User ? $owner->getKey() : $presentedId;
    }
}
