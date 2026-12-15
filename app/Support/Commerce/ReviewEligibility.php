<?php

namespace App\Support\Commerce;

use App\Models\Setting;
use Throwable;

/**
 * «التقييمات الموثقة» — WHO MAY REVIEW A PRODUCT. `CUST-005` / `GAP-312` / owner question `J19`.
 * =================================================================================================
 *
 * `CUST-005` is *«التقييمات الموثقة والأسئلة والمفضلة»* — **verified** reviews, questions and
 * favourites. Three clauses; the word «الموثقة» (*attested*) governs the first, and it was built in
 * halves:
 *
 *   - the **record**: `testimonials.verified_purchase` / `verified_order_id`,
 *     {@see VerifiedPurchase::orderIdFor()}, the badge on the storefront review list, and
 *     {@see VerifiedPurchaseReversal} withdrawing it on a cancellation or settled refund. Built.
 *   - the **gate**: whether a review *requires* a purchase. **Not built**, recorded as `J19` and
 *     pinned as absent by `Gap193ReviewPurchaseGateAndTenancyTest`. This class is the gate.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION, TAKEN HERE, AND WHY IT IS A SETTING AND NOT A RULE
 * -------------------------------------------------------------------------------------------------
 *
 * `J19` asked two questions: *must a product review require a completed purchase, and what happens
 * to the reviews already published without one?* Answered, under the standing instruction not to
 * leave an approved requirement permanently unbuilt and not to pick the conservative option that
 * leaves it that way:
 *
 *   > **(a) It is a PER-STORE MERCHANT SETTING, `review_requires_purchase`, and it is OFF by
 *   > default.** A single global answer is wrong in both directions. Required-for-everyone silently
 *   > removes a journey that works today from every existing store, including shops that sell in
 *   > person, shops whose orders predate any `verified_purchase` record, and shops that migrated
 *   > their catalogue and reviews from elsewhere — for them every genuine buyer would be refused.
 *   > Never-required leaves the requirement's own word «الموثقة» as decoration. A merchant knows
 *   > which of those they are; the platform does not.
 *   >
 *   > **(b) Reviews already published without a purchase STAY PUBLISHED, and keep their absent
 *   > badge.** The setting governs admission, never retrospect. Unpublishing merchant content on a
 *   > settings change is destructive and unrecoverable, and it would also be a lie about the past:
 *   > those reviews were admitted under the rule in force when they were written. The badge already
 *   > tells a shopper which reviews are attested, which is what the requirement asks for.
 *
 * **OFF IS ALSO WHAT KEEPS `Gap193ReviewPurchaseGateAndTenancyTest` HONEST RATHER THAN WEAKENED.**
 * That file's `test_a_customer_who_has_bought_nothing_can_publish_a_review` carries its own
 * instruction for this day: *"a purchase gate now exists … confirm it was an owner decision, then
 * INVERT this case"*. Its fixture writes no setting row, so it describes a store with the gate off
 * and stays green and still true. The inverted case is a NEW one in
 * `ReviewPurchaseGateTest`, driving a store that has turned the gate on — so the absence is still
 * pinned for the default and the presence is pinned for the setting, which is strictly more than
 * was asserted before.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PREDICATE IS `VerifiedPurchase`'s, NOT A SECOND COPY OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see self::allows()} asks {@see VerifiedPurchase::isVerified()}, the same function that stamps
 * the badge. So a review that is admitted by the gate is a review that gets the badge, and the two
 * cannot disagree — which matters because "verified" is the word both are built from. A second
 * predicate here would be the duplicated-walk hazard `CLAUDE.md` §3 records, on a surface where the
 * symptom is a shopper being told they did not buy something they did.
 *
 * -------------------------------------------------------------------------------------------------
 * IT FAILS OPEN, AND THAT DIRECTION IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * Any error reading the setting answers "no gate". This gate REFUSES a shopper's content, so its
 * failure mode must be the behaviour the storefront has today, never "nobody may review" — the same
 * rule `OrderReturnInspection::blocksRestock()` follows, and the opposite of `RefundPolicy::allows()`,
 * which withholds money and so fails closed. A settings read that hiccups must not silently close
 * every shop's review surface.
 *
 * The store id is always the handler's, from `getStore($slug)`, and the customer id always the
 * authenticated principal's from `ApiController::resolveStoreCustomer()`. Nothing here reads request
 * input: `CLAUDE.md` §1 records four separate defects from a predicate built out of it.
 */
final class ReviewEligibility
{
    /** The `settings` row name. One spelling, used by the writer, the readers and the panel. */
    public const SETTING = 'review_requires_purchase';

    public const ON = 'on';

    public const OFF = 'off';

    /**
     * Does this store require a completed purchase before a shopper may review?
     *
     * DEFAULT OFF, AND THE DEFAULT IS THE ABSENT ROW. A store that has never opened the panel has
     * no row, so every store that exists today keeps the behaviour it has today — which is the
     * whole reason the setting can ship without an owner migration or a backfill.
     */
    public static function requiresPurchase($storeId): bool
    {
        $storeId = (int) $storeId;

        if ($storeId <= 0) {
            return false;
        }

        try {
            /*
             * `Setting` is addressed by (name, store) because that is how `putForStore()` writes it
             * -- `P1-PLT-07` records what keying on the saving user cost: a staff save inserted a
             * second row for the same name in the same store instead of updating the owner's, so a
             * read keyed on `created_by` can answer from the wrong row. The reader therefore asks
             * for the pair and nothing else, exactly as `SaleAvailability::storeCountsStock()` does
             * for `stock_management`.
             */
            $value = Setting::where('store_id', $storeId)
                ->where('name', self::SETTING)
                ->value('value');
        } catch (Throwable) {
            /* Today's behaviour. See the class docblock on failing open. */
            return false;
        }

        return is_string($value) && strtolower(trim($value)) === self::ON;
    }

    /**
     * May this customer review this product of this store?
     *
     * @param  int|string|null  $customerId  the AUTHENTICATED principal's id
     * @param  int|string|null  $productId   a product already verified to belong to the store
     * @param  int|string|null  $storeId     the store from the route
     */
    public static function allows($customerId, $productId, $storeId): bool
    {
        if (! self::requiresPurchase($storeId)) {
            return true;
        }

        return VerifiedPurchase::isVerified($customerId, $productId, $storeId);
    }

    /**
     * What a refused shopper is told.
     *
     * IT NAMES THE REASON AND THE REMEDY, because a bare "not allowed" on a review form reads as a
     * fault in the shop. `ApiResponser::error()` answers HTTP 200 with `{status: 0}`, so this
     * string is the only thing the shopper sees — and the shipped Flutter app forces a logout on
     * any 401, so a refusal here must never be one.
     */
    public static function refusalMessage(): string
    {
        return __('Only customers who have bought this product can review it.');
    }
}
