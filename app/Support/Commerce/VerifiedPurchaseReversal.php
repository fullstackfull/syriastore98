<?php

namespace App\Support\Commerce;

use App\Models\Order;
use App\Models\Testimonial;
use Illuminate\Support\Facades\Log;

/**
 * WHEN THE PURCHASE STOPS STANDING, THE BADGE STOPS WITH IT. `CUST-005`, THE WITHDRAWAL HALF.
 * =================================================================================================
 *
 * THE DEFECT, AND IT WAS NAMED AND LEFT OPEN RATHER THAN MISSED.
 * `docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md` records against `CUST-005`:
 * *"the record is **point-in-time with no reversal**, so a later cancellation does not withdraw the
 * badge — named, not assumed safe"*.
 *
 * `testimonials.verified_purchase` was written at exactly two moments —
 * `Api\ApiController::product_rating()` and `::add_review()`, each once, at review creation — and
 * **no writer anywhere ever cleared it**. So a shopper bought, reviewed, cancelled, and the review
 * went on carrying «شراء موثّق» / *Verified purchase* for ever. That is worse than no badge at all:
 * an unverified review is merely unlabelled, while this one is labelled wrongly, by the shop
 * itself, on the page most likely to decide a sale.
 *
 * -------------------------------------------------------------------------------------------------
 * IT RE-ASSESSES. IT DOES NOT WRITE A ZERO, AND THE DIFFERENCE IS A BADGE A SHOPPER EARNED
 * -------------------------------------------------------------------------------------------------
 *
 * A customer who bought the product TWICE and cancelled one of the two still bought it. Clearing
 * the flag on cancellation would take away a badge the remaining order fully supports.
 * {@see VerifiedPurchase::orderIdFor()} already answers the whole question — this store, this
 * customer, this product, excluding guest, cancelled, returned and refunded orders, EARLIEST first
 * so the recorded value is stable — so this class asks it again and writes whatever comes back:
 *
 *     another qualifying order  ->  stays 1, and `verified_order_id` moves to that order
 *     none left                 ->  0 and NULL, which is "assessed, and the purchase does not stand"
 *
 * **NOT NULL.** The migration's docblock is explicit that NULL is the ABSENCE of a record — nobody
 * looked — and must not become a stored verdict. A withdrawal is somebody looking.
 *
 * ONE DEFINITION, WHICH IS THIS TABLE'S OWN LESSON. `ReviewTargetOwnership`'s docblock records five
 * writers spelling one store predicate five times and a sixth not spelling it at all. So the refund
 * clause lives on `VerifiedPurchase` (clause 3b) rather than here: if only the withdrawal knew
 * about refunds, deleting the review and posting it again would restore the badge.
 *
 * -------------------------------------------------------------------------------------------------
 * KEYED ON `verified_order_id`, AND SCOPED TO THE ORDER'S OWN STORE
 * -------------------------------------------------------------------------------------------------
 *
 * Only reviews whose recorded evidence IS this order are re-assessed. Keying on the customer or the
 * product instead would re-assess rows this event says nothing about, including the NULL ones that
 * nobody has ever assessed.
 *
 * `store_id` is explicit because neither table is protected by anything else: `Testimonial` carries
 * **no** `StoreScope` and is absent from `config/tenancy.php`'s `scoped_models` (`CLAUDE.md` §1's
 * "no scope at all" row), and `Order` is in the same row. Order ids are platform-wide
 * auto-increments, so a review of store B carrying store A's order id is the ORDINARY collision
 * rather than an exotic one, and without the predicate a cancellation in one shop would silently
 * strip badges in another.
 *
 * -------------------------------------------------------------------------------------------------
 * IT CANNOT FAIL THE CANCELLATION OR THE REFUND
 * -------------------------------------------------------------------------------------------------
 *
 * Everything is caught and reported, for the reason `OrderObserver`'s three reversal limbs and
 * `OrderEntitlementReversal::reverseOrLog()` all record: this runs inside an order cancellation and
 * inside a refund settlement, and letting review bookkeeping roll back a shopper's refund would be
 * a far worse outcome than a badge that stayed. The class and a short message are logged, never the
 * exception object — the default log stack includes the error tracker, whose handler acts on
 * `context['exception']` and would ship the request's cookies, session and input off the box
 * (`App\Http\Middleware\ActiveTheme` records the same rule for the same reason).
 *
 * THE WRITE GOES THROUGH ELOQUENT, WHICH FLUSHES. `Testimonial` is `Cachable`; a
 * `DB::table('testimonials')->update()` would leave every later Eloquent read — route-model binding
 * included — serving the pre-write row. `CLAUDE.md` §1 measured both directions of that.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DELIBERATELY DOES NOT COVER, STATED RATHER THAN OMITTED
 * -------------------------------------------------------------------------------------------------
 *
 * A **line-level** return (`Order::performProductReturn()`, which leaves `delivered_status` at 1
 * and moves `return_price`) and a **return approval** that moves only `return_status` are NOT
 * withdrawal causes here. Both return SOME lines of an order that may contain many, and this record
 * is per PRODUCT: withdrawing a badge because a different line came back would be wrong, and
 * withdrawing it only when the reviewed line came back needs the returned line list, which
 * `performProductReturn()` writes into `product_json` rather than into a column anything can ask.
 * `OrderObserver` has separate limbs for both of those events for the referral reward, where
 * "something came back" is the whole question; here it is not. Named as a residual, with the
 * measurement, rather than silently skipped.
 *
 * @see \App\Support\Commerce\VerifiedPurchase                      the predicate re-asked here
 * @see \App\Observers\OrderObserver::withdrawVerifiedPurchaseIfSettled()   the cancel/return trigger
 * @see \App\Observers\OrderRefundObserver                          the refund trigger
 * @see \Tests\Feature\Commerce\VerifiedPurchaseWithdrawalTest
 */
