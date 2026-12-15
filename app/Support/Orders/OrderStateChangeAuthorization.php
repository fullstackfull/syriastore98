<?php

namespace App\Support\Orders;

use App\Models\User;
use App\Services\MerchantPermissions;
use Illuminate\Support\Facades\Auth;

/**
 * MAY THIS PRINCIPAL CHANGE THIS ORDER'S STATE? ONE DEFINITION. GAP-277, originally `P4-F037`.
 * =================================================================================================
 *
 * WHY THIS CLASS EXISTS RATHER THAN A THIRD COPY OF THE PREDICATE.
 *
 * The question was already answered -- correctly -- in `Api\DashboardController` as the private
 * pair `callerMayChangeOrderState()` / `callerIsStoreOwner()`, and the two admin order doors
 * (`api/admin/status-change`, `api/{slug}/order-cancel`) ask it. The two STOREFRONT doors,
 * `Api\ApiController::order_status_change` and `::product_return`, never did -- GAP-277 -- and they
 * are in a different class, so the only ways to close them were to copy the predicate or to share
 * it. A copy is how two surfaces drift into different ideas of who may act, which is the hazard
 * `callerMayChangeOrderState()`'s own docblock warns about, and this family has already produced one
 * live divergence between two doors. So the logic moved HERE, and the controller methods became
 * one-line delegations: their docblocks, their names and their call sites are untouched, and all
 * four doors now ask one question.
 *
 * WHAT IT ANSWERS, AND WHAT IT DOES NOT. This is the PERMISSION axis only. "Whose order is it" is a
 * different question, settled before any call to this -- `DashboardController::resolveChangeableOrder()`
 * on the admin side and `ApiController::resolveMutableOrder()` on the storefront side -- and neither
 * replaces the other. `Order` is not in `config/tenancy.php`'s `scoped_models`, so those explicit
 * ownership predicates are the ONLY tenancy control on the row; this class must never be read as
 * one. It also must be asked AFTER ownership: a caller with no claim on an order must get the
 * ownership refusal, or the door tells them the order exists and that only a permission was
 * missing.
 *
 * THE THREE LIMBS, IN THIS ORDER, EACH FOR A MEASURED REASON.
 *
 *   1. THE ASSIGNED DRIVER IS NOT GATED *ON A PERMISSION*. A `DeliveryBoy` is not a Laratrust
 *      subject -- `MerchantPermissions::names()` answers `[]` for anything that is not a `User`,
 *      and `isAbleTo()` on one is a fatal -- and carrying the parcel IS the authorization, recorded
 *      in `orders.deliveryboy_id`. A gate that required a permission of every caller would refuse
 *      every driver on the platform. The limb now lives in
 *      {@see self::callerIsAssignedDriver()}, which this method calls: its behaviour is unchanged
 *      (same guard, same column, same integer comparison), and it is a named method because owner
 *      decision `J21` needs the same fact at three doors -- see
 *      {@see self::courierMayNotSay()}. **"NOT GATED" IS NO LONGER THE WHOLE TRUTH AND THIS
 *      SENTENCE SAYS SO:** since `J21` (2026-11-30) a courier may not say `return`. That is a
 *      VOCABULARY rule asked at the doors, not a permission asked here, so this method's own answer
 *      for a driver is exactly what it was.
 *
 *   2. THE STORE'S OWNER IS ADMITTED WITHOUT HOLDING ANYTHING, and that is not an escalation: the
 *      owner is the principal who CREATES the roles and grants the permissions in their own tenant,
 *      so there is no permission they cannot give themselves through the product. Refusing them is
 *      a live breakage with no security gain. Two earlier packages broke exactly this, and the test
 *      written to catch it says so in as many words -- *"The predicate is too tight -- that is a
 *      defect, not a fix."*
 *
 *      `$store->created_by === $user->id` AND NOT `creatorId()`: `User::creatorId()` returns the
 *      OWNER's id for a staff member too, so a `creatorId()` comparison would admit every employee
 *      and dissolve the permission gate entirely -- which is the GAP-277 defect restated. The
 *      owner's own id is the only spelling that separates the tenant root from the tenant.
 *
 *   3. THE PERMISSION, through `MerchantPermissions` and never `isAbleTo()`, for two reasons.
 *      `allPermissions()` unions every role the principal holds with NO store predicate, so a staff
 *      member granted a name in store A would carry it into store B of the same merchant; and
 *      `isAbleTo()` alone REFUSES THE PLATFORM OPERATOR -- this codebase has no super-admin bypass,
 *      operator status is a string comparison on `users.type`. `MerchantPermissions::allowsAny()`
 *      answers the wildcard for the operator, which is why the operator limb is not spelled out
 *      here: it is inside that call, and it happens before any role is consulted.
 *
 *      `$order->store_id` AND NOT `current_store`: the order names its own store, and that is the
 *      store whose grants decide.
 *
 * WHAT GAP-277 MEASURED THROUGH THE TWO STOREFRONT DOORS BEFORE THIS WAS ASKED THERE, because the
 * cost is money and goods rather than a status field. A `type='staff'` row holding NO ROLE AT ALL,
 * with a never-expiring token from `POST /api/admin/adminlogin`:
 *
 *     order-status-change cancel   HTTP 200 {"status":1}  delivered_status 0 -> 2, cancel_date
 *                                  stamped, store_order_financials.payment_status paid ->
 *                                  cancelled (the merchant's entitlement reversed), and
 *                                  products.product_stock 5 -> 7 (the goods back on the shelf)
 *     product-return               HTTP 200 "Product return successfully."  product_stock 5 -> 7
 *                                  AND orders.final_price 100 -> 50, with the line stamped
 *                                  `return` and `stock_restored`
 *
 * Pinned by `tests/Feature/Security/Gap277StorefrontOrderStatePermissionTest`, whose control cases
 * drive the owner holding nothing, a staff member holding `Manage Order`, the assigned driver, the
 * platform operator and the owning shopper -- because a gate that refuses everybody passes every
 * hostile case and breaks the product.
 */
