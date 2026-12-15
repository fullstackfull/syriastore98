<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\OrderNote;
use App\Models\User;

/**
 * Authorization for order notes -- the web half of
 * NEW-unauthenticated-order-notes-write and its two cross-tenant siblings.
 *
 * WHAT WAS WRONG, with the evidence.
 *
 * OrderNoteController carried a permission check and nothing else:
 *
 *   store():   `if (auth()->user() && auth()->user()->isAbleTo('Create Order Note'))`
 *              then `$note->order_id = $request->order_id` with the order id
 *              taken straight off the request and never looked up. No check
 *              that the order exists, and none that it belongs to the caller's
 *              store.
 *   destroy(): `destroy(OrderNote $OrderNote)` -- an IMPLICITLY BOUND model and
 *              a bare `isAbleTo('Delete Order Note')`. The bound id was the
 *              only authorization token, so any holder of that permission
 *              deleted ANY store's order note. The shared `admin` role carries
 *              'Delete Order Note' by default (Utility.php:2957 lists it in
 *              $companyNewPermission, which calls givePermission()), and public
 *              registration grants type=admin, so every self-registered
 *              merchant held it.
 *
 * That is the identical shape as the RoleController limb of R4-04, which is why
 * this policy is written to the same pattern as RolePolicy: the permission is
 * checked first, then a platform administrator passes, then tenancy decides.
 *
 * Order-note tenancy is `order_notes.store_id`, which is the predicate
 * OrderController::order_view already applies when it LISTS notes --
 * `OrderNote::where('order_id', $id)->where('store_id', getCurrentStore())`
 * (OrderController.php:291). The read was scoped and the writes were not, which
 * is omission rather than design.
 *
 * Both 'Create Order Note' and 'Delete Order Note' ARE seeded
 * (Utility.php:2792-2793 create the rows, :2956-2957 grant them to the shared
 * `admin` role), so unlike the finance permissions there is no missing-row
 * problem here and the permission check can come first without locking anybody
 * out.
 */
class OrderNotePolicy
{
    public const PLATFORM_ADMIN = 'super admin';

    protected function isPlatformAdmin(?User $actor): bool
    {
        return $actor !== null && $actor->type === self::PLATFORM_ADMIN;
    }

    /**
     * May the actor attach a note to this order?
     *
     * $order is the result of a real lookup by the caller, so a null here means
     * "no such order", which is a denial rather than a 404: answering 404 would
     * tell an attacker which order ids exist in other stores.
     */
    public function create(User $actor, ?Order $order): bool
    {
        if (!$actor->isAbleTo('Create Order Note')) {
            return false;
        }

        if ($order === null) {
            return false;
        }

        if ($this->isPlatformAdmin($actor)) {
            return true;
        }

        $currentStore = getCurrentStore();

        // Fail CLOSED when no tenant resolves. getCurrentStore() returns the
        // user's current_store, which can legitimately be null, and
        // `null === null` must not become "allowed" for a note whose store_id
        // is also null.
        if (empty($currentStore) || empty($order->store_id)) {
            return false;
        }

        return (int) $order->store_id === (int) $currentStore;
    }

