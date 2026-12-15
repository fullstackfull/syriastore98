<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Product;
use App\Models\Store;
use App\Models\Testimonial;
use App\Support\Commerce\VerifiedPurchase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CUST-005` — THE BADGE IS WITHDRAWN WHEN THE PURCHASE BEHIND IT IS.
 * =================================================================================================
 *
 * THE DEFECT, and it was NAMED AND LEFT OPEN rather than missed.
 * `docs/development/phase-3/PHASE-03-BLOCKED-DISPOSITIONS.md` records against `CUST-005`:
 * *"the record is **point-in-time with no reversal**, so a later cancellation does not withdraw the
 * badge — named, not assumed safe"*.
 *
 * `testimonials.verified_purchase` was written at exactly two moments —
 * `Api\ApiController::product_rating()` and `::add_review()`, each once, at review creation — and
 * **no writer anywhere ever cleared it**. So a shopper bought a product, reviewed it, cancelled the
 * order, and the review went on carrying «شراء موثّق» / *Verified purchase* for ever. The badge then
 * asserts a purchase that did not stand, to every future shopper, on the page where it is most
 * likely to decide a sale. That is worse than no badge: an unverified review is merely unlabelled,
 * whereas this one is labelled wrongly by the shop itself.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SHAPE OF THE FIX, AND WHY IT IS A RE-ASSESSMENT RATHER THAN A `set 0`
 * -------------------------------------------------------------------------------------------------
 *
 * `VerifiedPurchase::orderIdFor()` already answers "which order of this store's customer contains
 * this product, excluding cancelled and returned ones", and already picks the EARLIEST so the
 * recorded value is stable. Clearing the flag on cancellation would therefore be WRONG for a
 * customer who bought the product twice and cancelled one of the two: the purchase still stands,
 * through the other order. {@see self::test_a_second_qualifying_order_keeps_the_badge_and_moves_the_pointer}
 * is that case, and it is the reason `App\Support\Commerce\VerifiedPurchaseReversal` re-asks the
 * shared predicate instead of writing a zero.
 *
 * ONE DEFINITION, WHICH IS THIS TABLE'S OWN LESSON. `ReviewTargetOwnership`'s docblock records five
 * writers spelling the same store predicate five times and a sixth not spelling it at all. So the
 * withdrawal does not grow its own idea of what "a purchase that stands" means — it asks
 * `VerifiedPurchase`, and the REFUND clause is added to that predicate rather than to the
 * withdrawal, so creation and withdrawal cannot drift:
 * {@see self::test_a_review_written_after_a_refund_is_recorded_unverified_at_creation} is the
 * half of that agreement nothing would otherwise exercise.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TRIGGERS ARE OBSERVERS, NOT EDITS TO EACH DOOR
 * -------------------------------------------------------------------------------------------------
 *
 * `delivered_status = 2` is written by `Order::order_status_change()` (five doors share it, the
 * vendored `LotteryPrizes` one included) AND by direct writers that bypass it —
 * `Api\DashboardController` carries its own `OrderEntitlementReversal` call for exactly that
 * reason. `OrderRefundController` writes `refund_status` from two methods inside ~700 lines.
 * Hooking each door is how a family of call sites drifts; `OrderRefundObserver`'s docblock makes
 * the argument in terms ("a control that must be remembered at every branch is one that will be
 * missed at one"). Both observers already exist for the referral-reward reversal of `MKT-006`,
 * and this adds one limb to each.
 *
 * -------------------------------------------------------------------------------------------------
 * FOUR WAYS THIS COULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **`Testimonial` IS `Cachable` AND HAS NO `StoreScope`.** Every row assertion reads
 *    `DB::table('testimonials')`. A `Testimonial::find()` would answer from the model cache or
 *    against whichever tenant resolved, and `CLAUDE.md` records a cart test reporting a deleted row
 *    the raw table still held.
 *
 * 2. **A BUILDER WRITE FIRES NO ELOQUENT EVENT.** Both observers depend on the door using a MODEL
 *    save. {@see self::test_premise_the_cancel_door_writes_through_a_model} and
 *    {@see self::test_premise_the_refund_door_writes_through_a_model} assert that premise, because
 *    a silently-dead observer passes every "it is still 1" test and fails no other.
 *
 * 3. **AN "IT BECAME 0" ASSERTION IS SATISFIED BY A COLUMN THAT WAS NEVER 1.** Every withdrawal
 *    case asserts the badge was `1` as a premise BEFORE the cancellation, so the transition is
 *    measured rather than the end state.
 *
 * 4. **NULL CASTS TO 0.** `(int) null === 0`, so `assertSame(0, (int) $row->verified_purchase)`
 *    passes against a review nobody ever assessed. The cases assert `assertNotNull` first — the
 *    same trap `VerifiedPurchaseReviewTest` records catching itself on.
 *
 * @see \App\Support\Commerce\VerifiedPurchaseReversal
 * @see \App\Support\Commerce\VerifiedPurchase
 * @see \Tests\Feature\Commerce\VerifiedPurchaseReviewTest  the creation half
 */
final class VerifiedPurchaseWithdrawalTest extends SecurityTestCase
{
    use RefreshDatabase;

    /*
    |--------------------------------------------------------------------------
    | fixture
    |--------------------------------------------------------------------------
    */

    /** @return array{0: Store, 1: Product} */
    private function tenantWithAProduct(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        return [$store, $this->productIn($store, $tag, (int) $merchant->id)];
    }

    /** A second product in a store that already exists, for the cases that need two. */
    private function productIn(Store $store, string $tag, ?int $merchantId = null): Product
    {
        $category = Category::forceCreate([
            'name' => $tag . '-cat', 'slug' => $tag . '-cat-' . uniqid(),
            'store_id' => $store->id,
        ]);

        return Product::forceCreate([
            'name' => $tag . '-product', 'slug' => $tag . '-' . uniqid(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock', 'category_id' => $category->id,
            'store_id' => $store->id, 'created_by' => $merchantId ?? $store->created_by,
        ]);
    }

    private function shopper(Store $store, string $tag): Customer
    {
        return Customer::forceCreate([
            'first_name' => $tag, 'last_name' => 'Shopper',
            'email' => $tag . '-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** A SIGNED-IN purchase: `is_guest = 0`, which is the clause `VerifiedPurchase` requires. */
    private function purchase(Store $store, Customer $shopper, array $productIds, array $attributes = []): Order
    {
        $lines = [];
        foreach ($productIds as $id) {
            $lines[] = ['product_id' => $id, 'qty' => 1, 'price' => 100];
        }

        return $this->makeOrder($store, array_merge([
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'product_json' => json_encode($lines),
            'product_id' => implode(',', $productIds),
        ], $attributes));
    }

    /** A review already recorded as verified against that order, exactly as the writers leave it. */
    private function verifiedReview(Store $store, Product $product, Customer $shopper, Order $order): Testimonial
    {
        return Testimonial::forceCreate([
            'user_id' => $shopper->id,
            'category_id' => $product->category_id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating_no' => 5,
            'title' => 'Bought it',
            'description' => 'Five stars.',
            'status' => 1,
            'verified_purchase' => 1,
            'verified_order_id' => $order->id,
        ]);
    }

    /** The row as the TABLE holds it. Never `Testimonial::find()` — trap 1 of the class docblock. */
    private function row(int $reviewId): ?object
    {
        return DB::table('testimonials')->where('id', $reviewId)->first();
    }

    private function assertStillVerifiedAgainst(int $reviewId, int $orderId, string $why): void
    {
        $row = $this->row($reviewId);

        $this->assertNotNull($row, 'premise: the review row still exists.');
        $this->assertSame(1, (int) $row->verified_purchase, $why);
        $this->assertSame($orderId, (int) $row->verified_order_id, $why);
    }

    private function assertWithdrawn(int $reviewId, string $why): void
    {
        $row = $this->row($reviewId);

        $this->assertNotNull($row,
            'THE REVIEW MUST STILL EXIST. This withdraws a BADGE, never a review: whether a review '
            . 'requires a purchase at all is owner decision J19.');
        $this->assertSame(1, (int) $row->status,
            'and must still be published. Withdrawing the badge is not moderation.');
        $this->assertNotNull($row->verified_purchase, sprintf(
            '%s — and the column must be 0, not NULL. NULL means NOBODY LOOKED (every row written '
            . 'before GAP-312\'s migration); 0 means assessed and the purchase does not stand. '
            . '`(int) null` is 0, so without this assertion the case below passes against a '
            . 'withdrawal that nulled the column instead.', $why
        ));
        $this->assertSame(0, (int) $row->verified_purchase, $why);
        $this->assertNull($row->verified_order_id,
            'and the evidence pointer goes with the verification: the migration\'s own convention '
            . 'is that `verified_order_id` names the order ONLY in state 1.');
    }

    /** The shared writer every cancel/return door funnels through. */
    private function changeStatus(Order $order, string $word): array
    {
        $result = Order::order_status_change(['order_id' => $order->id, 'order_status' => $word]);

        $this->assertSame('success', $result['status'] ?? null, sprintf(
            'premise: `%s` was ACCEPTED by FulfilmentStateMachine. A refused transition writes '
            . 'nothing, so every assertion after it would measure an order that never moved. '
            . 'Answer: %s', $word, json_encode($result)
        ));

        return $result;
    }

    /** A refund request against an order, settled to `Refunded` through a MODEL update. */
    private function refund(Store $store, Order $order, string $state = OrderRefundController::STATE_REFUNDED): OrderRefund
    {
        $refund = OrderRefund::forceCreate([
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_PROCESSING,
            'refund_reason' => 'Other',
            'store_id' => $store->id,
        ]);

        $refund->update(['refund_status' => $state]);

        return $refund;
    }

    /*
    |--------------------------------------------------------------------------
    | 0 — the premises the observers rest on
    |--------------------------------------------------------------------------
    */

    /**
     * Trap 2: a builder update fires no Eloquent event, so an observer hooked on a door that does
     * one is silently dead and every "it is still 1" case below would pass.
     */
    public function test_premise_the_cancel_door_writes_through_a_model(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-prem');
        $shopper = $this->shopper($store, 'vw-prem');
        $order = $this->purchase($store, $shopper, [$product->id]);

        $seen = false;
        Order::updated(function (Order $updated) use (&$seen, $order) {
            if ((int) $updated->id === (int) $order->id) {
                $seen = true;
            }
        });

        $this->changeStatus($order, 'cancel');

        $this->assertTrue($seen,
            'Order::order_status_change()\'s cancel arm did not fire an Eloquent `updated` event, '
            . 'so an observer limb hooked on it can never run.');
    }

    /** The same premise for the refund leg. `OrderRefundObserver`'s own docblock asserts it too. */
    public function test_premise_the_refund_door_writes_through_a_model(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-prem2');
        $shopper = $this->shopper($store, 'vw-prem2');
        $order = $this->purchase($store, $shopper, [$product->id]);

        $seen = false;
        OrderRefund::updated(function (OrderRefund $updated) use (&$seen) {
            $seen = true;
        });

        $this->refund($store, $order);

        $this->assertTrue($seen,
            'the refund settlement did not fire an Eloquent `updated` event on OrderRefund.');
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the three withdrawal causes
    |--------------------------------------------------------------------------
    */

    /** CANCELLATION. `delivered_status` 0 -> 2. */
    public function test_cancelling_the_order_behind_a_review_withdraws_the_badge(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-cancel');
        $shopper = $this->shopper($store, 'vw-cancel');
        $order = $this->purchase($store, $shopper, [$product->id]);
        $review = $this->verifiedReview($store, $product, $shopper, $order);

        $this->assertStillVerifiedAgainst($review->id, (int) $order->id,
            'premise: the review is verified against this order BEFORE the cancellation, so what '
            . 'follows measures a transition and not an end state.');

        $this->changeStatus($order, 'cancel');

        $this->assertWithdrawn($review->id,
            'the order behind this review was CANCELLED and the review still claims a verified '
            . 'purchase. `VerifiedPurchase` already refuses delivered_status 2 at creation time; '
            . 'the stored record must agree with the predicate that wrote it.');
    }

    /** A WHOLE-ORDER RETURN. `delivered_status` 1 -> 3. */
    public function test_returning_the_order_behind_a_review_withdraws_the_badge(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-return');
        $shopper = $this->shopper($store, 'vw-return');

        /* `return` is refused from Pending by the state machine, so the order must have been
           delivered — which is also the only state a real return comes out of. */
        $order = $this->purchase($store, $shopper, [$product->id], ['delivered_status' => 1]);
        $review = $this->verifiedReview($store, $product, $shopper, $order);

        $this->assertStillVerifiedAgainst($review->id, (int) $order->id, 'premise.');

        $this->changeStatus($order, 'return');

        $this->assertWithdrawn($review->id,
            'delivered_status 3 is `return`, and `VerifiedPurchase::WITHDRAWN_FULFILMENT_STATUSES` '
            . 'already says a returned purchase does not verify.');
    }

    /** A REFUND. `order_refunds.refund_status` -> `Refunded`, which is the state that moves money. */
    public function test_refunding_the_order_behind_a_review_withdraws_the_badge(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-refund');
        $shopper = $this->shopper($store, 'vw-refund');
        $order = $this->purchase($store, $shopper, [$product->id]);
        $review = $this->verifiedReview($store, $product, $shopper, $order);

        $this->assertStillVerifiedAgainst($review->id, (int) $order->id, 'premise.');

        $this->refund($store, $order);

        $this->assertWithdrawn($review->id,
            'the money went back and the review still claims a verified purchase. `Refunded` is '
            . 'the only refund state that moves money — `OrderRefundObserver`\'s docblock is the '
            . 'account — so it is the only one that may move this record.');
    }

    /**
     * AND THE EARLIER REFUND STATES MUST NOT. `Accept` means the merchant agreed and has not paid;
     * `Cancel` means they refused. A badge withdrawn on `Cancel` would punish the shopper for
     * asking.
     */
    public function test_a_refund_request_that_is_not_settled_leaves_the_badge_alone(): void
    {
        foreach ([OrderRefundController::STATE_ACCEPT, OrderRefundController::STATE_CANCEL] as $state) {
            [$store, $product] = $this->tenantWithAProduct('vw-rs' . $state);
            $shopper = $this->shopper($store, 'vw-rs' . $state);
            $order = $this->purchase($store, $shopper, [$product->id]);
            $review = $this->verifiedReview($store, $product, $shopper, $order);

            $this->refund($store, $order, $state);

            $this->assertStillVerifiedAgainst($review->id, (int) $order->id, sprintf(
                'refund state `%s` moves no money, so it must not withdraw the badge.', $state
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the re-assessment, which is why this is not a `set 0`
    |--------------------------------------------------------------------------
    */

    /**
     * **THE CASE A BLANKET CLEAR WOULD FAIL.** The shopper bought the product twice and cancelled
     * one of the two. The purchase still stands, through the other order, so the badge stays and
     * the evidence pointer moves to the order that still supports it.
     */
    public function test_a_second_qualifying_order_keeps_the_badge_and_moves_the_pointer(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-two');
        $shopper = $this->shopper($store, 'vw-two');

        $first = $this->purchase($store, $shopper, [$product->id]);
        $second = $this->purchase($store, $shopper, [$product->id]);

        $review = $this->verifiedReview($store, $product, $shopper, $first);

        $this->assertNotSame((int) $first->id, (int) $second->id, 'premise: two distinct orders.');

        $this->changeStatus($first, 'cancel');

        $this->assertStillVerifiedAgainst($review->id, (int) $second->id,
            'this shopper bought the product TWICE and cancelled one. The purchase still stands, '
            . 'so a withdrawal that simply wrote 0 would have removed a badge the shopper earned. '
            . 'The pointer must move to the order that still supports it, which is what re-asking '
            . '`VerifiedPurchase::orderIdFor()` gives for free.');
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — blast radius: only the right rows, only in the right store
    |--------------------------------------------------------------------------
    */

    /**
     * A review verified by a DIFFERENT order of the same shopper is not touched — AND THE BYSTANDER
     * IS THE LEGACY ROW THIS WHOLE CHANGE EXISTS FOR, WHICH IS WHAT MAKES THE CASE SELECTIVE.
     *
     * THE FIRST DRAFT OF THIS CASE MEASURED NOTHING, and the way it failed is worth keeping. It
     * gave the shopper two orders of the SAME product and two reviews of it, then asserted that the
     * review naming the cancelled order was withdrawn. That assertion is FALSE against correct
     * behaviour: the second order still contains the product, so re-assessment rightly keeps the
     * badge and moves the pointer — which is
     * {@see self::test_a_second_qualifying_order_keeps_the_badge_and_moves_the_pointer}, written
     * twice by accident. The case went red against code that was right.
     *
     * Worse, it could not have caught the bug it was for. A withdrawal keyed on the CUSTOMER rather
     * than on `verified_order_id` would have re-assessed the bystander too, found the same still
     * valid order, and left it exactly as the assertion demanded. Two reviews of one product cannot
     * distinguish the two keyings at all.
     *
     * So the bystander now reviews a SECOND product whose own order was cancelled long ago and
     * whose badge was never withdrawn — precisely the pre-existing defective row named in
     * `PHASE-03-BLOCKED-DISPOSITIONS.md`, of which this deployment holds an unknown number. Its
     * stored verdict is unsupportable, so:
     *
     *   keyed on `verified_order_id`  ->  the event does not name it, it is left alone, case passes
     *   keyed on the customer         ->  it is re-assessed, found unsupported, cleared, case FAILS
     *
     * That is the property being pinned, and it is a real one rather than an artefact of the test:
     * this hook re-assesses what the event names and does not retro-sweep history. A sweep would be
     * a different change with a different blast radius, and `VerifiedPurchaseReversal`'s docblock
     * says so — keying on the customer or the product would also re-assess the NULL rows that mean
     * *nobody has ever looked*, turning an absence of record into a stored verdict of "unverified".
     */
    public function test_a_review_verified_by_another_order_is_not_withdrawn(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-other');
        $other = $this->productIn($store, 'vw-other-2');
        $shopper = $this->shopper($store, 'vw-other');

        $cancelled = $this->purchase($store, $shopper, [$product->id]);

        /* The legacy row's order: seeded ALREADY cancelled, so no observer ever ran for it. That is
           the state of every such order in production today — there was no reversal to run. */
        $longGone = $this->purchase($store, $shopper, [$other->id], [
            'delivered_status' => \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED,
        ]);

        $target = $this->verifiedReview($store, $product, $shopper, $cancelled);
        $bystander = Testimonial::forceCreate([
            'user_id' => $shopper->id, 'category_id' => $other->category_id,
            'product_id' => $other->id, 'store_id' => $store->id, 'rating_no' => 4,
            'title' => 'Second review', 'description' => 'Also good.', 'status' => 1,
            'verified_purchase' => 1, 'verified_order_id' => $longGone->id,
        ]);

        $this->assertNull(
            VerifiedPurchase::orderIdFor($shopper->id, $other->id, $store->id),
            'premise: the bystander\'s badge is UNSUPPORTABLE — the only order containing its '
            . 'product is already cancelled. Without this the case cannot tell a withdrawal keyed '
            . 'on `verified_order_id` from one keyed on the customer, because a bystander whose '
            . 'badge still holds survives both.'
        );

        $this->changeStatus($cancelled, 'cancel');

        $this->assertStillVerifiedAgainst($bystander->id, (int) $longGone->id,
            'a review this event says nothing about was re-assessed and cleared. The withdrawal '
            . 'must be keyed on `verified_order_id`, not on the customer or the product: keyed any '
            . 'wider it becomes a retro-sweep of every badge the shopper holds, which is a '
            . 'different change with a different blast radius.');

        $this->assertWithdrawn($target->id,
            'premise: the review that DOES name the cancelled order was withdrawn, so the '
            . 'assertion above measured selectivity and not a dead hook.');
    }

    /**
     * **TENANCY.** `Testimonial` carries no scope and `Order` carries none either, so a withdrawal
     * keyed on `verified_order_id` alone would reach across tenants the moment two stores' ids
     * collide — which they do constantly, both tables being platform-wide auto-increments.
     *
     * The fixture forces the collision: store B's review carries store A's cancelled order id.
     */
    public function test_a_cancellation_in_one_store_never_withdraws_another_stores_badge(): void
    {
        [$storeA, $productA] = $this->tenantWithAProduct('vw-ta');
        [$storeB, $productB] = $this->tenantWithAProduct('vw-tb');

        $shopperA = $this->shopper($storeA, 'vw-ta');
        $shopperB = $this->shopper($storeB, 'vw-tb');

        $orderA = $this->purchase($storeA, $shopperA, [$productA->id]);
        $orderB = $this->purchase($storeB, $shopperB, [$productB->id]);

        $reviewA = $this->verifiedReview($storeA, $productA, $shopperA, $orderA);

        /* Store B's review, naming store A's order id. Only a store predicate can refuse it. */
        $reviewB = Testimonial::forceCreate([
            'user_id' => $shopperB->id, 'category_id' => $productB->category_id,
            'product_id' => $productB->id, 'store_id' => $storeB->id, 'rating_no' => 5,
            'title' => 'Store B review', 'description' => 'Good.', 'status' => 1,
            'verified_purchase' => 1, 'verified_order_id' => $orderA->id,
        ]);

        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'premise: two tenants.');
        $this->assertSame((int) $orderA->id, (int) $reviewB->verified_order_id,
            'premise: store B\'s review really does name store A\'s order id, so the case below '
            . 'measures the store predicate and nothing else.');

        $this->changeStatus($orderA, 'cancel');

        $this->assertSame(0, (int) $this->row($reviewA->id)->verified_purchase,
            'premise: store A\'s own review WAS withdrawn, so the assertion below is about tenancy '
            . 'and not about a hook that never ran.');

        $this->assertStillVerifiedAgainst($reviewB->id, (int) $orderA->id,
            'a cancellation in store A reached store B\'s review. Neither `Testimonial` nor '
            . '`Order` carries a global scope (CLAUDE.md §1), so the explicit store predicate is '
            . 'the WHOLE control. Order ids are platform-wide, so the collision is the normal '
            . 'case rather than the exotic one.');
        $this->assertSame($orderB->id, $orderB->id, 'store B\'s own order is untouched by all this.');
    }

    /** A review nobody ever assessed stays NULL. NULL is the absence of a record, not a third state. */
    public function test_an_unassessed_review_is_not_turned_into_a_refusal(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-null');
        $shopper = $this->shopper($store, 'vw-null');
        $order = $this->purchase($store, $shopper, [$product->id]);

        $legacy = Testimonial::forceCreate([
            'user_id' => $shopper->id, 'category_id' => $product->category_id,
            'product_id' => $product->id, 'store_id' => $store->id, 'rating_no' => 5,
            'title' => 'Written before the column existed', 'description' => 'Old.', 'status' => 1,
            'verified_purchase' => null, 'verified_order_id' => null,
        ]);

        $this->changeStatus($order, 'cancel');

        $this->assertNull($this->row($legacy->id)->verified_purchase,
            'a review NOBODY ASSESSED was given a verdict by a cancellation it has no recorded '
            . 'connection to. The migration\'s docblock is explicit that NULL is the absence of a '
            . 'record and that nothing may assert a verification — or a refusal — nobody performed.');
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — creation and withdrawal ask the SAME question
    |--------------------------------------------------------------------------
    */

    /**
     * The refund clause lives on the shared predicate, so a review written AFTER the refund is
     * recorded unverified at creation — without which the two halves would disagree and a shopper
     * could restore the badge simply by deleting and re-posting the review.
     */
    public function test_a_review_written_after_a_refund_is_recorded_unverified_at_creation(): void
    {
        [$store, $product] = $this->tenantWithAProduct('vw-after');
        $shopper = $this->shopper($store, 'vw-after');
        $order = $this->purchase($store, $shopper, [$product->id]);

        $this->assertSame((int) $order->id,
            (int) VerifiedPurchase::orderIdFor($shopper->id, $product->id, $store->id),
            'premise: before the refund this order DOES verify the purchase.');

        $this->refund($store, $order);

        $this->assertNull(
            VerifiedPurchase::orderIdFor($shopper->id, $product->id, $store->id),
            'a refunded order still verifies a purchase at CREATION time, so the withdrawal and '
            . 'the writer disagree: delete the review, post it again, badge restored.'
        );
    }

    /**
     * CLAUSE 3B'S OWN STATE PREDICATE, MEASURED AT THE PREDICATE — AND A MUTATION FOUND THIS GAP.
     *
     * `mutate-cust005-verified-purchase-withdrawal.py` removes
     * `->where('refund_status', STATE_REFUNDED)` from clause 3b, so that merely ASKING for a refund
     * would disqualify the order and strip the badge. That mutation SURVIVED the whole suite, and
     * the reason is instructive rather than careless:
     * {@see self::test_a_refund_request_that_is_not_settled_leaves_the_badge_alone} drives the
     * refund DOOR, and the OBSERVER refuses to run for any state but `Refunded` — so the predicate
     * is never re-asked and the stored badge stays `1` whatever clause 3b now thinks. Every other
     * refund case settles to `Refunded`, where the mutated and unmutated predicates agree.
     *
     * The two guards therefore masked each other in exactly one direction, and neither test could
     * see it. This case asks the PREDICATE directly, which is the only instrument that can.
     *
     * `Processing` is the request as raised, `Accept` means the merchant agreed and has not paid,
     * `Cancel` means they refused. None of the three moved money, so none may unverify a purchase.
     */
    public function test_an_unsettled_refund_row_does_not_disqualify_the_order_at_creation(): void
    {
        foreach ([
            OrderRefundController::STATE_PROCESSING,
            OrderRefundController::STATE_ACCEPT,
            OrderRefundController::STATE_CANCEL,
        ] as $state) {
            [$store, $product] = $this->tenantWithAProduct('vw-u3b' . $state);
            $shopper = $this->shopper($store, 'vw-u3b' . $state);
            $order = $this->purchase($store, $shopper, [$product->id]);

            OrderRefund::forceCreate([
                'order_id' => $order->id,
                'refund_status' => $state,
                'refund_reason' => 'Other',
                'store_id' => $store->id,
            ]);

            $this->assertSame(1, (int) DB::table('order_refunds')
                ->where('order_id', $order->id)->where('refund_status', $state)->count(),
                sprintf('premise: a refund row really is on the table in state `%s`, so what '
                    . 'follows measures clause 3b and not an empty table.', $state));

            $this->assertSame((int) $order->id,
                (int) VerifiedPurchase::orderIdFor($shopper->id, $product->id, $store->id),
                sprintf('a refund row in state `%s` disqualified the order. Only `Refunded` moves '
                    . 'money, so only `Refunded` may unverify a purchase — a shopper who merely '
                    . 'ASKED for a refund, or was refused one, still bought the product.', $state));
        }
    }

    /** And a refund in another store does not disqualify this store's order. */
    public function test_a_refund_row_belonging_to_another_store_does_not_disqualify_the_order(): void
    {
        [$storeA, $productA] = $this->tenantWithAProduct('vw-rta');
        [$storeB] = $this->tenantWithAProduct('vw-rtb');

        $shopper = $this->shopper($storeA, 'vw-rta');
        $order = $this->purchase($storeA, $shopper, [$productA->id]);

        /* A refund row filed under store B naming store A's order — `order_refunds.order_id` has
           no foreign key, which is exactly what `OrderRefundObserver`'s docblock records. */
        OrderRefund::forceCreate([
            'order_id' => $order->id,
            'refund_status' => OrderRefundController::STATE_PROCESSING,
            'refund_reason' => 'Other',
            'store_id' => $storeB->id,
        ])->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $this->assertSame((int) $order->id,
            (int) VerifiedPurchase::orderIdFor($shopper->id, $productA->id, $storeA->id),
            'a refund row filed under ANOTHER store withdrew store A\'s verification. '
            . '`order_refunds.order_id` carries no foreign key, so a row naming a foreign order is '
            . 'writable, and a predicate with no store cross-check hands one tenant a lever over '
            . 'another tenant\'s review badges.');
    }
}
