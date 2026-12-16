<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Services\RefundPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P01-C1` LIMB 1 -- THE FOUR REACHABLE ORDER WRITERS NOW DERIVE THEIR TOTAL THROUGH THE ONE SEAM.
 * =================================================================================================
 *
 * Phase 01 acceptance criterion `C1`: *"One server-authoritative total per order writer; no posted
 * money field reaches a persisted total"* (`14-PHASE-01-ACCEPTANCE-CRITERIA.md` §C row C1). Criterion
 * 2 is closed. Criterion 1 -- the derivation seam -- was open, and
 * `OrderTotalReconcilerCoverageTest` recorded the partition it was open on: three writers covered,
 * twelve declared uncovered, five of those twelve REACHABLE.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE EXISTS AND THE CENSUS IS NOT ENOUGH
 * -------------------------------------------------------------------------------------------------
 * The census is a ratchet over SOURCE: it answers *"does this file mention `warnIfInconsistent`
 * outside a comment"*. That is exactly the shape of claim this project has recorded passing for the
 * wrong reason -- a call can be present and unreachable, present on a branch no request takes, or
 * present and handed components that make the comparison vacuous. So every case below DRIVES the
 * writer and reads the reconciler's own warn-only line back out of the log.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW "THE SEAM WAS CONSULTED" IS OBSERVED, AND WHY IT HAS TO BE A DISAGREEMENT
 * -------------------------------------------------------------------------------------------------
 * `warnIfInconsistent()` is SILENT when the numbers agree -- that is its whole contract -- so a
 * writer whose row reconciles leaves no trace, and a test asserting "no warning" would pass with the
 * call deleted. Each writer is therefore driven on a scenario its OWN arithmetic makes disagree, and
 * the assertion is on the `site` and the `reason` the reconciler reports, never on a status code.
 *
 * **ONE OF THE FIVE NO LONGER HAS SUCH A SCENARIO, BECAUSE ITS DISAGREEMENT WAS THE FINDING AND THE
 * FINDING WAS FIXED (`GAP-1425`, the same day, by the integrator).** `PosController::store` now
 * reconciles on EVERY till sale by construction, so its pair is two silent cases and its behavioural
 * ratchet is gone -- deliberately, and replaced rather than dropped: the call itself is ratcheted at
 * source by `OrderTotalReconcilerCoverageTest`, whose `COVERED` set names
 * `Http/Controllers/PosController.php` and refuses a file in that set that stops calling
 * `warnIfInconsistent()` outside a comment, and the corrected arithmetic is pinned in the VALUE by
 * `PosTillSingleTaxApplicationTest`. That is a weaker instrument at this one site and this paragraph
 * says so rather than letting a reader count four ratchets as five.
 * `CLAUDE.md` §1: *"a 302 from a missing row and a 302 from a gate are the same status and opposite
 * facts."* Where a writer has a reconciling path as well, the control case is driven too, so the
 * pair says the call is a real comparison and not a blanket warning.
 *
 * Each disagreement below is a TRUE statement about a shipped writer, not a contrivance:
 *
 *   `PosController::store`                     FIXED THE SAME DAY -- see that case
 *   `OrderRefundController::CancelRefundStatus` a float the money column cannot represent
 *   `OrderRefundController::RefundAmonut`       the documented `max(0.0, ...)` payable floor
 *   `Order::performProductReturn`               the `SetNumber()` rounding at the write
 *   `StoreCurrencyConversionService`            the documented `max(0, ...)` payable floor
 *
 * -------------------------------------------------------------------------------------------------
 * WARN-ONLY IS AN OWNER BOUNDARY AND THESE CASES PIN IT
 * -------------------------------------------------------------------------------------------------
 * None of the five calls refuses anything. `test_no_newly_covered_writer_asserts_instead_of_warning`
 * asserts that directly against source, because promoting any of them to `assertConsistent()` would
 * refuse a refund cancellation, a settled refund, a till sale, a product return or a store's whole
 * currency conversion -- a material change to what the platform charges, reserved to the owner as
 * `P1-ORD-02` criterion 1's cutover. A reader who "makes it easy to flip" fails that case.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE "AND THE SEAM IS SILENT" CONTROLS DO AND DO NOT PROVE -- SAID HERE RATHER THAN LEFT TO BE
 * ASSUMED, BECAUSE A READER WOULD OTHERWISE COUNT THEM AS RATCHETS
 * -------------------------------------------------------------------------------------------------
 * Each control case asserts that a RECONCILING row logs nothing, and **a control case passes with the
 * production call deleted** -- it has to, since "no warning" is also what a missing call produces.
 * Measured, all five, on 2026-12-16: reverting a writer's call turns its "consults the seam" case RED
 * and leaves its control GREEN. So the controls are not the ratchet; they exist so the pair cannot be
 * satisfied by a call that warns unconditionally, which would be the "false disagreements for ever"
 * outcome rather than a comparison. The ratchet in each pair is the "consults" case, and
 * `OrderTotalReconcilerCoverageTest` is the ratchet over the partition itself.
 *
 * `MessageLogged` AND NOT `Log::spy()`: the spy replaces the log manager and the count has to be read
 * back out of Mockery's own expectations, and `CLAUDE.md` records a negative `withArgs` assertion in
 * this repository that *"CANNOT FAIL"*. The event carries the message and context verbatim -- which
 * matters here beyond convenience: driving the conversion writer produces 23 other log lines in the
 * same run, so `reconciliationWarnings()` filters on the reconciler's exact message and on the
 * `site`, and a filter keyed on the LEVEL alone would have passed on somebody else's warning.
 */
class OrderTotalReconcilerSeamCoverageTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The exact message `OrderTotalReconciler::warnIfInconsistent()` writes, and nothing else. */
    private const WARN = 'Order total reconciliation mismatch (warn-only)';

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = [
                'level' => (string) $entry->level,
                'message' => (string) $entry->message,
                'context' => (array) $entry->context,
            ];
        });
    }

    /**
     * Every warn-only reconciliation line this run produced, newest last.
     *
     * Scoped to the reconciler's own message so the surrounding handlers' logging -- and
     * `StoreCurrencyConversionService` alone writes four `Log::info` lines per converted order --
     * cannot be mistaken for it.
     *
     * @return list<array<string, mixed>> the CONTEXT of each matching line
     */
    private function reconciliationWarnings(?string $site = null): array
    {
        $out = [];

        foreach ($this->logged as $entry) {
            if ($entry['message'] !== self::WARN) {
                continue;
            }

            if ($site !== null && ($entry['context']['site'] ?? null) !== $site) {
                continue;
            }

            $out[] = $entry['context'];
        }

        return $out;
    }

    /** What was logged, for a failure message that says what actually happened. */
    private function logDigest(): string
    {
        return json_encode(array_map(
            static fn (array $e): string => $e['level'] . ': ' . $e['message'],
            $this->logged
        )) ?: '[]';
    }

    /*
    |--------------------------------------------------------------------------
    | 1. PosController::store -- the till
    |--------------------------------------------------------------------------
    */

    /**
     * A DISCOUNTED TILL SALE NOW RECONCILES, AND THIS CASE IS THE INVERSION ITS OWN PREDECESSOR ASKED FOR.
     *
     * **THE FINDING THIS CASE RECORDED IS FIXED. `GAP-1425`.** The previous form of this case read
     * *"THE TILL CONSULTS THE SEAM, AND ON A DISCOUNTED SALE THE SEAM REPORTS A LIVE DISAGREEMENT"*
     * and ended with the instruction this change is carrying out: *"IF THIS CASE EVER GOES SILENT the
     * basis was corrected -- invert it in the same change rather than relaxing it, and move
     * `PosTillSingleTaxApplicationTest`'s discounted case with it."* It went silent on 2026-12-16
     * because `PosController::store()` stopped passing `$loopPrice` -- the GROSS basket -- as
     * `OrderPriceComponents::productPriceFor()`'s first argument and now passes `$pos->final_price`,
     * the payable, which is what that parameter is documented to be and what all fourteen other
     * writers pass. Both halves moved in the same change, as instructed.
     *
     * MEASURED, BOTH DIRECTIONS, ON THE REAL ROW THE REAL HANDLER WRITES. Before: `product_price`
     * 250.00 beside a 200.00 basket and a 150.00 payable, the seam reporting `mismatch` at
     * `difference: -50.0000` -- exactly the discount. After: `product_price` 200.00 and the seam
     * silent, which is what this case now asserts.
     *
     * -----------------------------------------------------------------------------------------
     * WHY THIS SITE CANNOT BE DRIVEN TO A DISAGREEMENT ANY MORE, STATED AS A PROOF RATHER THAN AS A
     * HOPE, BECAUSE THE NEXT READER WILL OTHERWISE TRY TO "RESTORE" THE BEHAVIOURAL RATCHET
     * -----------------------------------------------------------------------------------------
     * `productPriceFor()` is `max(0, round(total - tax - delivery + coupon, 4))` and the reconciler
     * checks `product + tax + delivery - coupon == total`, so the corrected call INVERTS the very
     * identity the reconciler evaluates, off the `final_price` that was already written one
     * statement earlier. The two can therefore only disagree where `productPriceFor()`'s own floor
     * engages, which needs `final_price + coupon_price < tax_price`. At this writer
     * `coupon_price` IS the posted discount and `final_price` is `max(0.0, round($loopPrice -
     * $discount, 2))`, so an unclamped payable makes that `$loopPrice < tax_price` and a clamped one
     * makes it `$discount < tax_price` while `$discount >= $loopPrice >= tax_price` -- both of which
     * require a tax larger than the basket it was computed from. A tax band above 100% is not a
     * scenario this suite is entitled to call a true statement about a shipped writer, which is the
     * bar the file header sets for every other disagreement here.
     *
     * So this is a CONTROL, with the honest properties of one: it passes with the production call
     * deleted. The file header says where this site's ratchets went instead.
     */
    public function test_a_discounted_till_sale_now_reconciles_and_the_seam_is_silent(): void
    {
        $this->seedTill(100.00);

        $row = $this->sellAtTheTill($this->ringUpTwoUnits(), 50.00);

        $this->assertNotNull($row, 'premise: the till wrote an order row');
        $this->assertSame(150.00, round((float) $row->final_price, 2),
            'premise: a 50.00 discount on a 2 x 100.00 untaxed basket charges 150.00. Row: '
            . json_encode($row));
        $this->assertSame(50.00, round((float) $row->coupon_price, 2),
            'premise: the till records the discount in `coupon_price`, which is the component the '
            . 'reconciler subtracts. Row: ' . json_encode($row));

        $this->assertSame(200.00, round((float) $row->product_price, 2),
            'THE MERCHANDISE IS THE BASKET, NOT THE BASKET PLUS THE DISCOUNT. `GAP-1425`: this read '
            . '250.00 before 2026-12-16, i.e. ABOVE the 200.00 basket it is supposed to describe, '
            . 'because `productPriceFor()` was handed the pre-discount total and then added the '
            . 'discount back to a figure it had never been taken off. If this is 250.00 again the '
            . 'first argument went back to `$loopPrice`. Row: ' . json_encode($row));

        /*
         * THE ROW IS RECONCILED HERE, NOT INFERRED FROM THE SILENCE BELOW. Silence is also what a
         * deleted call produces, so the positive claim -- that the components this writer stored
         * really do add up to the total it charged -- is made by running the reconciler over the
         * PERSISTED row. This is the assertion that was `-50.0000` before the fix.
         */
        $reconciled = (new \App\Services\OrderTotalReconciler())->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);

        $this->assertTrue($reconciled['matches'],
            'THE PERSISTED TILL ROW MUST ADD UP (owner ruling section 1 Q2). Reported: '
            . json_encode($reconciled) . ' Row: ' . json_encode($row));
        $this->assertSame('0.0000', $reconciled['difference'],
            'and it must add up EXACTLY, not within a tolerance. A `-50.0000` here is the original '
            . '`GAP-1425` defect returning. Reported: ' . json_encode($reconciled));

        $this->assertSame([], $this->reconciliationWarnings(
            \App\Http\Controllers\PosController::class . '::store'
        ), 'a discounted till row now reconciles, so the warn-only call must be SILENT. A warning '
            . 'here means the call compares something other than what it stores. Logged: '
            . $this->logDigest());
    }

    /**
     * AND THE UNDISCOUNTED SALE, WHICH RECONCILED BEFORE THE FIX AS WELL.
     *
     * **ITS ARGUMENT CHANGED WHEN `GAP-1425` WAS FIXED AND IS KEPT RATHER THAN RESTATED.** It used to
     * be the control for the case above: without it, that case would have passed against a call that
     * warns unconditionally, a blanket warning rather than a comparison -- the "false disagreements
     * for ever" outcome this limb was told to avoid. That reading is gone, because both till cases
     * are silent now. What it still does is the opposite and narrower: the undiscounted arm is the
     * one that RECONCILED THROUGHOUT, before the fix and after it, so a pair of silent cases that
     * were BOTH once-mismatching would be the signature of a "fix" that simply stopped recording the
     * discount. 2 x 100.00 with no discount charges 200.00 with `coupon_price` 0.00, and this case
     * fails if that stops being true. The till's behavioural ratchet is named in the file header.
     */
    public function test_an_undiscounted_till_sale_reconciles_and_the_seam_is_silent(): void
    {
        $this->seedTill(100.00);

        $row = $this->sellAtTheTill($this->ringUpTwoUnits(), 0.0);

        $this->assertNotNull($row, 'premise: the till wrote an order row');
        $this->assertSame(200.00, round((float) $row->final_price, 2),
            'premise: 2 x 100.00 untaxed charges 200.00. Row: ' . json_encode($row));
        $this->assertSame(0.00, round((float) $row->coupon_price, 2),
            'NO DISCOUNT WAS RUNG UP, so none may be recorded. This is the assertion that separates '
            . 'this case from its discounted sibling now that both are silent: a "fix" that silenced '
            . 'the sibling by dropping the discount instead of correcting the merchandise would put '
            . '0.00 in `coupon_price` on BOTH arms, and the discounted premise asserts 50.00 there. '
            . 'Row: ' . json_encode($row));
        $this->assertSame(200.00, round((float) $row->product_price, 2),
            'and the merchandise on an undiscounted sale is the basket itself. Row: '
            . json_encode($row));

        $this->assertSame([], $this->reconciliationWarnings(
            \App\Http\Controllers\PosController::class . '::store'
        ), 'an undiscounted till row reconciles exactly, so the warn-only call must be SILENT. A '
            . 'warning here means the call compares something other than what it stores. Logged: '
            . $this->logDigest());
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Order::performProductReturn -- the per-line merchant return
    |--------------------------------------------------------------------------
    */

    /**
     * THE RETURN WRITER CONSULTS THE SEAM, AND WHAT IT REPORTS IS THE ROUNDING AT THE WRITE.
     *
     * `$final_price = $original_total - $return_price` is persisted through `SetNumber()`, i.e.
     * `number_format($n, 2)`. A derived total carrying a third decimal -- which the prorated applied
     * discount routinely produces -- is therefore stored half a cent away from what was derived.
     * 100.00 less a returned 33.335 derives 66.665 and persists `66.67`.
     *
     * That is the evidence `P1-ORD-02`'s cutover needs: this writer cannot be made strict until the
     * rounding is ruled on. It is reported rather than rounded away because
     * `OrderTotalReconciler`'s own docblock refuses to approximate -- *"`12341.0000000000018` is NOT
     * `12341.0000`"*.
     */
    public function test_the_product_return_consults_the_seam_and_reports_the_write_rounding(): void
    {
        $order = $this->deliveredOrderWithOneLine(33.335, 100.00);

        $verdict = Order::product_return([
            'order_id' => $order->id,
            'product_id' => self::RETURN_PRODUCT,
            'variant_id' => 0,
        ]);

        $this->assertSame('success', $verdict['status'] ?? null,
            'premise: the return was accepted: ' . ($verdict['message'] ?? ''));

        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $this->assertSame(66.67, round((float) $fresh->final_price, 2),
            'premise: the derived 66.665 is persisted as 66.67 by SetNumber(), NOT as the 66.665 it '
            . 'was derived from -- which is the whole subject of this case. Read: '
            . var_export($fresh->final_price, true));

        $warnings = $this->reconciliationWarnings(Order::class . '::performProductReturn');

        $this->assertCount(1, $warnings,
            'THE RETURN WRITER DID NOT CONSULT THE RECONCILER. `Order::performProductReturn()` must '
            . 'call warnIfInconsistent() inside the transaction that persists the total. Logged: '
            . $this->logDigest());

        $this->assertSame('mismatch', $warnings[0]['reason'] ?? null,
            'the persisted total is half a cent above the derived one, so the seam must report '
            . '`mismatch`. Reported: ' . json_encode($warnings[0]));

        $this->assertSame('0.0050', $warnings[0]['difference'] ?? null,
            'and the difference is the rounding, not an arithmetic error: 66.67 persisted against '
            . '66.665 derived. Reported: ' . json_encode($warnings[0]));

        $this->assertSame('33.3350', $warnings[0]['components']['return_price'] ?? null,
            '`return_price` is already in SUBTRACTIVE_COMPONENTS, so the components are this site\'s '
            . 'own derivation and not the order\'s four columns -- which a return never writes. '
            . 'Reported: ' . json_encode($warnings[0]));
    }

    /** AND THE OTHER DIRECTION: a whole-cent return reconciles exactly and logs nothing. */
    public function test_a_whole_cent_product_return_reconciles_and_the_seam_is_silent(): void
    {
        $order = $this->deliveredOrderWithOneLine(90.00, 147.50);

        $verdict = Order::product_return([
            'order_id' => $order->id,
            'product_id' => self::RETURN_PRODUCT,
            'variant_id' => 0,
        ]);

        $this->assertSame('success', $verdict['status'] ?? null,
            'premise: the return was accepted: ' . ($verdict['message'] ?? ''));

        $fresh = Order::withoutGlobalScopes()->findOrFail($order->id);
        $this->assertSame(57.50, round((float) $fresh->final_price, 2),
            'premise: 147.50 less a returned 90.00 is 57.50. Read: '
            . var_export($fresh->final_price, true));

        $this->assertSame([], $this->reconciliationWarnings(Order::class . '::performProductReturn'),
            'a whole-cent return reconciles exactly, so the warn-only call must be SILENT. Logged: '
            . $this->logDigest());
    }

    /*
    |--------------------------------------------------------------------------
    | 3. StoreCurrencyConversionService::convertStoreCurrentValues
    |--------------------------------------------------------------------------
    */

    /**
     * THE CONVERSION WRITER CONSULTS THE SEAM, AND WHAT IT REPORTS IS THE PAYABLE FLOOR.
     *
     * This is the one writer whose component map is ALL FIVE and all freshly derived, so the identity
     * is as tight as the reconciler can make it -- and the single thing that breaks it is the
     * `max(0, ...)` floor. An order whose recorded coupon exceeds its converted lines states a
     * discount the stored total does not subtract. The floor is right (a negative payable is worse)
     * and prorating is a revenue decision nobody has taken, so the honest answer is to say the row
     * does not add up, which is what this call now does.
     */
    public function test_the_currency_conversion_consults_the_seam_and_reports_the_payable_floor(): void
    {
        [$order] = $this->convertibleOrder(couponPrice: 50.00);

        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame(0.0, round((float) $fresh->final_price, 2),
            'premise: 20.00 of converted goods under a converted 100.00 coupon derives -80.00 and '
            . 'the floor persists 0.00. Row: ' . json_encode($fresh));

        $warnings = $this->reconciliationWarnings(
            \App\Services\StoreCurrencyConversionService::class . '::convertStoreCurrentValues'
        );

        $this->assertCount(1, $warnings,
            'THE CONVERSION WRITER DID NOT CONSULT THE RECONCILER. '
            . '`StoreCurrencyConversionService::convertStoreCurrentValues()` rewrites every money '
            . 'column of an order and must call warnIfInconsistent() where it persists the total. '
            . 'Logged: ' . $this->logDigest());

        $this->assertSame('mismatch', $warnings[0]['reason'] ?? null,
            'the floored total is not the sum of the five components, so the seam must report '
            . '`mismatch`. Reported: ' . json_encode($warnings[0]));

        $this->assertSame('80.0000', $warnings[0]['difference'] ?? null,
            'and the difference is what the floor absorbed. Reported: ' . json_encode($warnings[0]));

        $this->assertArrayHasKey('return_price', $warnings[0]['components'] ?? [],
            'all FIVE components must be passed here -- `return_price` included, since it is in '
            . 'SUBTRACTIVE_COMPONENTS and this writer converts it. A four-component map would make '
            . 'the comparison wrong for any order that has had a return. Reported: '
            . json_encode($warnings[0]));
    }

    /** AND THE OTHER DIRECTION: an ordinary conversion reconciles and logs nothing. */
    public function test_an_ordinary_currency_conversion_reconciles_and_the_seam_is_silent(): void
    {
        [$order] = $this->convertibleOrder(couponPrice: 0.0);

        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame(20.0, round((float) $fresh->final_price, 2),
            'premise: 10.00 of goods at a rate of 2.0 converts to 20.00. Row: ' . json_encode($fresh));

        $this->assertSame([], $this->reconciliationWarnings(
            \App\Services\StoreCurrencyConversionService::class . '::convertStoreCurrentValues'
        ), 'an ordinary conversion reconciles by identity, so the warn-only call must be SILENT. '
            . 'Logged: ' . $this->logDigest());
    }

    /*
    |--------------------------------------------------------------------------
    | 4. OrderRefundController -- both writers
    |--------------------------------------------------------------------------
    */

    /**
     * THE SETTLEMENT WRITER CONSULTS THE SEAM, AND WHAT IT REPORTS IS THE PAYABLE FLOOR.
     *
     * A FIXED coupon larger than the lines that remain drives `$grandTotal` negative and
     * `max(0.0, ...)` writes 0.00 instead -- the exact shape that block's own comment records
     * measuring (*"coupon 450, lines 500, every unit refunded -> final_price -410"*).
     *
     * THE COMPONENTS ARE `$taxInTheTotal` AND NOT `$order->tax_price`, which is the care in this
     * call: `J39-c` drops the tax from the recomputation on a whole-order return while
     * `P1-INV-15` (C) deliberately leaves the COLUMN at the original recorded amount, because the
     * refund ceiling reads it as what was charged. Passing the column would report that designed
     * divergence as a mismatch on every full refund.
     */
    public function test_the_refund_settlement_consults_the_seam_and_reports_the_payable_floor(): void
    {
        $order = $this->settleTheWholeOrder();

        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->assertSame(0.0, round((float) $fresh->final_price, 2),
            'premise: with every line refunded the recomputation derives a negative payable and the '
            . 'floor persists 0.00. Row: ' . json_encode($fresh));

        $warnings = $this->reconciliationWarnings(
            OrderRefundController::class . '::RefundAmonut'
        );

        $this->assertCount(1, $warnings,
            'THE SETTLEMENT WRITER DID NOT CONSULT THE RECONCILER. '
            . '`OrderRefundController::RefundAmonut()` rewrites `orders.final_price` -- read as '
            . 'revenue by eleven consumers -- and must call warnIfInconsistent() where it does. '
            . 'Logged: ' . $this->logDigest());

        $this->assertSame('mismatch', $warnings[0]['reason'] ?? null,
            'the floored total is not the sum of the components it was built from, so the seam must '
            . 'report `mismatch`. Reported: ' . json_encode($warnings[0]));

        $this->assertSame('0.0000', $warnings[0]['components']['tax_price'] ?? null,
            'THE TAX COMPONENT IS `$taxInTheTotal`, NOT `orders.tax_price`. `J39-c` drops the tax '
            . 'from a whole-order recomputation while the COLUMN keeps the original recorded amount '
            . 'for the refund ceiling, so passing the column would mismatch on every full refund '
            . 'against correct behaviour. Reported: ' . json_encode($warnings[0]));

        $this->assertSame(20.0, round((float) $fresh->tax_price, 2),
            'and the recorded tax column is still the original 20.00 -- `P1-INV-15` (C). If this is '
            . '0.00 the settlement started zeroing it and the refund ceiling moved with it. Row: '
            . json_encode($fresh));
    }

    /**
     * THE CANCELLATION WRITER CONSULTS THE SEAM, AND WHAT IT REPORTS IS A TOTAL NO MONEY COLUMN CAN
     * HOLD.
     *
     * `$grand_total_price` IS the sum of the four components by construction, so this door cannot
     * disagree arithmetically -- `RefundRecomputationRepresentationTest` already measured the
     * sibling answering *"CLEAN"* for exactly that reason. What the identity cannot guarantee is that
     * the float it persists is representable as money at all: 10.00 of restored line value with 0.10
     * of carriage and 0.20 of tax persists `10.299999999999999` into the cash column. The reconciler
     * refuses that as `claimed_total_not_representable` rather than rounding it away.
     *
     * Both figures are legal values a merchant can set, so this is a property of the writer and not a
     * contrived input.
     */
    public function test_the_refund_cancellation_consults_the_seam_and_refuses_an_unrepresentable_total(): void
    {
        $order = $this->cancelARefundRequest(deliveryPrice: 0.10, taxPrice: 0.20);

        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->assertNotSame(0.0, round((float) $fresh->final_price, 2),
            'premise: the cancellation restored the line and rewrote the total. Row: '
            . json_encode($fresh));

        $warnings = $this->reconciliationWarnings(
            OrderRefundController::class . '::CancelRefundStatus'
        );

        $this->assertCount(1, $warnings,
            'THE CANCELLATION WRITER DID NOT CONSULT THE RECONCILER. '
            . '`OrderRefundController::CancelRefundStatus()` writes `final_price` UPWARDS and must '
            . 'call warnIfInconsistent() where it does. Logged: ' . $this->logDigest());

        $this->assertSame('claimed_total_not_representable', $warnings[0]['reason'] ?? null,
            'the persisted total is a float the money column cannot hold exactly, and the reconciler '
            . 'REJECTS rather than approximates it -- which is the one thing the writer\'s own '
            . 'identity can never catch. Reported: ' . json_encode($warnings[0]));
    }

    /*
    |--------------------------------------------------------------------------
    | The owner boundary, asserted rather than described
    |--------------------------------------------------------------------------
    */

    /**
     * NO NEWLY COVERED WRITER REFUSES, AND NONE IS PREPARED TO.
     *
     * Promoting warn-only reconciliation to `assertConsistent()` refuses orders, and on these five
     * sites it would refuse a refund cancellation, a settled refund, a till sale, a product return
     * and a whole store's currency conversion. That is `P1-ORD-02` criterion 1's cutover and it is
     * the owner's decision, so this case fails if any of the four files gains the throwing variant --
     * including behind a flag, which is the shape that reads as harmless and is not.
     *
     * Comments are stripped with PHP's own tokenizer: every one of these four files now carries
     * prose NAMING `assertConsistent()` as the variant it deliberately does not use, and a census
     * that reads comments would be satisfied -- or broken -- by exactly that prose. `CLAUDE.md` §3
     * records eight instances of this trap.
     */
    public function test_no_newly_covered_writer_asserts_instead_of_warning(): void
    {
        $files = [
            'app/Http/Controllers/OrderRefundController.php',
            'app/Http/Controllers/PosController.php',
            'app/Models/Order.php',
            'app/Services/StoreCurrencyConversionService.php',
        ];

        foreach ($files as $relative) {
            $code = $this->codeOnly(base_path($relative));

            $this->assertStringContainsString('warnIfInconsistent', $code,
                "premise: {$relative} calls the warn-only variant in CODE (comments stripped). "
                . 'Without this the assertion below is vacuous.');

            $this->assertStringNotContainsString('assertConsistent', $code,
                "{$relative} NOW REFUSES AN ORDER WHOSE TOTAL DOES NOT RECONCILE. That is "
                . '`P1-ORD-02` criterion 1\'s cutover from warn-only to refusal, and it is a '
                . 'material financial-semantics change reserved to the owner -- it is not a '
                . 'tightening to be landed by a coverage change. Revert it and put the cutover to '
                . 'the owner.');
        }
    }

    /** Source with every comment and docblock removed, so prose cannot satisfy or break the scan. */
    private function codeOnly(string $path): string
    {
        $out = '';

        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURES -- the till
    |--------------------------------------------------------------------------
    */

    private ?\App\Models\User $merchant = null;

    private ?Store $tillStore = null;

    private ?Product $tillProduct = null;

    /**
     * A till with no tax band at all, which is the overwhelming majority of stores and keeps this
     * file's arithmetic about the SEAM rather than about `GAP-143`'s banding --
     * `PosTillSingleTaxApplicationTest` owns that question and drives the taxed arms.
     */
    private function seedTill(float $unit): void
    {
        Mail::fake();
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        /* NEITHER STORE 1 NOR ITS OWNER'S USER ID: store 1 is the platform's own and a fixture that
           lands on it measures the operator rather than a merchant. */
        $this->makeStore($this->makeMerchant());

        $this->merchant = $this->makeMerchant();
        $this->tillStore = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->tillStore->id;
        $this->merchant->save();

        $this->assertGreaterThan(1, (int) $this->tillStore->id,
            'premise: the store under test is not store 1');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $this->merchant->id,
                'store_id' => $this->tillStore->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        $this->tillProduct = Product::forceCreate([
            'name' => 'Till product', 'slug' => 'till-' . $this->uniqueFixtureRef(),
            'price' => $unit, 'sale_price' => $unit, 'product_stock' => 500, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->tillStore->id, 'created_by' => $this->tillStore->created_by,
        ]);
        (new Product)->flushCache();

        $this->grantPermission($this->merchant, 'Create Pos');

        $this->assertSame(round($unit, 2),
            round((float) Product::ProductPrice($this->tillStore->slug, $this->tillProduct->id, 0), 2),
            'premise: with no tax band the till line price IS the typed price, so the basket below '
            . 'is 2 x ' . $unit);
    }

    /**
     * The till session as the merchant's own screen builds it: `addToCart` once per unit, exactly as
     * the POS front end calls it (there is no quantity argument on that route). Built through the
     * real route rather than by hand so the line SHAPE is the product's, not this test's.
     *
     * @return array<string, mixed>
     */
    private function ringUpTwoUnits(): array
    {
        $key = 'pos_' . $this->tillStore->id;
        $line = [];

        for ($i = 0; $i < 2; $i++) {
            $response = $this->actingAs($this->merchant)
                ->withSession(array_filter(['current_store' => $this->tillStore->id, $key => $line ?: null]))
                ->get(route('pos.add.to.cart', ['id' => $this->tillProduct->id, 'session' => $key]));

            $this->assertSame(200, $response->status(),
                'premise: addToCart answered 200. Body: '
                . substr((string) $response->getContent(), 0, 300));

            $line = (array) session($key, []);
            $this->assertNotSame([], $line, 'premise: the till session now holds a line');
        }

        return (array) reset($line);
    }

    /** Ring the sale up and read the stored row RAW -- `Order` is `Cachable`. */
    private function sellAtTheTill(array $line, float $discount): ?object
    {
        $key = 'pos_' . $this->tillStore->id;

        $response = $this->actingAs($this->merchant)
            ->withSession([
                'current_store' => $this->tillStore->id,
                $key => [$line['id'] => $line],
                'new_pos_id_' . $this->tillStore->id => 'POS-' . $this->uniqueFixtureRef(),
            ])
            ->post(route('pos.data.store'), [
                'store_id' => $this->tillStore->id,
                'customer_id' => 0,
                'price' => '0',
                'discount' => $discount,
                'payment_type' => 'cash',
            ]);

        $this->assertNotSame(404, $response->status(), 'premise: the POS sale route exists');
        $this->assertNotSame(500, $response->status(),
            'the till sale crashed: ' . substr((string) $response->getContent(), 0, 300));

        return DB::table('orders')->where('store_id', $this->tillStore->id)->orderByDesc('id')->first();
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURES -- the per-line return
    |--------------------------------------------------------------------------
    */

    private const RETURN_PRODUCT = 94117;

    /**
     * A DELIVERED order with one returnable line, built the way `AppliedCouponDiscountCapTest` does:
     * `forceFill()` because several of these columns are not mass-assignable, and no coupon row, so
     * `$return_price` is the line value exactly and the only thing between the derivation and the
     * column is `SetNumber()`.
     */
    private function deliveredOrderWithOneLine(float $lineValue, float $orderTotal): Order
    {
        [, $store] = $this->makeTenant();

        (new Product())->forceFill([
            'id' => self::RETURN_PRODUCT,
            'name' => 'Returnable',
            'track_stock' => 0,
            'stock_order_status' => 'not_allow',
            'price' => $lineValue,
            'product_stock' => 0,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ])->save();
        (new Product)->flushCache();

        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'RET-' . $this->uniqueFixtureRef(),
            'customer_id' => 1,
            'is_guest' => 1,
            'store_id' => $store->id,
            'product_json' => json_encode([[
                'product_id' => self::RETURN_PRODUCT,
                'variant_id' => 0,
                'qty' => 1,
                'final_price' => $lineValue,
                'return' => 0,
                'store_id' => $store->id,
            ]]),
            'product_price' => $lineValue,
            'tax_price' => 0,
            'delivery_price' => 0,
            'coupon_price' => 0,
            'final_price' => $orderTotal,
            'return_price' => 0,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'delivered_status' => 1,
            'return_status' => 0,
        ])->save();

        return $order;
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURES -- the currency conversion
    |--------------------------------------------------------------------------
    */

    /**
     * Convert one `cod`, undelivered order from USD to a currency whose rate is exactly 2.0, so every
     * figure doubles and nothing depends on a rounded rate.
     *
     * `getRate('USD')` returns 1.0 with no row at all, so only the TARGET needs one; `CurrencyRate`
     * is one of the models that is NOT `Cachable`, so a raw insert is visible to the service's own
     * Eloquent read.
     *
     * @return array{0: Order, 1: Store}
     */
    private function convertibleOrder(float $couponPrice): array
    {
        [, $store] = $this->makeTenant();

        DB::table('currency_rates')->insert([
            'store_id' => $store->id, 'currency_code' => 'EUR',
            'currency_name' => 'Euro', 'symbol' => 'E',
            'rate_per_usd' => 2.0, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $order = $this->makeOrder($store, [
            'product_order_id' => 'CUR-' . $this->uniqueFixtureRef(),
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'delivered_status' => 0,
            'product_price' => 10.00,
            'delivery_price' => 0,
            'tax_price' => 0,
            'coupon_price' => $couponPrice,
            'return_price' => 0,
            'final_price' => 10.00 - $couponPrice,
            'product_json' => json_encode([[
                'product_id' => 1, 'variant_id' => 0, 'qty' => 1,
                'orignal_price' => '10', 'total_orignal_price' => '10', 'final_price' => '10',
            ]]),
        ]);

        app(\App\Services\StoreCurrencyConversionService::class)
            ->convertStoreCurrentValues((int) $store->id, 'USD', 'EUR');

        return [$order, $store];
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURES -- the two refund doors
    |--------------------------------------------------------------------------
    */

    /**
     * The shopper's own return request against one line, which is what both refund doors act on.
     *
     * The chain is the one `RefundRecomputationRepresentationTest` drives: the storefront request
     * writes the `order_refunds` row in `Processing`, and the merchant-side doors are then called on
     * the controller directly -- `CLAUDE.md` §1, a handler-level check behind an `abort()`ing
     * middleware is invisible to an HTTP test, so the handler is what is driven.
     *
     * @return array{0: Order, 1: int} the order and the refund id
     */
    private function requestARefund(Store $store, array $orderAttributes): array
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'p01c1-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => \App\Models\User::class,
        ]);

        $order = $this->makeOrder($store, array_merge([
            'product_order_id' => 'REF-' . $this->uniqueFixtureRef(),
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
        ], $orderAttributes));

        $requested = $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id,
                'product_refund_id' => [self::REFUND_PRODUCT],
                'quantity' => [1],
                'return_price' => ['P'],
                'product_sub_total' => 10,
                'refund_reason' => 'Other',
                'custom_refund_reason' => 'x',
            ]);

        $this->assertNotSame(404, $requested->status(), 'premise: the refund-request route exists');

        $refundId = (int) DB::table('order_refunds')->where('order_id', $order->id)->max('id');
        $this->assertGreaterThan(0, $refundId,
            'premise: the shopper\'s return request was recorded, or no door below acts on anything');

        return [$order, $refundId];
    }

    private const REFUND_PRODUCT = 501;

    /** A refund settled in full, so `whole_order_returned` holds and the payable floor engages. */
    private function settleTheWholeOrder(): Order
    {
        [, $store] = $this->refundTenant();

        [$order, $refundId] = $this->requestARefund($store, [
            'product_price' => 10.00,
            'delivery_price' => 10.00,
            'tax_price' => 20.00,
            'coupon_price' => 450.00,
            'final_price' => 10.00,
            'product_json' => json_encode([
                ['product_id' => self::REFUND_PRODUCT, 'name' => 'Alpha', 'variant_id' => 0,
                    'qty' => 1, 'final_price' => 10],
            ]),
        ]);

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        $accepted = (new OrderRefundController())->updateRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId])
        );
        $this->assertSame(200, $accepted->status(),
            'premise: a Processing refund must be ACCEPTED first. ' . $accepted->getContent());

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        (new OrderRefundController())->RefundAmonut(
            Request::create('/', 'POST', ['refundId' => $refundId, 'refund_amount' => '10']),
            $order->id
        );

        return $order;
    }

    /** A refund REJECTED from `Processing`, which restores the line and rewrites the total upwards. */
    private function cancelARefundRequest(float $deliveryPrice, float $taxPrice): Order
    {
        [, $store] = $this->refundTenant();

        [$order, $refundId] = $this->requestARefund($store, [
            'product_price' => 10.00,
            'delivery_price' => $deliveryPrice,
            'tax_price' => $taxPrice,
            'coupon_price' => 0,
            'final_price' => 10.00 + $deliveryPrice + $taxPrice,
            'product_json' => json_encode([
                ['product_id' => self::REFUND_PRODUCT, 'name' => 'Alpha', 'variant_id' => 0,
                    'qty' => 1, 'final_price' => 10],
            ]),
        ]);

        $this->actingAs($this->makePlatformAdmin(['current_store' => $order->store_id]), 'web');
        $cancelled = (new OrderRefundController())->CancelRefundStatus(
            Request::create('/', 'POST', ['refund_id' => $refundId, 'subtotal' => 10])
        );

        $this->assertSame(200, $cancelled->status(),
            'premise: the cancellation was accepted, so the recomputation below really ran. '
            . $cancelled->getContent());

        return $order;
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function refundTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        DB::table('order_refund_settings')->insert([
            'name' => RefundPolicy::SHIPPING_DEDUCT, 'is_active' => 1,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant, $store];
    }
}
