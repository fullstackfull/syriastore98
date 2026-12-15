<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use App\Services\RefundPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-143` (a) x `J400` / `GAP-1106` — WHAT THE `net_base` REPRESENTATION ADDS TO A DECISION THAT
 * IS ALREADY THE OWNER'S.
 * =================================================================================================
 *
 * **NO NEW REGISTER ROW, DELIBERATELY, AND THE REASON IS THE POINT.** Censusing the writers of
 * `orders.product_price` for owner ruling §1 Q2 found two that do NOT go through
 * `OrderPriceComponents::productPriceFor()`: `OrderRefundController::CancelRefundStatus()` and
 * `::RefundAmonut()`, which RECOMPUTE the column from `product_json`'s line `final_price` values.
 * That handler is **already carried** by `J400`
 * (`docs/development/phase-4/PHASE-04-J400-SETTLED-RECOMPUTE-DOOR-DIVERGENCE.md`), an extension of
 * `GAP-1106`, which pins both return doors and states plainly that changing what a settled refund
 * writes to `orders.final_price` is reserved to the owner because it is recorded revenue.
 *
 * Raising a second row for the same handler would put the SAME decision in two places and leave two
 * pins to invert when the owner rules — which is the duplicated-figure hazard `CLAUDE.md` records,
 * in the shape of a register row. Owner ruling §1 Q4 says *"Do not absorb unrelated defects into a
 * single closed row"*; it does not say to split one defect across two.
 *
 * **AND THAT DECISION REACHES THE ASSERTION PROSE TOO, which is where it was first broken.** Two
 * messages below minted `GAP-1401` — an id this file had just finished arguing should not exist,
 * and which no register row defined. `CitedGapIdsAreRegisteredTest` caught it and is right to:
 * *"an id is a promise that a row somewhere says what it means"*, so naming one in a failure
 * message commits the register to a row as surely as writing the row would. The fix was to delete
 * the id; the findings here are carried by `GAP-1106` and `J400`, and this file names those.
 *
 * **AND THEN THE NUMBER WAS TAKEN, WHICH IS THE REUSABLE LESSON AND NOT A TIDINESS NOTE.** Within
 * the hour this same lane found an unrelated defect — `orders.coupon_price` recording a discount
 * the server never subtracted — and registered it AS `GAP-1401`. So the id in the two deleted
 * messages now resolves, to something this file is not about: a reader following it would land on
 * a coupon component, not on the refund representation question. An id minted in prose and left
 * unregistered is not merely undefined, it is *available*, and the next writer takes it. That is a
 * stronger reason not to name one than the gate is.
 *
 * **THE COMMENT-READING MEASUREMENT, recorded because it was real at the time even though the
 * paragraph above may now spell the id safely:** that census reads COMMENTS, so the first draft of
 * this note explained the removal with the literal in it and left the gate exactly as red as the
 * citation had — measured here, one run apart. It is the trap `CLAUDE.md` §3 records eight
 * instances of, arriving inside the repair for itself. The literal is tolerable now only because
 * the row exists; while it did not, the note had to describe the id without naming it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE ADDS THAT `J400` DOES NOT STATE
 * -------------------------------------------------------------------------------------------------
 * `J400` measures the two doors' FIGURES (0.00 against 500.00 for one economic event). It does not
 * state the representation question the `net_base` ruling creates, and that question changes what a
 * remedy has to decide:
 *
 *   A cart line's `final_price` is the **gross** figure `Product::ProductPrice()` produced — the
 *   band is inside it, unchanged by `GAP-143` (a), which corrected what is CHARGED and what the
 *   order COLUMNS mean, not the per-line payload the storefront prints. So the recomputation writes
 *   a GROSS sum into the column the ruling defines as *"net merchandise value before separately
 *   recorded tax"*, and then adds `orders.tax_price` to rebuild the total. On the reference order
 *   the kept unit's band is therefore counted twice.
 *
 * **AND THE INSTRUMENT A REVIEWER WOULD REACH FOR IS BLIND TO IT.** `OrderTotalReconciler` answers
 * CLEAN, because the handler builds `final_price` from the four components it is about to store, so
 * the identity holds whatever the components MEAN. That is what this file asserts: without it, the
 * next reader checks the reconciler, sees green, and concludes the path is covered. It is also why
 * the representation half cannot be left to be noticed later — nothing in the suite would notice.
 *
 * **THE REMEDY IS NOT ARITHMETIC AND THIS LANE MAY NOT CHOOSE IT.** Writing the net and REDUCING
 * `tax_price` contradicts `P1-INV-15` (C), which stopped `product_return()` zeroing that column
 * because `RefundIntegrityService`'s ceiling reads it as *the original recorded amount*; writing the
 * net and LEAVING `tax_price` charges the whole original tax on half the goods. One moves a refund
 * ceiling, the other is a VAT question. Owner ruling §1 Q3: *"Do not invent statutory tax
 * obligations — where the actual legal requirement is unknown, isolate that configuration
 * decision."*
 *
 * The figures here are the measurement, not an endorsement. When the owner rules, this case fails
 * with the new figure and is inverted in the same change — the shape
 * `Gap143ShippingTaxOrderTotalsTest` used for `GAP-143` (a) itself, which worked.
 */
class RefundRecomputationRepresentationTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE FIXTURE IS A **CORRECTED** ORDER, which is the premise the whole file rests on: 2 x 100.00
     * of goods under a 10% band with 25.00 of carriage, stored the way `GAP-143` (a) now stores it.
     * `product_json`'s lines are GROSS (110.00 each) because that is what the cart payload holds.
     */
    private function correctedOrder(Store $store, Customer $owner): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'product_price' => 200, 'delivery_price' => 25, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 245,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 1, 'final_price' => 110],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 1, 'final_price' => 110],
            ]),
        ]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        DB::table('order_refund_settings')->insert([
            'name' => RefundPolicy::SHIPPING_DEDUCT, 'is_active' => 1,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'refund-rep-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => \App\Models\User::class,
        ]);
    }

    /** Returns the raw order row after the settlement, read past the `Cachable` model. */
    private function settleOneLine(): object
    {
        [, $store] = $this->tenant();
        $shopper = $this->shopper($store);
        $order = $this->correctedOrder($store, $shopper);

        $requested = $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id, 'product_refund_id' => [501], 'quantity' => [1],
                'return_price' => ['P'], 'product_sub_total' => 110,
                'refund_reason' => 'Other', 'custom_refund_reason' => 'x',
            ]);
        $this->assertNotSame(404, $requested->status(), 'premise: the refund-request route exists');

        $refundId = (int) DB::table('order_refunds')->max('id');
        $this->assertGreaterThan(0, $refundId,
            'premise: the shopper\'s return request was recorded, or nothing below is settled');

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId])
        );
        $this->assertSame(200, $accepted->status(),
            'premise: a Processing refund must be ACCEPTED first. ' . $accepted->getContent());

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => $refundId, 'refund_amount' => '110']),
            $order->id
        );

        $row = DB::table('orders')->where('id', $order->id)->first();
        $this->assertNotNull($row, 'premise: the order row still exists');

        return $row;
    }

    /**
     * THE RECOMPUTED ROW RECONCILES EXACTLY, SO NOTHING IN THE SUITE CAN SEE THE REPRESENTATION.
     *
     * This is the case that justifies the row. `OrderTotalReconciler` is the instrument a reviewer
     * reaches for, and it answers CLEAN here: the handler builds `final_price` from the four
     * components, so the identity holds by construction whatever the components MEAN. Without this
     * case, the next reader checks the reconciler, sees green, and concludes the path is covered.
     */
    public function test_the_recomputed_row_reconciles_while_its_merchandise_contains_its_own_tax(): void
    {
        $row = $this->settleOneLine();

        /*
         * THE REPRESENTATION, STATED AS THE FIGURE THE CODE PRODUCES TODAY. The customer keeps one
         * unit: 110.00 GROSS, i.e. 100.00 of merchandise and 10.00 of tax. Owner ruling §1 Q2's
         * figure is 100.00. `J400`/`GAP-1106` owns the decision; this records what the column says
         * while it is open, and fails with the new figure when it is settled.
         */
        $this->assertSame(110.0, round((float) $row->product_price, 2),
            'THE RECOMPUTED `product_price` IS NO LONGER THE GROSS LINE SUM. If it is now 100.00 '
            . 'the `J400`/`GAP-1106` remedy has landed; invert this case in the same change rather '
            . 'than relaxing it. Measured: ' . $row->product_price);

        $this->assertSame(20.0, round((float) $row->tax_price, 2),
            '`orders.tax_price` is deliberately untouched by the settlement (`P1-INV-15` C) and the '
            . 'refund ceiling reads it as the original recorded amount. If this moved, the remedy '
            . 'reduced it and the ceiling moved with it');

        $sum = round(
            (float) $row->product_price + (float) $row->tax_price
                + (float) $row->delivery_price - (float) $row->coupon_price,
            2
        );

        $this->assertSame(round((float) $row->final_price, 2), $sum,
            'premise: the row reconciles. If it does NOT, the finding is larger than this case '
            . 'describes and the `GAP-1106` row must be widened: product ' . $row->product_price . ' + tax '
            . $row->tax_price . ' + delivery ' . $row->delivery_price . ' - coupon '
            . $row->coupon_price . ' = ' . $sum . ' against final_price ' . $row->final_price);

        $reconciliation = app(\App\Services\OrderTotalReconciler::class)->reconcile([
            'product_price' => (string) $row->product_price,
            'tax_price' => (string) $row->tax_price,
            'delivery_price' => (string) $row->delivery_price,
            'coupon_price' => (string) $row->coupon_price,
        ], (string) $row->final_price);

        $this->assertTrue($reconciliation['matches'] ?? false,
            'THE SHIPPED RECONCILER ANSWERS CLEAN ON A ROW WHOSE `product_price` CONTAINS ITS OWN '
            . 'TAX. That is the point of this case: the instrument a reviewer would reach for is '
            . 'blind to it, because the handler builds the total from the components it is about to '
            . 'store. Answer: ' . json_encode($reconciliation));
    }
}
