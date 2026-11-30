<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `J39`-a/b/c/d — THE OWNER'S RULINGS OF 2026-11-30 (batch five), WHICH COMPLETE THE TAX SLICE.
 * =================================================================================================
 *
 * WHAT THE INDEPENDENT FINANCIAL REVIEW FOUND, and why this file exists rather than another case in
 * `RefundTaxEntitlementTest`. The owner's ruling was *"A full refund **must include** the applicable
 * tax actually paid"* — a requirement on **the refund**. What shipped on 2026-11-30 raised the
 * **ceiling** from 520.00 to 540.00 and changed nothing about what any client sends. Measured end
 * to end on the canonical 540.00 order with the shipping box ticked: **the screen posts `$520.00`
 * — currency symbol and all, because it is the TEXT of a rendered cell — the settlement STORED
 * 520.00, `capped` came back false, and the tax did not come back.**
 *
 * AND THE TEST THAT LOOKED LIKE PROOF PASSED `'540'` STRAIGHT TO THE HANDLER
 * (`RefundTaxEntitlementTest::test_a_full_order_refund_can_now_recover_the_tax_the_customer_paid`),
 * so it proved the ceiling ADMITS 540 — not that a refund RECOVERS the tax. No client posts 540.
 * That is why every case here that is about the figure drives the **screen's own posted shape**:
 * the figure is read out of the rendered cell with the selector the page's own script uses
 * (`$("td.refunded_amount b").text()`), pushed through `updateFinalPrice` exactly as ticking the
 * shipping box does, and only then posted. {@see screenWouldPost()}.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * THE FOUR RULINGS, verbatim, and where each is answered
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `J39`-a *"Complete it: the figure must carry the tax."* — Add the tax term **server-side** so a
 *          full refund's amount INCLUDES the recorded tax, *"rather than relying on a client to
 *          send it."* Answered by {@see \App\Services\RefundIntegrityService::settlementAmount()},
 *          which is where it belongs because it is the only place every door shares and the only
 *          place no client can reach. §A below.
 *
 * `J39`-b *"Clamp against what was actually paid."* — `store_order_financials.paid_amount` replaces
 *          `orders.final_price` as the bound. §B below, including the fallback decision for an
 *          order with no financial row and the measurement behind it.
 *
 * `J39`-c *"Drop tax from the recomputation on a full refund."* — §C below. The **shipping** half of
 *          the same residual is pre-existing and STAYS, by the ruling's own wording, and §C asserts
 *          that it stays rather than leaving it to be noticed.
 *
 * `J39`-d three engineering corrections. §D below.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT MAKES THE CASES HERE DIFFERENT FROM THE TWO FILES THEY JOIN
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   * EVERY MONEY ASSERTION IS READ RAW. `Order` is `Cachable`; `order_refunds` is read through
 *     `DB::table()` for the same reason and because `OrderRefund` IS a scoped model, so a plain
 *     `find()` answers for whichever tenant happened to resolve.
 *   * THE ORDERS ARE **PAID**. `SecurityTestCase::makeOrder()` defaults to `payment_status =
 *     'Unpaid'`, which under `J39`-b means `paid_amount = 0.00` and NOTHING is refundable — the
 *     measured gap the ruling closes. A refund fixture that is not paid for cannot test a refund,
 *     so the fixtures here record the payment, and §B drives the unpaid shape deliberately.
 *   * BOTH PRINCIPALS. `J39`'s original two files drive only `makePlatformAdmin()`, so an
 *     authorization or tenancy regression is invisible to them. §A drives an ordinary merchant
 *     holding `Manage Order Refund Request` as well, and asserts they get the same figure.
 */
class RefundSettlementCarriesTheTaxTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /*
    |--------------------------------------------------------------------------
    | §A — THE FIGURE MUST CARRY THE TAX (J39-a)
    |--------------------------------------------------------------------------
    */

    /**
     * THE CASE THE REVIEW FOUND MISSING, driven through the screen's own posted shape.
     *
     * The merchant ticks "Refund Shipping Amount" and presses the refund button. Nothing on that
     * screen can express the tax: the view has zero editable `refund_amount` inputs and the figure
     * is read out of a rendered cell. So the only place the tax can be added is the server.
     */
    public function test_the_figure_the_screen_posts_comes_back_with_the_tax_included(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, true);

        $this->assertSame('$520.00', $posted,
            'PREMISE, AND IT IS THE FINDING: with the shipping box ticked the screen posts the '
            . 'goods plus the shipping and NOTHING ELSE — currency symbol and all, because the '
            . 'figure is the TEXT of a rendered cell, which is also why '
            . '`RefundIntegrityService::toAmount()` strips anything that is not a digit or a dot. '
            . 'If this figure ever carries the tax, the client changed and the case below is '
            . 'measuring something else.');

        $paid = $this->settle($operator, $order, $refundId, $posted, true);

        $this->assertSame('Refunded', $paid['status'], 'the premise: an offline payment settles');
        $this->assertSame(540.0, (float) $paid['amount'],
            'J39-a: the server must complete the figure the screen posted with the 20.00 of tax '
            . 'the customer actually paid. This answered 520.00 and the tax did not come back.');
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and the STORED figure — what the customer is owed and what the audit trail shows — '
            . 'is the tax-inclusive one. The ceiling alone never moved this number.'
        );
        $this->assertFalse((bool) $paid['capped'],
            'and the merchant is NOT told their figure was reduced: it was completed, not capped');
        $this->assertStringContainsString('tax', (string) $paid['message'],
            'and they are told the tax was added, because a payout that silently grew by 20.00 is '
            . 'as bad as one that silently shrank');
    }

    /** The shipping box unticked: the tax still comes back, the shipping still does not. */
    public function test_a_goods_only_posted_figure_comes_back_with_the_tax_and_not_the_shipping(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);

        $this->assertSame('500', $posted, 'PREMISE: unticked, the screen posts the goods alone');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(520.0, (float) $paid['amount'],
            'the 20.00 of tax is added to the merchant\'s figure; the 20.00 of shipping is NOT, '
            . 'because the merchant did not ask for it. J1 keeps `shiping_deduct` the merchant\'s '
            . 'decision and this change must not quietly make it the server\'s.');
        $this->assertSame(
            520.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
    }

    /**
     * AN INCLUSIVE-TAX ORDER IS NOT COMPLETED, BECAUSE ITS GOODS ALREADY CARRY THE TAX.
     *
     * FOUND BY SELF-REVIEW AFTER THE COMPLETION WAS WRITTEN, and it changed the implementation.
     * The first form added the tax to any positive figure on a whole-order return. On an
     * INCLUSIVE-tax order — a guest basket, where `Cart::cart_list_cookie()` records the tax and
     * does NOT add it to the charge — that is the double refund this slice's own analysis warns
     * about: the 20.00 is already inside the 500.00 of line prices, so a merchant who does not tick
     * the shipping box would have posted 500.00 and had it raised to 520.00, refunding the 20.00 of
     * SHIPPING THEY CHOSE TO KEEP under the name of tax. `shiping_deduct` is the merchant's
     * decision (`J1`) and not the server's.
     *
     * THE SIGNAL IS THE CEILING'S OWN CLAMP. `paid_ceiling_applied` means goods + shipping + tax
     * came to more than the order records as paid, which is exactly the signature of inclusive
     * pricing or an un-prorated coupon — in both, the three components are not a decomposition of
     * the charge, so a figure must not be topped up from them.
     *
     * THE COST, PINNED HERE RATHER THAN ONLY DOCUMENTED: a part-paid EXCLUSIVE order is not
     * completed either (`test_a_partially_paid_order_is_bounded_by_what_actually_arrived` is the
     * ceiling half), so such a refund can fall short of the bound by the clamp's margin. That is
     * the conservative direction.
     */
    public function test_an_inclusive_tax_order_is_not_completed_because_its_goods_already_carry_the_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();

        /* THE INCLUSIVE SIGNATURE: the tax is recorded, and the charge does not include it. */
        $order = $this->paidOrder($store, ['final_price' => 520]);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->assertSame(520.0, $this->paidAmountOf($order),
            'PREMISE: the customer was charged — and paid — 520.00, not 540.00');

        /* RAW: `Order` is `Cachable` and the storefront request has just rewritten the lines. */
        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertTrue($entitlement['paid_ceiling_applied'],
            'PREMISE: the components (540.00) exceed what was paid (520.00), so the clamp bit — '
            . 'which is the signal the completion reads');
        $this->assertSame(520.0, $entitlement['limit']);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);
        $this->assertSame('500', $posted, 'PREMISE: the merchant keeps the shipping');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(500.0, (float) $paid['amount'],
            'the goods already gave the tax back, so nothing is added — 520.00 here would be the '
            . 'shipping refunded under the name of tax');
        $this->assertSame(
            500.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
        $this->assertStringNotContainsString('tax', (string) $paid['message'],
            'and the merchant is not told a tax was added when none was');
    }

    /** A PARTIAL return must not acquire tax — the predicate is the ceiling's own. */
    public function test_a_partial_return_acquires_no_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedPartialReturn($store, $order);

        $posted = $this->screenWouldPost($operator, $order, $refundId, false);

        $this->assertSame('100', $posted, 'PREMISE: one unit of Alpha came back, worth 100.00');

        $paid = $this->settle($operator, $order, $refundId, $posted, false);

        $this->assertSame(100.0, (float) $paid['amount'],
            'PARTIAL-REFUND ACCOUNTING PRESERVED: the owner scoped the tax arm to a FULL refund, '
            . 'and `whole_order_returned` — the same predicate the shipping arm already uses — is '
            . 'what decides it. A partial return that acquired 20.00 of tax would be refunding '
            . 'tax on goods the customer still has.');
        $this->assertSame(
            100.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
        $this->assertStringNotContainsString('tax', (string) $paid['message']);
    }

    /**
     * THE COMPLETION'S OWN PREDICATE, DRIVEN AT THE SEAM — AND THIS CASE EXISTS BECAUSE A MUTATION
     * SURVIVED WITHOUT IT.
     *
     * `settlementAmount()` adds the tax only `if ($amount > 0 && $wholeOrder && $tax > 0)`. Deleting
     * `$wholeOrder` from that condition SURVIVED `test_a_partial_return_acquires_no_tax` above,
     * because the ceiling withholds the tax on a partial return anyway — `tax` is already 0.00, so
     * the two checks cannot disagree through the door and the guard was unobservable. CLAUDE.md's
     * skill names exactly that shape: *"a check that can never disagree with the one before it is a
     * trap, not depth: it cannot fail a test."*
     *
     * The honest answer is not to weaken the mutation but to ask what input makes them disagree, and
     * then to drive it. `settlementAmount()` is PUBLIC and takes the entitlement as an array, so the
     * input is a partial entitlement carrying a tax figure — which is precisely the shape that
     * arrives the day anyone prorates tax across a partial return, a change the ceiling's own
     * docblock says has to be re-decided rather than inherited. The guard is what makes the owner's
     * scoping survive that day, and this case is what makes the guard real.
     */
    public function test_the_completion_refuses_a_tax_arm_a_partial_entitlement_should_not_carry(): void
    {
        $service = app(RefundIntegrityService::class);

        $partialWithATaxFigure = [
            'limit' => 200.0,
            'basis' => RefundIntegrityService::BASIS_GOODS,
            'goods' => 100.0,
            'shipping' => 0.0,
            'tax' => 20.0,
            'order_total' => 540.0,
            'whole_order_returned' => false,
            'tax_source' => RefundIntegrityService::TAX_SOURCE_RECORDED,
            'bound' => RefundIntegrityService::BOUND_PAID_AMOUNT,
            'bound_amount' => 540.0,
            'paid_ceiling_applied' => false,
        ];

        $settled = $service->settlementAmount('100', $partialWithATaxFigure);

        $this->assertSame(100.0, $settled['amount'],
            'the owner scoped the tax to a FULL refund, and the completion must honour that from '
            . 'its own arguments rather than relying on the ceiling having zeroed the tax for it');
        $this->assertSame(0.0, $settled['tax_added']);

        /* The control, on the same figures with the predicate flipped, so the case cannot pass by
           refusing every completion. */
        $whole = $service->settlementAmount('100', ['whole_order_returned' => true] + $partialWithATaxFigure);

        $this->assertSame(120.0, $whole['amount'], 'and a WHOLE-order entitlement is completed');
        $this->assertSame(20.0, $whole['tax_added']);
    }

    /**
     * A FIGURE THAT ALREADY CARRIES THE TAX IS NOT TOPPED UP TWICE, and is not reported as capped.
     *
     * No client posts this today — but `RefundTaxEntitlementTest` does, the API could, and a
     * completion that blindly added the tax would store 560.00 or report a reduction that did not
     * happen. The ceiling bounds the sum; this case is what says so.
     */
    public function test_a_figure_that_already_carries_the_tax_is_neither_topped_up_nor_capped(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $paid = $this->settle($operator, $order, $refundId, '540', true);

        $this->assertSame(540.0, (float) $paid['amount'], 'the sum is bounded by the ceiling');
        $this->assertFalse((bool) $paid['capped'],
            'and `capped` must stay FALSE: the merchant asked for exactly their entitlement, and a '
            . '"your amount was reduced" sentence here would be the GAP-316 failure mode — a '
            . 'confidently wrong message about a figure that was never reduced.');
    }

    /** A SIGNED REQUEST STAYS REFUSED. The tax completion must not turn 0.00 into a payout. */
    public function test_a_signed_request_is_still_refused_and_does_not_become_a_tax_refund(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $refused = $this->settleRaw($operator, $order, $refundId, '-500', false);

        $this->assertSame(422, $refused->status(),
            'RefundIntegrityService::toAmount() refuses a sign rather than reproducing the '
            . 'controller regex that turns -500 into 500');
        $this->assertSame(
            0.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and NOTHING is stored. A completion that added the tax to a refused 0.00 would turn '
            . 'a refusal into a 20.00 payout — which is the one way this change could invent money.'
        );
    }

    /** The audit row must say how much of the payout the server added. */
    public function test_the_audit_row_records_the_tax_the_server_added(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, $this->screenWouldPost($operator, $order, $refundId, true), true);

        $values = json_decode((string) DB::table('audit_logs')
            ->where('action', 'refund.settled')->orderByDesc('id')->value('new_values'), true);

        $this->assertSame(540.0, (float) ($values['refund_amount'] ?? 0));
        $this->assertSame('$520.00', (string) ($values['requested_amount'] ?? ''),
            'THE ROW KEEPS WHAT THE CLIENT ACTUALLY POSTED, byte for byte -- currency symbol and '
            . 'all, because the screen posts the TEXT of a cell. That is what makes the completion '
            . 'visible to a reviewer, and it is also the evidence that no client sends a '
            . 'tax-inclusive figure.');
        $this->assertSame(20.0, (float) ($values['tax_added'] ?? 0),
            'J39-a: the server moved the figure, so the audit row has to record BY HOW MUCH. '
            . 'Without this, a payout 20.00 larger than the request is indistinguishable from a '
            . 'merchant who typed 540.');
    }

    /**
     * THE SAME FIGURE FOR AN ORDINARY MERCHANT.
     *
     * `J39`'s own two files drive only the platform operator, whom `isAbleTo()` REFUSES and who is
     * admitted by the operator limb instead — so neither can see an authorization regression. This
     * one holds `Manage Order Refund Request` and nothing else.
     */
    public function test_a_merchant_holding_the_permission_gets_the_same_completed_figure(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $posted = $this->screenWouldPost($merchant, $order, $refundId, true);
        $paid = $this->settle($merchant, $order, $refundId, $posted, true);

        $this->assertSame(540.0, (float) $paid['amount']);
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | §A2 — THE MERCHANT CAN SEE WHAT THEY ARE PAYING OUT, IN BOTH LANGUAGES
    |--------------------------------------------------------------------------
    */

    /**
     * The screen had **zero** occurrences of `tax` (case-insensitive), measured, which is why a
     * merchant could not cause the tax to be refunded and could not see that it would be.
     */
    public function test_the_refund_screen_shows_the_tax_it_will_pay_out_in_english(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $html = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('Tax paid', $html,
            'the merchant must be able to SEE the tax component of what they are paying out; the '
            . 'screen named it nowhere at all');
        $this->assertStringContainsString('20.00', $html, 'and with the figure');
        $this->assertStringContainsString('540.00', $html,
            'and the total that will actually leave the business');
    }

    public function test_the_refund_screen_shows_the_tax_it_will_pay_out_in_arabic(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        app()->setLocale('ar');

        $html = $this->renderScreen($operator, $order);

        $this->assertStringContainsString('الضريبة المدفوعة', $html,
            'an Arabic merchant must not be shown the English sentence while every sibling row on '
            . 'the same card is Arabic — the exact defect RefusalReasonsAreTranslatedTest exists '
            . 'for, one screen along');
        $this->assertStringNotContainsString('Tax paid', $html,
            'and the English string must not render beside it');
    }

    /*
    |--------------------------------------------------------------------------
    | §B — THE BOUND IS WHAT WAS ACTUALLY PAID (J39-b)
    |--------------------------------------------------------------------------
    */

    /**
     * THE MEASURED GAP: a delivered, `Unpaid`, `cod` order admitted 540.00 while `paid_amount` was
     * 0.00, and neither refund door read `payment_status` anywhere.
     */
    public function test_a_delivered_but_unpaid_cod_order_can_no_longer_be_refunded(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->unpaidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->assertSame(0.0, $this->paidAmountOf($order),
            'PREMISE: the financial row records that nothing has been collected on this order');

        $refused = $this->settleRaw($operator, $order, $refundId, '540', true);

        $this->assertSame(422, $refused->status());
        $this->assertStringContainsString('recorded as paid', (string) $refused->getContent(),
            'GAP-316\'S RULE, WHICH IS THE WHOLE DIFFICULTY OF THIS ARM: the sentence must name '
            . 'the REAL cause. "This refund request records no returned goods with any value" and '
            . '"this order\'s total is not a positive amount" are both FALSE for a 540.00 order '
            . 'whose goods came back, and a merchant told either tries a smaller figure and is '
            . 'refused identically. Response: ' . $refused->getContent());
        $this->assertSame(
            0.0,
            (float) DB::table('order_refunds')->where('id', $refundId)->value('refund_amount'),
            'and no money figure is recorded'
        );
        $this->assertSame(
            'Accept',
            (string) DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund is left approved-not-settled, so recording the payment and refunding '
            . 'afterwards is still open to the merchant'
        );
    }

    /** `partially_paid`: the bound is the part that arrived, not the order's total. */
    public function test_a_partially_paid_order_is_bounded_by_what_actually_arrived(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'partially_paid',
            'paid_amount' => 300.00,
            'remaining_amount' => 240.00,
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(300.0, $limit['limit'],
            '"Never refund more than the eligible amount actually paid." 500.00 of goods, 20.00 of '
            . 'shipping and 20.00 of tax came to 540.00, and 300.00 is what the customer paid.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
        $this->assertTrue($limit['paid_ceiling_applied']);
        $this->assertSame(RefundIntegrityService::BOUND_PAID_AMOUNT, $limit['bound']);
        $this->assertSame(300.0, $limit['bound_amount']);
    }

    /**
     * THE FALLBACK DECISION, AND THE TENSION THE RULING NAMES.
     *
     * *"Must fail closed for an order with no financial row **without** refusing legitimate refunds
     * on historical ones."* Those pull opposite ways, and this is the deliberate resolution:
     *
     *   * A ROW THAT SAYS NOTHING WAS PAID → nothing is refundable. That is the fail-closed half,
     *     and it is where the measured gap actually lives (the case above).
     *   * NO ROW AT ALL → the order's own recorded total, which is exactly the bound that shipped
     *     before this change. LOGGED, and reported through `bound` so an audit row says which
     *     bound applied.
     *
     * WHY, MEASURED: `store_order_financials` is created by `OrderObserver::created` →
     * `OrderFinancialService::createForOrder()` and by nothing else, the table's own migration is
     * dated 2026-11-02 and BACKFILLS NOTHING, and that observer SWALLOWS its own failure
     * (P4-F032 — a store with no wallet row lost the ledger entry permanently). So "no row" is not
     * a tampering shape, it is **every order older than the table** plus every order whose
     * observer threw. Refusing those would refuse a legitimate refund on a real, paid, historical
     * order — the one failure direction the null-permissive posture exists to avoid, and the
     * direction the owner's own sentence forbids.
     */
    public function test_an_order_with_no_financial_row_keeps_the_bound_that_shipped_before(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->delete();

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(540.0, $limit['limit'],
            'the historical carve-out: the ceiling is the three components, bounded by the order\'s '
            . 'own recorded total exactly as before J39-b');
        $this->assertSame(RefundIntegrityService::BOUND_ORDER_TOTAL, $limit['bound']);
        $this->assertSame(540.0, $limit['bound_amount']);
        $this->assertFalse($limit['paid_ceiling_applied'], 'and the bound did not bite');
    }

    /**
     * THE FALLBACK ARMS ARE BOUNDED TOO, which is the half a reviewer finds first.
     *
     * `refundEntitlementLimit()` has a null-permissive fallback for an order whose lines record
     * nothing — it answers the ORDER TOTAL. If the paid bound applied only to the computed ceiling,
     * an unpaid order with unreadable lines would still admit its whole total, and a bound any
     * shape can walk round is not a bound.
     */
    public function test_the_order_total_fallback_is_bounded_by_what_was_paid_as_well(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->unpaidOrder($store, ['product_json' => 'not json at all']);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(0.0, $limit['limit'],
            'the fallback is null-permissive about the LINES, not about the money: nothing was '
            . 'paid, so nothing may be refunded whatever the lines say');
        $this->assertSame(RefundIntegrityService::BASIS_NOTHING_PAID, $limit['basis'],
            'and the basis names the real cause, so the controller can choose the right sentence');
    }

    /** PREMISE: no refund path writes `paid_amount`, which is what makes it usable as the bound. */
    public function test_premise_no_refund_path_writes_the_paid_amount(): void
    {
        $writers = [];
        $files = 0;

        /*
         * KEYED ON THE WRITE, NOT ON THE SPELLING, and the first form of this census was keyed on
         * the spelling: a bare `'paid_amount' =>` search reported `StoreFinanceController` as a
         * writer, where the occurrence is an `AuditLog::record()` FIELD carrying the value for a
         * reader. CLAUDE.md records that failure repeatedly. So each `store_order_financials`
         * statement is read, and only one that hands the column to `update()`/`insert()` counts.
         */
        foreach ($this->phpFilesUnderApp() as $relative) {
            $files++;
            $code = $this->sourceWithoutComments($relative);
            $offset = 0;

            while (($at = strpos($code, "table('store_order_financials')", $offset)) !== false) {
                $statement = substr($code, $at, 2000);
                $offset = $at + 1;

                if (preg_match("/->(update|insert|insertGetId)\(\s*\[[^\]]*'paid_amount'\s*=>/s", $statement)) {
                    $writers[$relative] = true;
                }
            }
        }

        $this->assertGreaterThan(200, $files, 'PREMISE: the census really walked app/');

        $this->assertSame(
            ['app/Services/OrderFinancialService.php'],
            array_keys($writers),
            'ONE FILE writes `paid_amount`, and it is the payment ledger — `createForOrder()` '
            . 'behind its own `$exists` guard, `markFinancialAsPaid()` when a payment is '
            . 'confirmed, and `markFinancialAsUnpaid()` when one is reversed. If a REFUND path '
            . 'ever writes this column, the bound becomes a figure the refund workflow can move '
            . 'and this whole arm has to be re-decided. Found: ' . implode(', ', array_keys($writers))
        );

        /* And the refund path's own ledger write, by what it contains and what it does not. */
        $reversal = $this->sourceWithoutComments('app/Services/OrderEntitlementReversal.php');
        $at = strpos($reversal, "table('store_order_financials')");

        $this->assertNotFalse($at, 'PREMISE: the refund path still writes the financial row at all');

        $block = substr($reversal, $at, 1200);

        $this->assertStringContainsString("'payment_status' => \$reason", $block,
            'the reversal moves the STATE');
        $this->assertStringNotContainsString('paid_amount', $block,
            'and deliberately preserves `paid_amount` (P4-F124), which is what makes it a bound a '
            . 'refund cannot move. A settled refund that zeroed it would make a second refund '
            . 'impossible to bound and this clamp self-referential.');
    }

    /**
     * PREMISE, AND THE MEASUREMENT BEHIND THE FALLBACK: an order created through the product gets a
     * financial row, so a missing row means a historical order rather than an ordinary one.
     */
    public function test_premise_an_order_created_through_the_product_gets_a_financial_row(): void
    {
        [, $store] = $this->makeTenant();

        $missing = 0;

        for ($i = 0; $i < 20; $i++) {
            $order = $this->makeOrder($store, [
                'payment_status' => $i % 2 === 0 ? 'Paid' : 'Unpaid',
                'final_price' => 100 + $i,
            ]);

            if (! DB::table('store_order_financials')->where('order_id', $order->id)->exists()) {
                $missing++;
            }
        }

        $this->assertSame(0, $missing,
            '20 of 20 orders written through the model got a financial row, so the no-row shape is '
            . 'not produced by the ordinary path. The reachable causes are an order older than the '
            . '2026-11-02 migration (which backfills nothing) and an observer that threw and was '
            . 'swallowed — both historical, which is what the fallback is for.');
    }

    /*
    |--------------------------------------------------------------------------
    | §C — THE SETTLEMENT'S OWN RECOMPUTATION DROPS THE TAX ON A FULL REFUND (J39-c)
    |--------------------------------------------------------------------------
    */

    /**
     * MEASURED BEFORE THIS CHANGE: the platform pays 540.00 and leaves `orders.final_price` at
     * **40.00** — exactly delivery + tax — because the recomputation adds `tax_price` back.
     *
     * `orders.final_price` is read as revenue by `Support\Metrics\GrossMerchandiseValue`,
     * `Support\Metrics\PlatformAnalyticsFigures`, `Customer::total_spend()`,
     * `ActivityLog::totalspend()`, `Support\TopSellersByRevenue`, `CustomerDataTable` and
     * `ReportController`, so a fully refunded order was still contributing its tax to every one of
     * them. The SHIPPING half stays, by the ruling's own wording.
     */
    public function test_a_full_refund_no_longer_leaves_the_tax_in_the_order_total(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, $this->screenWouldPost($operator, $order, $refundId, true), false);

        $stored = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(20.0, (float) $stored->final_price,
            'J39-c: the recomputation must stop adding the 20.00 of tax back into a fully refunded '
            . 'order\'s total. This read 40.00.');
        $this->assertSame(20.0, (float) $stored->tax_price,
            'AND THE RECORDED TAX ITSELF IS UNTOUCHED. P1-INV-15 (C) stopped `product_return()` '
            . 'zeroing this column, and it is the source the ceiling reads; dropping the tax from '
            . 'the TOTAL must not become zeroing the tax.');
        $this->assertSame(0.0, (float) $stored->product_price,
            'and the goods are gone from the total, as before');
    }

    /** THE SHIPPING RESIDUAL IS PRE-EXISTING AND STAYS — asserted, not assumed. */
    public function test_the_shipping_half_of_the_residual_is_left_exactly_as_it_was(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedWholeOrderReturn($store, $order);

        $this->settle($operator, $order, $refundId, '540', false);

        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'the shipping column is untouched'
        );
        $this->assertSame(
            20.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'and the 20.00 of shipping is STILL in the recomputed total. The owner\'s wording '
            . 'scopes J39-c to the tax; widening it to the shipping would be engineering writing a '
            . 'money rule, which is the one thing this slice must not do.'
        );
    }

    /** A PARTIAL refund still recomputes WITH the tax, because the order still carries taxed goods. */
    public function test_a_partial_refund_still_recomputes_with_the_tax(): void
    {
        [$operator, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store);
        $refundId = $this->acceptedPartialReturn($store, $order);

        $this->settle($operator, $order, $refundId, '100', false);

        $this->assertSame(
            440.0,
            (float) DB::table('orders')->where('id', $order->id)->value('final_price'),
            'the lines still worth 400.00, plus 20.00 of shipping and the 20.00 of tax the '
            . 'customer paid on the goods they KEPT. Dropping the tax here would under-report the '
            . 'revenue of an order that is still largely alive.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | §D — THE THREE CLEANUPS (J39-d)
    |--------------------------------------------------------------------------
    */

    /**
     * (a) THE CLAMP COMPARED RAW DOUBLES AND FIRED ON A BINARY REPRESENTATION DIFFERENCE.
     *
     * MEASURED over 40,000 consistent synthetic orders — orders whose recorded total IS the exact
     * decimal sum of their three components — the raw comparison fired on **14.40%** of them
     * (5,760), largest spurious reduction **9.095e-13**. No money moves at that size, but each one
     * writes `cap_basis = amount_actually_paid` into `audit_logs` and emits a warning naming three
     * causes that apply to NONE of them, and that warning is the control's only observability.
     * In cents the same 40,000 fire **0** times.
     *
     * The triple below is one of the 5,760, chosen to look like real money: 499.00 of goods, 19.07
     * of shipping, 19.07 of tax, recorded total 537.14, float sum 537.1400000000001.
     */
    public function test_the_bound_does_not_fire_on_a_binary_representation_difference(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->paidOrder($store, [
            'product_price' => 499.00, 'delivery_price' => 19.07, 'tax_price' => 19.07,
            'coupon_price' => 0, 'final_price' => 537.14,
        ], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 1, 'refunded_value' => 499.00],
        ]);

        $this->assertTrue(
            499.00 + 19.07 + 19.07 > 537.14,
            'PREMISE: in raw doubles this sum really does exceed the total, which is what made the '
            . 'clamp fire. If this ever stops being true the case is measuring nothing.'
        );

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertFalse($limit['paid_ceiling_applied'],
            'the components agree with the total to the cent, so nothing was paid over and the '
            . 'clamp must not report that it bit');
        $this->assertSame(RefundIntegrityService::BASIS_GOODS_SHIPPING_AND_TAX, $limit['basis'],
            'and the basis stays the one that actually applied. `amount_actually_paid` here is a '
            . 'false financial record in audit_logs.');
        $this->assertSame(537.14, round($limit['limit'], 2));
    }

    /**
     * (b) THE BOUND APPLIES TO A PARTIAL RETURN TOO, AND THAT IS DELIBERATE.
     *
     * The docblocks and the two existing test files present the clamp as whole-order-only, because
     * that is where the tax and shipping arms live. It is not: the bound is on the AMOUNT, not on
     * the arms, and a partial return whose returned goods are worth more than the customer paid is
     * reachable — a prior return having written the total down is the ordinary way to get there.
     * Documented and pinned rather than left to be discovered by a merchant.
     */
    public function test_the_bound_applies_to_a_partial_return_too(): void
    {
        [, $store] = $this->operatorWhoMayRefund();

        $order = $this->paidOrder($store, [
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 50,
        ], [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ]);

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($order);

        $this->assertSame(50.0, $limit['limit'],
            'the returned goods are worth 100.00 and the customer paid 50.00. "Never refund more '
            . 'than the eligible amount actually paid" is not scoped to full refunds.');
        $this->assertSame(RefundIntegrityService::BASIS_AMOUNT_PAID, $limit['basis']);
        $this->assertFalse($limit['whole_order_returned'],
            'PREMISE: this is a PARTIAL return, so the case is about the bound and not the arms');
        $this->assertSame(0.0, $limit['tax'], 'and it acquires no tax');
    }

    /**
     * (c) `TAX_WITHHELD_UNREADABLE` WAS DEAD ON THE LIVE PATH, AND NOW IT IS NOT.
     *
     * `Order::$casts` carries `'tax_price' => 'float'`, so the cast ran before `is_numeric()` and a
     * stored `'20.00abc'` reached the ceiling as **20.00** — a guess about a money column, from the
     * method whose own docblock said withholding was "the whole point". The test and the MySQL
     * harness both exercised a `DB::table()` stdClass, which the live caller never passes.
     *
     * The ceiling now reads the RAW stored attribute for a persisted model, which is also the
     * literal reading of *"use the original recorded order amounts"*.
     */
    public function test_an_unreadable_recorded_tax_is_withheld_through_the_live_caller(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $order = $this->paidOrder($store, [], [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ]);

        DB::table('orders')->where('id', $order->id)->update(['tax_price' => '20.00abc']);

        (new Order())->flushCache();
        $reloaded = Order::find($order->id);

        $this->assertSame(20.0, $reloaded->tax_price,
            'PREMISE: the cast still hands a reader 20.00 for this value, which is exactly why the '
            . 'branch was unreachable');
        $this->assertSame('20.00abc', $reloaded->getRawOriginal('tax_price'),
            'PREMISE: and the raw stored bytes are still available to the one reader that must not '
            . 'guess');

        $limit = app(RefundIntegrityService::class)->refundEntitlementLimit($reloaded);

        $this->assertSame(RefundIntegrityService::TAX_WITHHELD_UNREADABLE, $limit['tax_source'],
            'an unreadable money figure is withheld and SAID, from the live caller\'s own shape');
        $this->assertSame(0.0, $limit['tax']);
        $this->assertSame(520.0, $limit['limit'], 'the goods and the shipping are unaffected');
    }

    /*
    |--------------------------------------------------------------------------
    | THE INVARIANT AN INDEPENDENT FINANCIAL REVIEW SHOULD ATTACK FIRST
    |--------------------------------------------------------------------------
    */

    /**
     * **NO BRANCH OF THE COMPLETION CAN PAY OUT MORE THAN THE ORDER RECORDS AS PAID.**
     *
     * `RefundTaxEntitlementTest::test_a_recorded_total_is_always_an_upper_bound_on_the_ceiling`
     * asserts the same shape for the CEILING. This asserts it for the FIGURE THAT IS SETTLED, which
     * is the thing `J39`-a changed and the thing a reviewer actually cares about: the ceiling moving
     * is harmless if the stored amount is bounded, and a completion that could step over the bound
     * would be this slice introducing the defect it exists to close.
     *
     * DRIVEN WITH A HUGE REQUEST, so the cap bites on every row AND the completion is attempted on
     * top of the capped figure — the two interacting is the only way an overshoot could happen.
     *
     * The table is one row per shape the bound resolves to, not a sample: paid in full, part-paid,
     * nothing paid, no ledger row, a ledger row that states a payment but records no amount, a
     * whole-order return, a partial one, and the inclusive-tax and couponed shapes where the
     * components exceed the charge.
     */
    public function test_no_branch_settles_more_than_the_order_records_as_paid(): void
    {
        [, $store] = $this->operatorWhoMayRefund();
        $service = app(RefundIntegrityService::class);

        $whole = [
            ['product_id' => 501, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 3, 'refunded_value' => 300.0],
            ['product_id' => 502, 'qty' => 0, 'final_price' => 0.0, 'refunded_qty' => 2, 'refunded_value' => 200.0],
        ];
        $partial = [
            ['product_id' => 501, 'qty' => 2, 'final_price' => 200.0, 'refunded_qty' => 1, 'refunded_value' => 100.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];
        $noCounters = [
            ['product_id' => 501, 'qty' => 3, 'final_price' => 300.0],
            ['product_id' => 502, 'qty' => 2, 'final_price' => 200.0],
        ];

        /* label => [paid?, total, coupon, lines, drop the ledger row?, ledger state override] */
        $cases = [
            'paid in full, whole order' => [true, 540, 0, $whole, false, null],
            'paid in full, partial' => [true, 540, 0, $partial, false, null],
            'paid in full, no counters' => [true, 540, 0, $noCounters, false, null],
            'paid in full, unreadable lines' => [true, 540, 0, 'not json at all', false, null],
            'inclusive tax (components exceed the charge)' => [true, 520, 0, $whole, false, null],
            'couponed (lines stored pre-coupon)' => [true, 490, 50, $whole, false, null],
            'part-paid' => [true, 540, 0, $whole, false, ['payment_status' => 'partially_paid', 'paid_amount' => 300.00]],
            'nothing paid' => [false, 540, 0, $whole, false, null],
            'no ledger row at all' => [true, 540, 0, $whole, true, null],
            'ledger states paid but records no amount' => [true, 540, 0, $whole, false, ['payment_status' => 'paid', 'paid_amount' => 0.00]],
        ];

        $admitted = 0;

        foreach ($cases as $label => [$paid, $total, $coupon, $lines, $dropRow, $override]) {
            $order = $this->anOrder($store, [
                'payment_status' => $paid ? 'Paid' : 'Unpaid',
                'final_price' => $total,
                'coupon_price' => $coupon,
                'product_json' => is_string($lines) ? $lines : json_encode($lines),
            ], null);

            if ($dropRow) {
                DB::table('store_order_financials')->where('order_id', $order->id)->delete();
            } elseif ($override !== null) {
                DB::table('store_order_financials')->where('order_id', $order->id)->update($override);
            }

            /* RAW, because `Order` is `Cachable` and the ledger row was just rewritten. */
            $entitlement = $service->refundEntitlementLimit(
                DB::table('orders')->where('id', $order->id)->first()
            );

            $settled = $service->settlementAmount('9999999', $entitlement);

            $bound = (float) $entitlement['bound_amount'];

            if ($bound > 0) {
                $this->assertLessThanOrEqual(
                    (int) round($bound * 100),
                    (int) round($settled['amount'] * 100),
                    $label . ': the SETTLED figure exceeded what the order records as paid ('
                    . $settled['amount'] . ' against ' . $bound . '). The ceiling moving is '
                    . 'harmless; this is not.'
                );
            } else {
                $this->assertSame(
                    0.0,
                    $settled['amount'],
                    $label . ': with no figure to bound by, the only safe answer is nothing — and '
                    . 'the goods-and-shipping ceiling for an order with NO recorded total is the '
                    . 'one documented exception, which this table does not contain.'
                );
            }

            $this->assertGreaterThanOrEqual(0.0, $settled['amount'],
                $label . ': and no branch turns a refund into a charge');

            if ($settled['amount'] > 0) {
                $admitted++;
            }
        }

        $this->assertCount(10, $cases, 'premise: every shape the bound resolves to is in the table');
        $this->assertGreaterThanOrEqual(8, $admitted,
            'THE OTHER HALF, so the invariant cannot be satisfied by refusing everything: at least '
            . 'eight of the ten shapes must still admit a positive refund. Only "nothing paid" is '
            . 'meant to answer 0.00. Admitted: ' . $admitted);
    }

    /*
    |--------------------------------------------------------------------------
    | §E — THE FIGURES THE DOCUMENTS QUOTE ABOUT THESE FILES
    |--------------------------------------------------------------------------
    */

    /**
     * A DUPLICATED FIGURE IS ONLY SAFE IF SOMETHING CHECKS IT, and this one was not.
     *
     * `MASTER-PLAN-GAP-REGISTER.md` and `OWNER-DECISION-PACKAGE.md` both quoted
     * `RefundTaxEntitlementTest` as **19 cases**. The file had **22**: it was 19 at one commit and
     * three cases arrived in a later one that touched neither document -- while that commit's own
     * message quoted this very rule. Exactly the shape of the eleven stale docblocks CLAUDE.md
     * records for the model-caching census.
     *
     * KEYED ON THE FILE RATHER THAN ON A NUMBER, so it cannot be satisfied by editing the test.
     * Every `(N cases` either document writes beside one of these class names must equal the cases
     * that class actually declares, and the whole assertion is refused if it found no figures at
     * all -- a regex that matches nothing passes every loop over it.
     */
    public function test_the_documents_quote_the_real_case_counts(): void
    {
        $classes = [
            'RefundCapBasisTest',
            'RefundTaxEntitlementTest',
            'RefundSettlementCarriesTheTaxTest',
        ];

        $measured = [];

        foreach ($classes as $class) {
            $source = (string) file_get_contents(base_path('tests/Feature/Commerce/' . $class . '.php'));

            /* Both spellings this tree uses: a `test_`-prefixed method and a `#[Test]` attribute. */
            preg_match_all('/public function (test_\w+)/', $source, $prefixed);
            preg_match_all('/#\[Test\][\s\S]{0,200}?public function (\w+)/', $source, $attributed);

            $cases = array_unique(array_merge($prefixed[1], $attributed[1]));

            $this->assertGreaterThan(4, count($cases), $class . ': the case census read almost nothing');

            $measured[$class] = count($cases);
        }

        $this->assertSame(
            ['RefundCapBasisTest' => 16, 'RefundTaxEntitlementTest' => 22, 'RefundSettlementCarriesTheTaxTest' => 25],
            $measured,
            'THE CASE COUNTS MOVED. That is allowed -- but the two documents quote them, so they '
            . 'have to move together, and this line is where a reader is told to go and change '
            . 'them. Measured: ' . json_encode($measured)
        );

        $quoted = 0;

        foreach (['docs/development/MASTER-PLAN-GAP-REGISTER.md', 'docs/development/OWNER-DECISION-PACKAGE.md'] as $document) {
            $text = (string) file_get_contents(base_path($document));

            foreach ($measured as $class => $cases) {
                preg_match_all('/' . $class . '`?\s*\((\d+) cases/', $text, $found);

                foreach ($found[1] as $figure) {
                    $quoted++;

                    $this->assertSame(
                        $cases,
                        (int) $figure,
                        $document . ' says ' . $class . ' has ' . $figure . ' cases; it has '
                        . $cases . '. The documents are the owner\'s record of what the evidence '
                        . 'is, so a stale figure there is a stale claim about a money path.'
                    );
                }
            }
        }

        $this->assertGreaterThanOrEqual(4, $quoted,
            'PREMISE: the documents really do quote these figures. A regex that matched nothing '
            . 'would make every assertion above vacuous, which is how the 19 survived.');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function operatorWhoMayRefund(): array
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        $this->shippingRefundIsOffered($store);
        $this->catalogue($store);

        return [$operator, $store];
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWhoMayRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $merchant->current_store = $store->id;
        $merchant->plan_id = $this->planWithShipping()->id;
        $merchant->save();

        $this->shippingRefundIsOffered($store);
        $this->catalogue($store);

        return [$merchant->fresh(), $store];
    }

    /** The plan has to charge for shipping before the screen renders the shipping box at all. */
    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Shipping plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Lifetime',
            /* NOT NULL and no default, both of them. */
            'themes' => json_encode(['stylique']),
            'storage_limit' => '1000',
            'shipping_method' => 'on',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    /** And the store has to have `shiping_deduct` switched on. */
    private function shippingRefundIsOffered(Store $store): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** `show()` resolves every returned line to a `Product`, so the rows have to exist. */
    private function catalogue(Store $store): void
    {
        foreach ([501 => 'Alpha', 502 => 'Beta'] as $id => $name) {
            if (DB::table('products')->where('id', $id)->exists()) {
                continue;
            }

            DB::table('products')->insert([
                'id' => $id, 'name' => $name,
                'slug' => strtolower($name) . '-' . $this->uniqueFixtureRef(),
                'product_stock' => 10, 'variant_product' => 0, 'track_stock' => 1,
                'store_id' => $store->id, 'created_by' => $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * The canonical 540.00 order — 500 goods + 20 delivery + 20 tax — RECORDED AS PAID, so
     * `store_order_financials.paid_amount` is 540.00 and `J39`-b's bound is the real one.
     */
    private function paidOrder(Store $store, array $overrides = [], ?array $lines = null): Order
    {
        return $this->anOrder($store, array_merge(['payment_status' => 'Paid'], $overrides), $lines);
    }

    /** The same order with nothing collected: `paid_amount` 0.00. */
    private function unpaidOrder(Store $store, array $overrides = [], ?array $lines = null): Order
    {
        return $this->anOrder($store, array_merge(['payment_status' => 'Unpaid'], $overrides), $lines);
    }

    private function anOrder(Store $store, array $overrides, ?array $lines): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, array_merge([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode($lines ?? [
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ], $overrides));
    }

    /** Every line, every unit — through the storefront door, so the counters are the real ones. */
    private function acceptedWholeOrderReturn(Store $store, Order $order): int
    {
        return $this->acceptedReturn($store, $order, [501, 502], [3, 2], 500);
    }

    /** One unit of Alpha, worth 100.00. */
    private function acceptedPartialReturn(Store $store, Order $order): int
    {
        return $this->acceptedReturn($store, $order, [501], [1, 0], 100);
    }

    private function acceptedReturn(Store $store, Order $order, array $ids, array $quantities, $subTotal): int
    {
        $shopper = Customer::where('id', $order->customer_id)->withoutGlobalScopes()->first();

        $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id, 'product_refund_id' => $ids, 'quantity' => $quantities,
                'return_price' => array_fill(0, count($quantities), 'P'),
                'product_sub_total' => $subTotal,
                'refund_reason' => 'Other', 'custom_refund_reason' => 'x',
            ])->assertStatus(302);

        $refundId = (int) DB::table('order_refunds')->where('order_id', $order->id)->max('id');

        $this->assertGreaterThan(0, $refundId, 'PREMISE: the storefront really recorded a refund');

        /* A storefront refund is born `Processing` and must be ACCEPTED before it can be settled. */
        $this->actingAs($this->operatorFor($order), 'web');

        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId])
        );

        $this->assertSame(200, $accepted->status(),
            'PREMISE: the refund must reach `Accept`. ' . $accepted->getContent());

        return $refundId;
    }

    private function operatorFor(Order $order): User
    {
        return $this->makePlatformAdmin([
            'current_store' => $order->store_id,
            'plan_id' => $this->planWithShipping()->id,
        ]);
    }

    /** The rendered merchant screen, through the controller's own `show()`. */
    private function renderScreen(User $as, Order $order): string
    {
        $this->actingAs($as, 'web');

        $view = (new OrderRefundController())->show(Crypt::encrypt($order->id));

        $this->assertInstanceOf(\Illuminate\View\View::class, $view,
            'PREMISE: the refund screen must render at all. `show()` catches every throwable and '
            . 'redirects with "Something Went wrong.", so a broken fixture looks like a passing '
            . 'assertion everywhere else in this file.');

        return $view->render();
    }

    /**
     * EXACTLY WHAT THE PAGE'S OWN SCRIPT WOULD POST, and the reason this method exists.
     *
     * The review's finding is that the existing tests hand the handler a figure no client sends.
     * So this reads the figure the same way `refund_details.blade.php` does —
     * `$("td.refunded_amount b").text()` — and, when the shipping box is ticked, pushes it through
     * `updateFinalPrice` exactly as `$('.check-shipp').click()` does, taking the figure back out of
     * that response as the script writes it into the cell.
     */
    private function screenWouldPost(User $as, Order $order, int $refundId, bool $tickShipping): string
    {
        $html = $this->renderScreen($as, $order);

        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $cells = (new \DOMXPath($dom))->query("//td[contains(@class,'refunded_amount')]/b");

        $this->assertSame(1, $cells->length,
            'PREMISE: the figure the script posts comes out of exactly one rendered cell. If the '
            . 'screen grew an editable input or a second cell, this method is no longer the '
            . 'client\'s shape and has to be rewritten against it.');

        $figure = trim($cells->item(0)->textContent);

        if (! $tickShipping) {
            return $figure;
        }

        /* The script's own arithmetic: the hidden input's value plus the delivered charge. */
        $delivered = (float) (Order::order_detail($order->id)['delivered_charge'] ?? 0);
        $finalPrice = (float) preg_replace('/[^0-9.]/', '', $figure) + $delivered;

        $this->actingAs($as, 'web');

        $updated = (new OrderRefundController())->updateFinalPrice(
            Request::create('/', 'POST', ['finalPrice' => $finalPrice, 'refundId' => $refundId]),
            $order->id
        );

        $body = json_decode((string) $updated->getContent(), true);

        $this->assertArrayHasKey('refund_amount', $body,
            'PREMISE: ticking the shipping box writes this value into the cell the refund button '
            . 'then reads. ' . $updated->getContent());

        /* `.html('<b class="abc">' + response.refund_amount + '</b>')`, then `.text()` of it. */
        return trim(strip_tags((string) $body['refund_amount']));
    }

    /** @return array<string, mixed> */
    private function settle(User $as, Order $order, int $refundId, string $amount, bool $tickShipping): array
    {
        return (array) json_decode(
            (string) $this->settleRaw($as, $order, $refundId, $amount, $tickShipping)->getContent(),
            true
        );
    }

    private function settleRaw(User $as, Order $order, int $refundId, string $amount, bool $tickShipping)
    {
        $this->actingAs($as, 'web');

        return (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', [
                'refundId' => $refundId,
                'refund_amount' => $amount,
                'isTrendingChecked' => $tickShipping ? 'true' : 'false',
            ]),
            $order->id
        );
    }

    /** @return array<int, string> every PHP file under `app/`, relative to the base path. */
    private function phpFilesUnderApp(): array
    {
        $found = [];

        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($walker as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/');
            }
        }

        sort($found);

        return $found;
    }

    /** RAW: `store_order_financials` is read through the query builder everywhere it is read. */
    private function paidAmountOf(Order $order): float
    {
        return (float) DB::table('store_order_financials')
            ->where('order_id', $order->id)
            ->value('paid_amount');
    }
}