final class OrderStateChangeAuthorization
{
    /** The permission any one of whose holders may move an order. The admin doors' own name. */
    public const PERMISSION = 'Manage Order';

    /**
     * Whether the CURRENT principal may change this order's state.
     *
     * Reads the session rather than taking a principal, so that it cannot be asked about somebody
     * other than the caller: `CustomAuth` logs a token's owner into exactly one guard, matched to
     * its tokenable class, and these are the same expressions the two resolvers use to decide which
     * ownership branch admitted the order.
     *
     * @param  \App\Models\Order|object|null  $order
     */
    public static function allows($order): bool
    {
        if (empty($order)) {
            return false;
        }

        if (self::callerIsAssignedDriver($order)) {
            return true;
        }

        if (self::callerOwnsStore($order->store_id ?? null)) {
            return true;
        }

        return MerchantPermissions::allowsAny(Auth::user(), [self::PERMISSION], $order->store_id ?? null);
    }

    /**
     * Is the caller the COURIER this order is assigned to?  `J21`.
     *
     * EXTRACTED FROM `allows()` RATHER THAN COPIED, and `allows()` now calls this, so there is one
     * spelling of "the assigned driver" and the authorization limb and the J21 vocabulary gate
     * cannot come to disagree about who the courier is. Limb 1 of `allows()` is unchanged in
     * behaviour: same guard, same column, same integer comparison.
     *
     * WHY THE DOORS ASK THIS AND NOT `auth('deliveryboy')->user()` ALONE. Owner decision `J21`
     * refuses a COURIER a return, and the courier of an order is the one named in
     * `orders.deliveryboy_id` -- the same fact that admits them. A door that asked only "is a
     * driver signed in" would refuse a driver acting on somebody else's order with the VOCABULARY
     * message, where the OWNERSHIP refusal is the right answer and the one the resolvers already
     * give; that ordering is why `Gap277StorefrontOrderStatePermissionTest` asserts a permission
     * refusal is never `Order not found.`, and the same reasoning runs the other way here.
     *
     * Reads the session rather than taking a principal, for the reason `allows()` gives: it cannot
     * then be asked about somebody other than the caller.
     *
     * @param  \App\Models\Order|object|null  $order
     */
    public static function callerIsAssignedDriver($order): bool
    {
        if (empty($order)) {
            return false;
        }

        $boy = auth('deliveryboy')->user();

        return $boy !== null && (int) ($order->deliveryboy_id ?? 0) === (int) $boy->id;
    }

