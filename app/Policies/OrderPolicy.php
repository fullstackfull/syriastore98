<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

/**
 * Authorization for order mutation -- SEC-F7 and NEW-order-payment-status
 * (authorization half; the authentication half is the routes/web.php brace
 * move).
 *
 * The omission-not-design contrast is visible inside OrderController itself:
 * destroy() checks isAbleTo('Delete Order') while its three siblings check
 * nothing, and order_assign validates only
 * 'order_id' => 'required|integer|exists:orders,id' -- input validation, not
 * authorization.
 */
class OrderPolicy
{
    public const PLATFORM_ADMIN = 'super admin';

    protected function isPlatformAdmin(?User $actor): bool
    {
        // P1-SEC-11 criterion 3: one helper, normalised. `$actor->type === self::PLATFORM_ADMIN` was a
        // strict comparison against a locally duplicated constant -- two copies of the same decision.
        return \App\Policies\UserPolicy::isOperator($actor);
    }

    /**
     * Is this order inside the actor's current tenant?
     *
     * NOTE for API callers: getCurrentStore() is session-derived
     * (app/Helper/helper.php:363 reads auth()->user() on the default web
     * guard). CustomAuth logs the token owner into that same `web` guard for a
     * User tokenable, so getCurrentStore() does resolve for Flutter callers --
     * but it resolves to the TOKEN OWNER's current_store, which is correct and
     * is now itself trustworthy because R4-03 constrains who may write it.
     */
    protected function sameStore(User $actor, Order $order): bool
    {
        $currentStore = getCurrentStore();

        if (empty($currentStore) || empty($order->store_id)) {
            return false;
        }

        return (int) $order->store_id === (int) $currentStore;
    }

    protected function allow(User $actor, Order $order, string $permission): bool
    {
        // The platform-admin check MUST come first. Previously isAbleTo() ran ahead of
        // it and returned false, so this method was unreachable for a platform operator:
        // on a database built from source no role holds 'Manage Order', which locked the
        // operator out of updatePaymentStatus, updateStatus, assign and delete entirely.
        // UserPolicy::resetPassword already had the correct order; this now matches it.
        if ($this->isPlatformAdmin($actor)) {
            return true;
        }

        if (!$actor->isAbleTo($permission)) {
            return false;
        }

        return $this->sameStore($actor, $order);
    }

    /**
     * NEW-order-payment-status: order_payment_status was an ANONYMOUS arbitrary
     * write of payment_status onto any order in any store.
     */
    public function updatePaymentStatus(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Manage Order');
    }

    /**
     * SEC-F7.
     *
     * A delivery-boy limb was proposed here, comparing $order->deliveryboy_id to
     * $actor->id so an assigned delivery boy could still update a status. It is
     * deliberately NOT present, for two independent reasons:
     *
     *   1. It cannot fire. This method's actor is type-hinted User, i.e. the `web`
     *      guard. Delivery boys authenticate on the separate `deliveryboy` guard
     *      (config/auth.php:47) against the separate delivery_boys table
     *      (2023_12_26_112245_create_delivery_boys_table.php), so a delivery boy is
     *      never the actor on this route (routes/web.php:1011, inside the auth group).
     *   2. It is a cross-tenant bypass. deliveryboy_id is a delivery_boys.id and
     *      $actor->id is a users.id — two unrelated sequences that both start at 1,
     *      so collisions are the norm, not the exception. Any merchant whose users.id
     *      happens to equal an order's deliveryboy_id would have been able to change
     *      that order's status in ANY store, skipping both the store check and the
     *      permission check.
     *
     * The delivery-boy flow is served by its own guard and its own endpoints; if it
     * ever needs a policy, it needs one written against the DeliveryBoy model.
     */
    public function updateStatus(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Manage Order');
    }

    /**
     * `J57` — RECORDING A VERIFIED CASH COLLECTION.
     *
     * `Manage Order` AND NOT A NEW PERMISSION NAME, deliberately. A permission that no row exists
     * for can be held by no role, so gating on a new name would be a permanent 403 until somebody
     * seeded it -- and each vendored module seeds its own, so there is no single host mechanism to
     * rely on. `Manage Order` is the ability the two payment-status doors already require, it is
     * seeded, and recording a collection is strictly narrower than the `Paid` write it unlocks.
     *
     * The owner's decision of 2026-10-24 names who may COLLECT the cash (merchant, courier or
     * delivery company) and says nothing about who may RECORD the event. So this reuses the
     * platform's existing authorisation for an order write rather than inventing one.
     *
     * WHETHER A MERCHANT MAY SELF-ATTEST A COURIER'S COLLECTION WAS DEFERRED TO `J270` AND IS NOW
     * ANSWERED (owner, 2026-12-03) -- AND THE ANSWER DOES NOT CHANGE THIS METHOD, which is worth
     * saying because a reader arriving from the ruling will look here for it. They may still
     * RECORD such an event: the ruling's *"An unconfirmed collection may remain pending, but must
     * not be represented as settled"* keeps the collector-liability trail open, and refusing the
     * write would close a merchant's only way to report what a courier told them. What the ruling
     * changed is whether it SETTLES, which is
     * {@see \App\Services\CodSettlementRule::collectorAuthorityRefusal()} and not a policy
     * question at all. So the two doors stay separate, by design rather than by omission.
     */
    public function recordCashCollection(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Manage Order');
    }

    /**
     * `ORD-005` — CORRECTING AN ORDER'S DELIVERY DATA AND NOTES.
     *
     * «السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة» — *within permissions and
     * status*. This method is the PERMISSIONS half; the STATUS half is
     * {@see \App\Support\Orders\DeliveryDataEdit::refusalFor()}, and the handler asks both.
     * They are different questions and a door that asked only one would be wrong in both
     * directions: a merchant with no `Manage Order` editing a pending order, or the owner unable
     * to correct one.
     *
     * `Manage Order` AND NOT A NEW PERMISSION NAME, for the reason
     * {@see recordCashCollection()} sets out at length: a permission no row exists for can be held
     * by no role, so a new name is a permanent 403 until somebody seeds it. Correcting a delivery
     * instruction is strictly narrower than the status and payment-status writes this permission
     * already unlocks on the same order.
     *
     * NOT A NEW TENANCY RULE EITHER. `allow()` is the established ordering — operator first (because
     * `isAbleTo()` alone refuses the platform operator), then the permission, then same-store.
     */
    public function editDeliveryData(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Manage Order');
    }

    public function assign(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Manage Order');
    }

    public function delete(User $actor, Order $order): bool
    {
        return $this->allow($actor, $order, 'Delete Order');
    }
}