final class VerifiedPurchaseReversal
{
    /**
     * Re-assess every review whose recorded evidence is this order. Returns how many rows moved.
     *
     * Never throws: see the docblock. The return value exists for the tests and for a caller that
     * wants to report, not for control flow.
     */
    public static function reassessForOrder(Order $order): int
    {
        try {
            return self::reassess($order);
        } catch (\Throwable $e) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
            Log::warning('Verified-purchase withdrawal failed; a review may still claim a purchase that was undone.', [
                'order_id' => $order->getAttributes()['id'] ?? null,
                'class' => get_class($e),
                'message' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return 0;
        }
    }

    /**
     * The same, for a trigger that holds an order id rather than the model — the refund observer.
     *
     * `$storeId` is the TRIGGER's own idea of the store, cross-checked against the order's. A
     * refund row filed under one store naming another store's order is writable
     * (`order_refunds.order_id` has no foreign key), and acting on it would hand one tenant a lever
     * over another tenant's badges. `null` means the trigger could not say, which is a real shape —
     * `order_refunds.store_id` is `nullable()` — and then the order's own store is authoritative.
     * This is `ReferralRewards::reverseForOrderId()`'s rule, applied the same way.
     */
    public static function reassessForOrderId($orderId, ?int $storeId = null): int
    {
        $orderId = filter_var($orderId, FILTER_VALIDATE_INT);

        if ($orderId === false || $orderId <= 0) {
            return 0;
        }

        try {
            /*
             * `Order` carries no global scope, so this read is unpredicated by design and the
             * cross-check below is what confines it. Reading it any other way would make the
             * refusal depend on whichever tenant happened to resolve.
             */
            $order = Order::query()->whereKey($orderId)->first();

            if ($order === null) {
                return 0;
            }

            if ($storeId !== null && (int) ($order->getAttributes()['store_id'] ?? 0) !== $storeId) {
                Log::warning('Verified-purchase withdrawal refused: the refund row names an order in another store.', [
                    'order_id' => $orderId,
                    'refund_store_id' => $storeId,
                ]);

                return 0;
            }

            return self::reassess($order);
        } catch (\Throwable $e) {
            \App\Support\Database\RetriedTransaction::rethrowIfLost($e);
            Log::warning('Verified-purchase withdrawal failed; a review may still claim a purchase that was undone.', [
                'order_id' => $orderId,
                'class' => get_class($e),
                'message' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return 0;
        }
    }

    /** The body. Throws; both public entry points are the catch. */
    private static function reassess(Order $order): int
    {
        $attributes = $order->getAttributes();

        /*
         * `getAttributes()` AND NOT `$order->store_id`, the hazard `OrderObserver::created()`
         * records having hit for real: Eloquent's accessor falls through to the RELATIONSHIP
         * resolver for a name that is not a loaded column and throws `LogicException`, which `??`
         * does not suppress.
         */
        $orderId = (int) ($attributes['id'] ?? 0);
        $storeId = (int) ($attributes['store_id'] ?? 0);

        if ($orderId <= 0 || $storeId <= 0) {
            return 0;
        }

        $reviews = Testimonial::query()
            ->where('store_id', $storeId)
            ->where('verified_order_id', $orderId)
            ->get();

        $moved = 0;

        foreach ($reviews as $review) {
            $replacement = VerifiedPurchase::orderIdFor(
                $review->user_id,
                $review->product_id,
                $storeId
            );

            $verified = $replacement !== null;

            /* Nothing to write when the answer has not changed — a save would bump `updated_at`
               and make a no-op look like an event. */
            if (((int) $review->verified_purchase) === (int) $verified
                && (int) $review->verified_order_id === (int) $replacement) {
                continue;
            }

            $review->verified_purchase = $verified;
            $review->verified_order_id = $replacement;
            $review->save();

            $moved++;
        }

        return $moved;
    }
}