    /**
     * MAY THE CALLER, IF THEY ARE THIS ORDER'S COURIER, SAY THIS WORD?  `J21`, owner decision
     * 2026-11-30: **"No -- the courier may not declare a return."**
     * =============================================================================================
     *
     * One composed predicate, so the three doors that admit a `DeliveryBoy` ask ONE question and
     * cannot drift. The vocabulary half is {@see FulfilmentStateMachine::refusalForDriver()}, which
     * carries the ruling, the measured before-figures and why the refusal is not scoped to a single
     * from-state; the principal half is {@see self::callerIsAssignedDriver()}. This method only
     * joins them, in this order: a caller who is NOT the order's courier is not judged by a courier
     * rule at all, so the merchant, their staff and the platform operator are untouched.
     *
     * IT ANSWERS "REFUSE", NOT "ADMIT", and that is why it composes into the doors' existing
     * refusals with `||` rather than adding a branch of its own. Each door already has one `if`
     * whose body is that door's own established denial -- `orderPermissionDenied()` (403) on
     * `api/admin/status-change`, `orderStateChangePermissionDenied()` (HTTP 200 `status: 0`, owner
     * decision H3) on the two storefront doors -- so J21 introduces no new response shape, no new
     * status code and no new string in either language. **Never a 401:** the shipped Flutter app
     * force-clears its session on any 401.
     *
     * A ONE-LINE REPLACEMENT AT EACH DOOR, AND THAT IS NOT TIDINESS -- IT IS MEASURED. The first
     * version of this change put a commented guard block in each of the three handlers: 15 lines in
     * `ApiController::order_status_change`, 25 in `::product_return` and 20 in
     * `DashboardController::statusChange`. That shifted every line below them, and a repo-wide
     * census found **104** `ApiController:<n>` / `DashboardController:<n>` citations across 40+
     * files that would have gone stale -- the observability inventory, four prose citations of the
     * one shipped writer of the literal `'-'`, two Blade views, nine tests and a dozen other
     * phases' evidence documents. `CLAUDE.md` records exactly this cost once already
     * (`Setting.php:29`), and both of these files carry their own note saying an edit was *"kept to
     * ONE line so no line number in this file moves"*. Folding the predicate into each door's
     * existing condition is a one-line replacement: **zero net line change in all three files**, so
     * not one of the 104 citations moves.
     *
     * WHERE IT IS ASKED, AND WHY AFTER THE PERMISSION GATE. `||` short-circuits, so a caller who may
     * not act at all still gets the permission answer, and -- more importantly -- each door's
     * OWNERSHIP resolver has already run above the condition, so a driver with no claim on the
     * order still gets that door's `Order not found.` and cannot enumerate ids. The word passed is,
     * at each door, character for character the expression that door hands the writer, so this
     * cannot authorise one word while another is written; `product_return` passes
     * {@see FulfilmentStateMachine::RETURNED} because that handler IS the return.
     *
     * @param  \App\Models\Order|object|null  $order
     * @param  mixed  $word  the status word as the request supplied it, or the act the door performs
     */
    public static function courierMayNotSay($order, $word): bool
    {
        return self::callerIsAssignedDriver($order)
            && FulfilmentStateMachine::refusalForDriver($word) !== null;
    }

    /**
     * Is the caller the store's OWNER -- the tenant root, not merely somebody inside the tenant?
     *
     * Kept separate because `Api\DashboardController` asks it on its own for two store-level
     * handlers that have nothing to do with orders.
     *
     * @param  int|string|null  $storeId
     */
    public static function callerOwnsStore($storeId): bool
    {
        $user = Auth::user();

        if (! $user instanceof User || empty($storeId)) {
            return false;
        }

        $store = getStoreById($storeId);

        return $store !== null && (int) $store->created_by === (int) $user->id;
    }
}