    /**
     * `ORD-005` — MAY THE ACTOR CORRECT THE WORDING OF THIS NOTE?
     *
     * The plan's §04-C clause is «السماح بتعديل بيانات التوصيل والملاحظات ضمن الصلاحيات والحالة»
     * — ALLOW EDITING THE DELIVERY DATA **AND THE NOTES**, within permissions and status. The
     * delivery-data half shipped with `App\Support\Orders\DeliveryDataEdit`; this is the other
     * half, and `Ord004Ord005OrderEditContractTest` had it pinned as the one clause still unbuilt.
     *
     * ---------------------------------------------------------------------------------------------
     *  FOUR CONDITIONS, AND EACH ONE REFUSES SOMETHING A LOOSER RULE WOULD ALLOW
     * ---------------------------------------------------------------------------------------------
     *
     * 1. **BOTH `Create Order Note` AND `Delete Order Note`, and no new permission name.**
     *    An edit IS a delete and a rewrite: it destroys the words that were stored. A holder of
     *    `Create Order Note` alone cannot remove a note today, and an edit permission gated on
     *    `Create` alone would hand them exactly that. Requiring both grants nobody a capability
     *    they did not already have in two steps.
     *
     *    AND NOT A NEW `Edit Order Note` PERMISSION, deliberately. `Utility.php` seeds this family
     *    as `Manage`/`Create`/`Delete Order Note` and grants all three to the shared `admin` role;
     *    a fourth name would exist in no existing merchant's role, so the control would be invisible
     *    to everybody already using the product until somebody re-granted it — the missing-row
     *    problem this policy's own class docblock records for the finance permissions.
     *
     * 2. **ONLY THE AUTHOR.** `order_notes` has `created_at`/`updated_at` and nothing that records
     *    WHO edited a note. So if a colleague — or a platform administrator — could rewrite a note,
     *    the author line beside it (`note-author.blade.php`, from `created_by`) would attribute
     *    somebody else's words to the person named, with nothing in the row to say otherwise. That
     *    is a worse failure than not offering the edit: it is a false attribution on a commercial
     *    record. Recording an editor would need a schema change, which is the owner's.
     *
    THE PLATFORM ADMIN GETS NO BYPASS HERE AND GETS ONE EVERYWHERE ELSE IN THIS CLASS
     *    (`create()` and `delete()` both call `isPlatformAdmin()`), which is the deliberate
     *    asymmetry: the operator's cross-store escape hatch exists so they can act on a merchant's
     *    records, not so they can put words in a merchant's mouth.
     *
     *    SAID PRECISELY, BECAUSE "THE OPERATOR IS REFUSED" IS NOT QUITE THE RULE: the operator is
     *    refused as a NON-AUTHOR, like anybody else. A note the operator wrote themselves through
     *    the `create()` hatch is their own words, and they may correct it on the same terms as a
     *    merchant -- the note must be in their current store, and they must hold both permissions.
     *    `Ord005NoteEditTest` drives both directions, so a later change to a blanket
     *    "never the operator" would be caught as the different rule it is.
     *
     * 3. **A HUMAN TYPED IT.** `created_by` is NULL for generated notes — `order_note_data()` and
     *    the "Order created" notes the two manual-order writers emit. Those describe an EVENT.
     *    Editing one would turn a system statement into a human's words with no trace, and the
     *    `created_by` column is unfillable precisely so an author cannot be invented.
     *
     * 4. **THE NOTE IS THIS STORE'S.** Same predicate as `delete()`, failing closed when no tenant
     *    resolves, for the same reason: `null === null` must not become "allowed".
     *
     * ---------------------------------------------------------------------------------------------
     *  WHY THERE IS NO STATUS CONDITION, although the clause says «ضمن الصلاحيات والحالة»
     * ---------------------------------------------------------------------------------------------
     *
     * The status half of that clause is load-bearing for the DELIVERY DATA and not for a note, and
     * the difference is physical. `DeliveryDataEdit` refuses once the parcel has left, because an
     * address or an instruction corrected after dispatch misdirects a courier who is already
     * carrying the goods — the edit would be a lie about where the parcel is going. A note is text
     * on the order record; correcting a typo in it after delivery misleads nobody and loses
     * nothing. Stated rather than silently dropped, so a reader can disagree with the reasoning
     * instead of assuming it was forgotten.
     */
    public function update(User $actor, OrderNote $note): bool
    {
        if (!$actor->isAbleTo('Create Order Note') || !$actor->isAbleTo('Delete Order Note')) {
            return false;
        }

        /*
         * A generated note has no author, so there is nobody whose words these are.
         *
         * MEASURED EQUIVALENT TO THE CHECK BELOW TODAY, AND KEPT ANYWAY, because a reader who
         * discovers that on their own will delete it. A null `created_by` casts to `0`, which can
         * never equal a real `users.id`, so the author comparison already refuses every generated
         * note and a bite test records this one as a deliberate SURVIVOR rather than a gap.
         *
         * IT IS DEFENCE AGAINST THE NEXT CHANGE, not against today's inputs. The author condition
         * is the clause most likely to be relaxed -- "and a colleague in the same store", "and the
         * order's assignee" -- and the day it is, a system note must still be uneditable. Stating
         * that separately costs one branch and means the relaxation cannot take this with it by
         * accident.
         */
        if (empty($note->created_by)) {
            return false;
        }

        // THE AUTHOR AND NOBODY ELSE -- the platform administrator included. See condition 2.
        if ((int) $note->created_by !== (int) $actor->id) {
            return false;
        }

        $currentStore = getCurrentStore();

        if (empty($currentStore) || empty($note->store_id)) {
            return false;
        }

        return (int) $note->store_id === (int) $currentStore;
    }

    public function delete(User $actor, OrderNote $note): bool
    {
        if (!$actor->isAbleTo('Delete Order Note')) {
            return false;
        }

        if ($this->isPlatformAdmin($actor)) {
            return true;
        }

        $currentStore = getCurrentStore();

        if (empty($currentStore) || empty($note->store_id)) {
            return false;
        }

        return (int) $note->store_id === (int) $currentStore;
    }
}
