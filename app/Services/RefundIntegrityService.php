<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * What a "refund" in this platform actually is, and what it is not.
 *
 * NEW-refund-no-gateway-call
 * --------------------------
 * `OrderRefundController::RefundAmonut()` does this and nothing else:
 *
 *     $order_refund->update(['refund_status' => 'Refunded', 'refund_amount' => $amount]);
 *     return response()->json(['status' => 'Refunded', 'message' => 'Refund Amount successfully!']);
 *
 * There is no gateway call anywhere in the refund path — not in that method,
 * not in OrderRefundController at all, and no refund driver exists in
 * PaymentService's 52 payment arms. So the merchant is told "Refund Amount
 * successfully!", the order reads 'Refunded', and NO MONEY HAS MOVED. The
 * customer's card is never credited. The record asserts a settlement that did
 * not happen.
 *
 * A second, independent defect in the same method: the amount is taken raw
 * from the request —
 *
 *     $amount = (float) preg_replace('/[^0-9.]/', '', $request->refund_amount);
 *
 * and is never compared against what the order was for, so a refund larger
 * than the order can be recorded.
 *
 * WHAT THIS SERVICE DOES, AND WHY IT IS NOT A SECOND PAYMENT SYSTEM
 * -----------------------------------------------------------------
 * It introduces NO gateway client, no credential, no endpoint and no refund
 * driver. Inventing any of those would mean inventing Paymera's (or Stripe's,
 * or PayU's) refund API from memory, which is exactly the kind of guess that
 * must not be made about money. It is one seam that answers two questions a
 * refund writer must ask before it stores anything:
 *
 *   1. {@see cappedRefundAmount()} — how much may be recorded? Implementable
 *      now, and implemented: never more than the order total, never negative.
 *
 *   2. {@see resolveRefundStatus()} — may this be recorded as SETTLED?
 *      Only when the money genuinely moved outside this platform.
 *
 * THE LINE THIS DRAWS, which is the whole point
 * ---------------------------------------------
 * For an OFFLINE payment type — cash on delivery, bank transfer, the WhatsApp
 * flow — the merchant hands the money back by hand, out of band. 'Refunded' is
 * then a TRUE statement about the world and is preserved exactly.
 *
 * For an ONLINE gateway payment, nothing happened. Recording 'Refunded' is a
 * false statement, so this returns 'Accept' instead — which is an EXISTING
 * refund status in this codebase (OrderRefundController::updateRefundStatus
 * writes it, and the views already render it), meaning approved but not
 * settled. No new status value is introduced, so nothing downstream has to
 * learn one. The merchant still sees the refund approved; they are simply no
 * longer told that a credit was issued when none was.
 *
 * That is the fail-closed posture: the absence of a gateway refund is made
 * explicit in the stored record instead of being papered over by a status that
 * implies money moved.
 *
 * @see gatewayRequirements() for exactly what each gateway would need before
 *      any of this could become a real refund. That is an owner gate, and it is
 *      recorded rather than guessed.
 */
class RefundIntegrityService
{
    /** Money moved. Only legitimate for an out-of-band settlement. */
    public const STATUS_SETTLED = 'Refunded';

    /**
     * Approved, not settled.
     *
     * An existing value, written today by
     * OrderRefundController::updateRefundStatus(), so the views and the
     * datatable already handle it.
     */
    public const STATUS_APPROVED_NOT_SETTLED = 'Accept';

    /**
     * The bases {@see refundEntitlementLimit()} can cap against, named so the caller can
     * tell a merchant WHAT their amount was reduced to rather than guessing.
     *
     * `BASIS_ORDER_TOTAL` is the pre-J39 ceiling and survives only as the null-permissive fallback
     * for an order whose lines record nothing -- see that method's docblock for why that is kept.
     *
     * `BASIS_GOODS_SHIPPING_AND_TAX` is the owner's ruling of 2026-11-30 and is a DIFFERENT fact
     * from `BASIS_AMOUNT_PAID`: the first says the ceiling is the three components added up, the
     * second says those three added to MORE than the customer was charged and the charge is what
     * bound it. A merchant told the wrong one of those tries a figure that is refused again, which
     * is the GAP-316 failure mode, so they are separate values rather than one "capped" flag.
     *
     * `BASIS_NOTHING_PAID` is the owner's `J39`-b of 2026-11-30 and is the ONLY basis that is nil
     * by construction: the ledger records that nothing was ever collected on the order, so there
     * is nothing to refund at any figure. It is deliberately NOT `BASIS_AMOUNT_PAID` with a zero
     * limit -- a merchant told "the amount was reduced to what you were paid" about an order that
     * was never paid tries a smaller number and is refused identically, which is GAP-316 exactly.
     *
     * `BASIS_NO_RECORDED_AMOUNT` is `F3` of the SECOND independent financial review, 2026-11-30,
     * and it is the second nil basis -- kept separate from `BASIS_NOTHING_PAID` for the same
     * GAP-316 reason the other five are separate. It means the platform holds NO FIGURE at all to
     * bound this refund by: the ledger states a payment but records no amount, AND the order
     * records no total either, so there is nothing for *"never refund more than the eligible
     * amount actually paid"* to be checked against. Measured on real MariaDB before it existed: a
     * `paid`/`0.00` row beside a NULL `final_price` admitted the whole goods-and-shipping ceiling,
     * because {@see boundedByWhatWasPaid()}'s guard was `$bound > 0`. The merchant's remedy is
     * different from `BASIS_NOTHING_PAID`'s -- record the order's TOTAL, not its payment -- which
     * is exactly why it needs its own value and its own sentence.
     */
    public const BASIS_GOODS = 'returned_goods';

    /**
     * The ceiling was reduced by a payout already on its way to this customer — `P04-P6-04`.
     *
     * A distinct basis rather than a flag, because it answers the merchant's actual question: the
     * figure on their screen is smaller than the goods they can see returned, and the reason is
     * that part of it has already left. Named in {@see refundsInFlightAtTheProvider()}.
     */
    public const BASIS_LESS_REFUNDS_IN_FLIGHT = 'goods_less_refunds_in_flight';
    public const BASIS_GOODS_AND_SHIPPING = 'returned_goods_and_shipping';
    public const BASIS_GOODS_SHIPPING_AND_TAX = 'returned_goods_shipping_and_tax';
    /** `GAP-1100`: a whole-order return in a store whose disclosed policy deducts the shipping. */
    public const BASIS_GOODS_AND_TAX = 'returned_goods_and_tax';
    public const BASIS_AMOUNT_PAID = 'amount_actually_paid';
    public const BASIS_NOTHING_PAID = 'nothing_recorded_as_paid';
    public const BASIS_NO_RECORDED_AMOUNT = 'no_recorded_amount_to_bound_by';
    /** `GAP-1103`: every eligible unit of this order's payment has already been refunded. */
    public const BASIS_ALREADY_REFUNDED = 'already_refunded_in_full';
    public const BASIS_ORDER_TOTAL = 'order_total';

    /**
     * WHICH FIGURE BOUNDED THE CEILING -- the owner's `J39`-b of 2026-11-30, verbatim: **"Clamp
     * against what was actually paid."**
     *
     * Always populated, for the same reason `TAX_*` is: "the bound was 540.00" cannot be told apart
     * from "there was no ledger row and the order's own total stood in for one", and those are
     * opposite facts about how much evidence the platform has that any money arrived.
     *
     * `BOUND_PAID_AMOUNT` is the authoritative one: `store_order_financials.paid_amount`, which no
     * refund path writes (asserted -- {@see amountActuallyPaid()} for the whole argument).
     *
     * THE OTHER THREE ARE THE SHAPES WITH NO SUCH FIGURE, and they are separated because the right
     * answer differs for each. `BOUND_NOTHING_PAID` is a ledger row that says nothing arrived, and
     * it refuses. The two `ORDER_TOTAL` values fall back to `orders.final_price` -- the bound that
     * shipped before this ruling -- because refusing them would refuse legitimate refunds on
     * orders older than the ledger table itself.
     */
    public const BOUND_PAID_AMOUNT = 'store_order_financials.paid_amount';
    public const BOUND_NOTHING_PAID = 'store_order_financials.nothing_paid';
    public const BOUND_ORDER_TOTAL = 'orders.final_price_no_financial_row';
    public const BOUND_ORDER_TOTAL_SILENT = 'orders.final_price_ledger_records_no_amount';
    public const BOUND_ORDER_TOTAL_CURRENCY_MISMATCH = 'orders.final_price_ledger_in_another_currency';
    public const BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT = 'orders.final_price_order_records_the_payment';

    /**
     * `GAP-1103`: the bound after this order's ALREADY-SETTLED refunds have been taken off it.
     *
     * A separate source rather than a silent reduction of one of the five above, because a reader
     * of an `audit_logs` row has to be able to tell *"the ledger says 540.00 arrived"* from
     * *"540.00 arrived and 540.00 of it has already gone back"*. `bound_before_prior_settlements`
     * carries the original answer alongside it.
     */
    public const BOUND_LESS_PRIOR_SETTLEMENTS = 'bound_less_prior_settled_refunds';

    /**
     * Ledger states that mean money arrived, so a zero `paid_amount` beside one of them is a
     * RECORDING gap rather than evidence that nothing was collected.
     *
     * Only reachable shape today: an order created `Paid` whose `final_price` was null or zero, so
     * `createForOrder()` wrote `paid_amount = 0` beside `payment_status = 'paid'` (GAP-294 measured
     * that such orders exist). Such a row must not refuse a refund on the strength of a figure its
     * own writer could not compute, so it takes the historical fallback and says so.
     */
    public const LEDGER_STATES_THAT_RECORD_A_PAYMENT = ['paid', 'partially_paid'];

    /**
     * WHERE THE TAX ARM'S FIGURE CAME FROM, or the reason it was withheld.
     *
     * One key, always populated, because "0.00 of tax" has FIVE quite different causes and a
     * caller that cannot tell them apart cannot tell a zero-rated order from one whose record
     * could not be read.
     *
     * SIX values, and TWO METHODS produce them, which is worth saying because a `@see` naming one
     * method would be wrong about a third of them. {@see taxActuallyPaid()} returns
     * `TAX_SOURCE_RECORDED`, `TAX_WITHHELD_NOT_RECORDED`, `TAX_WITHHELD_UNREADABLE` and
     * `TAX_WITHHELD_NO_RECORDED_TOTAL` -- it is only called once the whole order is known to have
     * come back. {@see refundEntitlementLimit()} supplies the other two itself, because neither is
     * a judgement about the tax column at all: `TAX_WITHHELD_PARTIAL_RETURN` is the owner's
     * scoping, and `TAX_WITHHELD_ORDER_TOTAL_FALLBACK` means the ceiling IS the recorded total,
     * which already contains whatever tax was charged.
     */
    /**
     * WHICH TOTAL THE CEILING WAS CHECKED AGAINST -- the owner's `J49`(B) ruling, and `J39`'s
     * *"Use the original recorded order amounts, not current tax settings."*
     *
     * `TOTAL_AS_RECORDED` is the ordinary answer: `orders.final_price` as stored.
     *
     * `TOTAL_BEFORE_LINE_RETURNS` means at least one line carries the `return` flag that
     * `Order::product_return()` writes, so the stored total is the amount STILL OWED rather than
     * what the customer was charged, and the original has been reconstructed by that writer's own
     * formula ({@see \App\Models\Order::originalRecordedTotalFor()}). Reported rather than
     * inferred, because the two figures differ by exactly what came back and a reader of an audit
     * row cannot otherwise tell which question was asked.
     */
    public const TOTAL_AS_RECORDED = 'orders.final_price';
    public const TOTAL_BEFORE_LINE_RETURNS = 'orders.final_price_before_line_returns';

    public const TAX_SOURCE_RECORDED = 'orders.tax_price';
    public const TAX_WITHHELD_PARTIAL_RETURN = 'partial_return';
    public const TAX_WITHHELD_NOT_RECORDED = 'no_tax_recorded';
    public const TAX_WITHHELD_UNREADABLE = 'recorded_tax_unreadable';
    public const TAX_WITHHELD_NO_RECORDED_TOTAL = 'no_recorded_total_to_bound_it';
    public const TAX_WITHHELD_ORDER_TOTAL_FALLBACK = 'order_total_fallback';

    /**
     * WHY THE SHIPPING ARM ANSWERED WHAT IT ANSWERED -- `GAP-1100` / `J1`, 2026-12-02.
     *
     * **THREE FACTS, AND 0.00 USED TO CARRY TWO OF THEM.** The arm reads 0.00 for a partial return
     * (the owner scoped the shipping to the whole order coming back) and now ALSO for a store whose
     * disclosed policy is that shipping is deducted. Those are opposite facts about one merchant,
     * and a refusal asserted without its reason is this repository's own recorded trap: a test that
     * asks only *"is the shipping 0.00"* passes whether the policy gate works or the fixture simply
     * failed to return every line.
     */
    public const SHIPPING_RECORDED_WHOLE_ORDER = 'orders.delivery_price';
    public const SHIPPING_WITHHELD_PARTIAL_RETURN = 'partial_return';
    public const SHIPPING_WITHHELD_POLICY = 'store_does_not_offer_a_shipping_refund';
    /** The order-total fallback arm: no shipping arm ran at all, so there is no reason to give. */
    public const SHIPPING_WITHHELD_ORDER_TOTAL_FALLBACK = 'order_total_fallback';

    /**
     * HOW THE TAX WAS CHARGED -- i.e. is `orders.tax_price` already INSIDE the line prices, or was
     * it added on top of them? `F1` of the SECOND independent financial review, 2026-11-30.
     * =============================================================================================
     *
     * WHY THIS EXISTS, AND WHY IT IS NOT A RESTATEMENT OF `paid_ceiling_applied`. The tax
     * completion used to be gated on `! $entitlement['paid_ceiling_applied']`, and that flag is
     * `cents(goods + shipping + tax) > cents(paid_amount)`, which is **TRUE FOR ANY COUPONED
     * ORDER** because the order's lines are stored PRE-coupon. So the completion was suppressed and
     * the customer's tax never came back. MEASURED on the canonical 500/20/20 order through the
     * screen's own posted figure: a 5.00 coupon stored a 520.00 payout against 535.00 charged and
     * collected, `capped = false`, `tax_added = 0.00`, and the merchant was told nothing.
     *
     * **ONE FLAG WAS CARRYING THREE DIFFERENT FACTS** -- inclusive-tax pricing, an un-prorated
     * coupon, and a part-paid or written-down order -- and the completion needs exactly one of
     * them. These four values are that one fact, named.
     *
     * THE ARITHMETIC, from `Cart::cart_list_cookie()` and `Api\ApiController::cart_list()` read key
     * by key (see {@see refundEntitlementLimit()}'s docblock for the quotations):
     *
     *     exclusive:  final_price = lines − coupon + shipping + tax
     *     inclusive:  final_price = lines − coupon + shipping          (guest basket only)
     *
     * so, with `goods` being the whole order's line value (which is what the whole-order predicate
     * guarantees):
     *
     *     excess := (goods + shipping + tax) − final_price = coupon + (inclusive ? tax : 0)
     *
     * THE COUPON IS SUBTRACTED FIRST AND THAT ORDER IS LOAD-BEARING. Comparing the excess with the
     * TAX alone reads an order whose coupon happens to equal its tax as inclusive -- the 20.00/
     * 20.00 row of the measured sweep. `CHARGE_TAX_ON_TOP` is therefore tested first.
     *
     * `CHARGE_NOT_DECOMPOSABLE` IS THE THIRD SHAPE AND IT IS REAL, not a defensive arm: an order
     * whose `final_price` a PRIOR SETTLED REFUND has written down has an excess matching neither
     * expression. The completion is withheld there, which is the conservative direction and the
     * same answer the old clamp gave. `RefundSettlementCarriesTheTaxTest::
     * test_the_charge_shape_separates_inclusive_pricing_from_a_coupon` drives all three plus the
     * collision, in both directions.
     *
     * WHAT THIS IS NOT. It is not a claim about the store's CURRENT `price_type` setting -- the
     * ruling excludes current tax settings in terms -- and it reads no `Tax` row. It is a question
     * about the four figures the ORDER itself recorded, which is what *"use the original recorded
     * order amounts"* asks for.
     */
    public const CHARGE_TAX_ON_TOP = 'tax_charged_on_top_of_the_lines';
    public const CHARGE_TAX_INSIDE_THE_LINES = 'tax_already_inside_the_lines';
    public const CHARGE_NOT_DECOMPOSABLE = 'charge_does_not_decompose';
    public const CHARGE_NO_RECORDED_TOTAL = 'no_recorded_total_to_decompose';

    /**
     * Payment types the merchant settles by hand, for which 'Refunded' is a
     * true statement without any gateway call.
     *
     * The same list as PaymentVerificationService::OFFLINE_PAYMENT_TYPES, for
     * the same reason, plus the spellings the COD path accepts.
     */
    public const OFFLINE_PAYMENT_TYPES = [
        'cod',
        'cash_on_delivery',
        'cash',
        'bank_transfer',
        'whatsapp',
        'telegram',
        /*
         * 'pos' AND 'lottery product' follow the same two entries in
         * PaymentVerificationService::OFFLINE_PAYMENT_TYPES, and the coupling is asserted by
         * RefundIntegrityTest::test_the_offline_list_agrees_with_the_payment_verification_seam --
         * which is what caught this when only the payment list was updated.
         *
         * The reason is the same in both directions and is the assertion's own message: a type
         * settled off-platform for PAYMENT is settled off-platform for REFUND too. A POS refund is
         * cash handed back at the counter and a lottery settlement is the module's own; neither has
         * a gateway to call, so 'Refunded' is a true statement without one.
         */
        'pos',
        'lottery product',
    ];

    /**
     * Whether a gateway refund driver exists for a payment type.
     *
     * **IT IS NOW THE LOOKUP THIS DOCBLOCK PROMISED.** It read *"Hardcoded false, and deliberately
     * a method rather than a constant: it is the single place that becomes a real lookup on the day
     * a refund driver is written"* -- and the owner's `I6` ruling of 2026-12-02 is that day:
     * *"Implement supported refund rails through the existing financial architecture."* So the
     * answer is derived from {@see \App\Services\Payments\Refunds\RefundDriverRegistry}, which
     * is the sibling of `CaptureVerifierRegistry` for the other direction of the same money.
     *
     * **THE ANSWER IS NOW `true` FOR EXACTLY TWO TYPES — `stripe` AND `braintree` — AND `false` FOR
     * EVERY OTHER. THIS PARAGRAPH SAID "STILL `false` FOR EVERY TYPE" UNTIL 2026-12-06, AND THEN
     * "EXACTLY ONE" FOR PART OF THAT DAY.** It is corrected rather
     * than deleted because the measurement it rested on was right and is the reason the rail could
     * be built at all: the refund contracts available in this repository (ten vendored provider
     * SDKs) and the captures that were identifiable here (three rails) did not intersect, so a
     * refund had no provider identifier to name. That was `I6`'s *"Missing credentials or provider
     * capabilities are genuine dependencies, not authorization to fabricate functionality"* as a
     * measurement rather than a position. **What it was NOT is a credential dependency.** The
     * missing identifier for Stripe was a value this server already held at initiation and dropped
     * at the redirect; `StripeCaptureHandoff` now carries it across the return and binds it to the
     * order, so axis B gained a member and `P04-P6-05` closed for that one gateway. **Braintree
     * followed within the day and taught the sharper lesson:** its entry in the "no capture
     * reference" list was measured on the INITIATION leg, where it really does mint nothing but a
     * browser client token — and Braintree's capture is taken on the RETURN leg, where
     * `BraintreeController::storeGetBraintreeStatus()` held the provider's own transaction id and
     * discarded it. So that axis-B census asked one leg of a two-leg question. The remaining
     * gateways are still on one axis or the other **as measured on their initiation legs**, which
     * has not been re-done for them, and which is why this method is a lookup and not a literal in
     * either direction.
     *
     * The premise case that pins this is
     * `RefundIntegrityTest::test_the_registry_holds_exactly_the_rails_this_platform_has_built`, which asserts both
     * halves — which gateways have a rail, and that every other one still does not. It has been
     * RENAMED TWICE, once per rail; the two old names are written here apart from their class
     * because neither method exists and `CitedTestMethodsExistTest` rightly refuses a citation of
     * one that does not: first test_no_gateway_refund_driver_exists, then
     * test_exactly_one_gateway_has_a_refund_driver. **The second rename is the instructive one:
     * that case went on PASSING when the second driver landed** — its body asserted four named
     * types have no rail and that stripe has one, and all five statements stayed true — so only its
     * NAME was false, and nothing failed. The count is now asserted in the body as well, so a third
     * rail cannot land silently.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * **WHO ACTUALLY CALLS THIS, MEASURED -- THIS DOCBLOCK NAMED FOUR AND WAS WRONG ABOUT TWO**
     * (`F6`(a) of the second authorization review)
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * It read: *"the four callers that depend on this being honestly `false` -- this service,
     * `OrderReplacement` twice, and `App\Support\Metrics\CompletedRefunds`"*.
     *
     *   - **`CompletedRefunds` DOES NOT CALL IT.** It MENTIONS it in prose, while explaining that
     *     it reads `store_wallet_transactions.type = 'order_refunded'` *instead of*
     *     `order_refunds.refund_status` -- the opposite of depending on it. A reader who believed
     *     the list would have thought a metric was guarded by this method and it is not.
     *   - **`OrderReplacement` called it ONCE in source**, from `paymentVerdict()`, whose two
     *     INVOCATION PATHS (the gate and the locked re-check) are what *"twice"* was reaching for
     *     -- and since `GAP-1107` it does not call it at all, because a registered driver is a
     *     capability and not evidence that a customer was refunded.
     *
     * The live callers are {@see settlementStatusFor()} and {@see resolveRefundStatus()}, both in
     * this class.
     * `GatewayRefundRailTest::test_the_lookup_answers_false_for_every_payment_type_without_a_rail`
     * enumerates them rather than quoting a remembered number, which is why this paragraph gives
     * the measurement and not a figure to keep in step by hand. **That case was renamed from
     * `…_in_the_product` when the first rail landed**, because its old name asserted of the whole
     * product what is now true only of the other forty-nine gateways.
     *
     * RESOLVED THROUGH THE CONTAINER rather than `new`, so a test (and a future driver) can bind a
     * registry.
     */
    public function hasGatewayRefundDriver(?string $paymentType): bool
    {
        return app(\App\Services\Payments\Refunds\RefundDriverRegistry::class)
            ->supports($paymentType);
    }

    /**
     * WHY a payment type has no refund rail, as one of `RefundDriverRegistry`'s four causes.
     *
     * Separate from {@see hasGatewayRefundDriver()} because *"no"* and *"no, because"* are
     * different answers and this repository keeps re-finding that a refusal nobody can read is the
     * trap (`GAP-316`). `null` when a rail DOES exist.
     */
    public function gatewayRefundUnsupportedReason(?string $paymentType): ?string
    {
        return app(\App\Services\Payments\Refunds\RefundDriverRegistry::class)
            ->unsupportedReason($paymentType);
    }

    /**
     * MAY THIS OUTCOME BE RECORDED AS A SETTLED REFUND? -- the owner's `I6` sentence *"Never label
     * an approved request as refunded before genuine settlement evidence exists"*, as a gate rather
     * than as a rule somebody has to remember.
     *
     * FOUR CONDITIONS, AND EVERY ONE IS NECESSARY -- **THIS DOCBLOCK SAID "TWO" AND THE METHOD
     * ENFORCED NEITHER OF THEM FOR AN OFFLINE TYPE** (`GAP-1108`, independent financial review):
     *
     *   1. the outcome, where there is one, is a genuine settlement -- which
     *      {@see \App\Services\Payments\Refunds\RefundOutcome} cannot be constructed as without the
     *      provider's own reference;
     *   2. the amount the provider settled is the amount that was asked for;
     *   3. it settled in the currency that was asked for;
     *   4. for an online type, an outcome exists AND the payment type still has a driver at the
     *      moment the status is written. The driver half is not redundant: one removed between the
     *      call and the write would otherwise let an outcome from a rail that no longer exists set
     *      `Refunded`.
     *
     * **WHAT WAS WRONG, MEASURED IN BOTH HALVES.**
     *
     * (a) `in_array($type, OFFLINE_PAYMENT_TYPES)` returned `STATUS_SETTLED` **before the outcome
     * was looked at**, so `settlementStatusFor('bank_transfer', RefundOutcome::rejected('provider
     * said no'))` answered `Refunded`, and so did `cod`. A provider's explicit refusal was
     * discarded for all eight offline types, and this docblock's own sentence was false for them.
     *
     * (b) The gate took a type and an outcome and **nothing else**, while `RefundOutcome::settled()`
     * deliberately carries `settledMinorUnits` and `currencyCode` and `RefundDriver`'s rules 2 and
     * 3 require idempotency keyed on `order_refunds.id + order_id + amount` plus a currency
     * refusal. `RefundOutcome::settled('prov_ref_1', 1, 'JPY')->isGenuineSettlement()` is **true**,
     * so a provider settling ONE MINOR UNIT IN THE WRONG CURRENCY would have set `Refunded` on a
     * 540.00 refund. It could not have compared them: it never saw the refund row or the order. The
     * expected figures are now parameters, which is the seam's CONTRACT fixed before a driver
     * exists rather than after one.
     *
     * A NULL OUTCOME IS NOT UNIFORMLY A REFUSAL, AND THAT ASYMMETRY IS THE WHOLE OFFLINE ARM. For
     * an offline type the merchant hands the cash back themselves, so there is no provider to ask
     * and `Refunded` is a true statement with no outcome at all -- `OFFLINE_PAYMENT_TYPES`' own
     * note, and `RefundIntegrityTest::test_an_offline_payment_is_still_recorded_as_settled` would
     * go red if that changed, taking every cash-on-delivery refund in the product with it. For an
     * online type a null outcome IS a refusal. What is no longer true is that an offline type
     * ignores an outcome it WAS handed.
     *
     * A CALLER THAT STATES NO EXPECTED AMOUNT OR CURRENCY SKIPS CHECKS 2 AND 3 rather than failing
     * them, so the pre-`GAP-1108` contract is preserved for a caller that cannot supply one. The
     * owner's sentence is about what may be LABELLED refunded, and a caller with no figure to
     * compare has not disagreed with the provider about anything.
     *
     * @param  int|null    $expectedMinorUnits  the refund's own amount in the capture currency's
     *                                          smallest unit; null states no expectation
     * @param  string|null $expectedCurrency    ISO 4217 from the capture, never from a request;
     *                                          null or empty states no expectation
     */
    public function settlementStatusFor(
        $paymentType,
        ?\App\Services\Payments\Refunds\RefundOutcome $outcome,
        string $site,
        ?int $expectedMinorUnits = null,
        ?string $expectedCurrency = null
    ): string {
        $type = strtolower(trim((string) $paymentType));
        $offline = in_array($type, self::OFFLINE_PAYMENT_TYPES, true);

        /* CONDITION 1, AND IT IS ASKED BEFORE THE OFFLINE ARM. An answer was obtained from a
           provider and it is not a settlement; discarding it because the type happens to be
           settled by hand is `GAP-1108`(a). */
        if ($outcome !== null && ! $outcome->isGenuineSettlement()) {
            Log::warning('Refund recorded as approved but NOT settled: the provider answer is not a settlement', [
                'site' => $site,
                'payment_type' => $type !== '' ? $type : null,
                'offline_type' => $offline,
                'outcome_state' => $outcome->state,
                'outcome_reason' => $outcome->reason,
                'stored_status' => self::STATUS_APPROVED_NOT_SETTLED,
                'reason' => 'I6: "Never label an approved request as refunded before genuine '
                    . 'settlement evidence exists." A rejected, pending or unavailable answer is '
                    . 'not settlement evidence, and an offline payment type does not make it one.',
            ]);

            return self::STATUS_APPROVED_NOT_SETTLED;
        }

        /* CONDITIONS 2 AND 3. `critical`, and the level is the same one `amountActuallyPaid()` uses
           for a currency disagreement between two records of one payment: a provider that settled
           a different amount or a different currency from the one it was asked for is a
           reconciliation break, not routine operation. */
        if ($outcome !== null) {
            $disagreement = $this->settlementDisagreement($outcome, $expectedMinorUnits, $expectedCurrency);

            if ($disagreement !== null) {
                Log::critical('Refund NOT recorded as settled: the provider settled something other than this refund', [
                    'site' => $site,
                    'payment_type' => $type !== '' ? $type : null,
                    'disagreement' => $disagreement,
                    'provider_reference' => $outcome->providerReference,
                    'settled_minor_units' => $outcome->settledMinorUnits,
                    'settled_currency' => $outcome->currencyCode,
                    'expected_minor_units' => $expectedMinorUnits,
                    'expected_currency' => $expectedCurrency,
                    'stored_status' => self::STATUS_APPROVED_NOT_SETTLED,
                    'reason' => 'I6 requires a refund to respect "original captured payments, '
                        . 'currency, partial refunds". RefundDriver rule 2 keys idempotency on '
                        . 'order_refunds.id + order_id + amount and rule 3 refuses a currency '
                        . 'disagreement rather than converting. A settlement that is not THIS '
                        . 'refund must not label THIS refund.',
                ]);

                return self::STATUS_APPROVED_NOT_SETTLED;
            }
        }

        if ($offline) {
            /* No gateway to call, so no provider evidence exists OR is needed. Behaviour preserved
               exactly for a null outcome: {@see resolveRefundStatus()} is the authority for this
               arm and `RefundSettlementEvidenceGateTest` asserts the two agree for every type. */
            return self::STATUS_SETTLED;
        }

        /* CONDITION 4. */
        if ($outcome === null || ! $this->hasGatewayRefundDriver($type)) {
            Log::warning('Refund recorded as approved but NOT settled: no provider settlement evidence', [
                'site' => $site,
                'payment_type' => $type !== '' ? $type : null,
                'outcome_state' => $outcome?->state,
                'outcome_reason' => $outcome?->reason,
                'has_driver' => $this->hasGatewayRefundDriver($type),
                'unsupported_reason' => $this->gatewayRefundUnsupportedReason($type),
                'stored_status' => self::STATUS_APPROVED_NOT_SETTLED,
                'reason' => 'I6: "Never label an approved request as refunded before genuine '
                    . 'settlement evidence exists." A settled status needs the provider\'s own '
                    . 'refund reference and a live driver for the type.',
            ]);

            return self::STATUS_APPROVED_NOT_SETTLED;
        }

        return self::STATUS_SETTLED;
    }

    /**
     * WHICH of conditions 2 and 3 a settled outcome failed, or `null` when it failed neither.
     *
     * A NAMED CAUSE RATHER THAN A BOOLEAN, for the reason this repository keeps re-finding: a
     * refusal nobody can read is the trap (`GAP-316`), and *"the provider settled a different
     * amount"* and *"the provider settled in another currency"* send a reader to different places.
     *
     * THE CURRENCY COMPARISON IS CASE-INSENSITIVE AND TRIMMED. ISO 4217 is a code, not a spelling,
     * and a provider answering `usd` has not disagreed with `USD` about anything.
     *
     * **"AN EMPTY EXPECTED CURRENCY STATES NO EXPECTATION" WAS THIS DOCBLOCK'S OWN SENTENCE AND IT
     * WAS WRONG -- `GAP-1226`.** It is kept here because the distinction it missed is the whole
     * point: `null` states no expectation (the caller has none, and that contract is pinned), while
     * an EMPTY STRING is a caller that tried to state one and had nothing to state. The live caller
     * passes `(string) ($order->currency_code ?? '')`, so a NULL `orders.currency_code` -- which
     * {@see amountActuallyPaid()} establishes as a real historical shape -- turned the gate off. The
     * arm at the end of this method now refuses it; the reasoning is there.
     *
     * An empty code on the OUTCOME is a different arm -- **and that one is UNREACHABLE BY
     * CONSTRUCTION, which is worth saying so nobody writes a test expecting to reach it.** `GAP-1110` made
     * `RefundOutcome::settled()` refuse an empty currency, and this method is only ever handed an
     * outcome that has already passed `isGenuineSettlement()`, so `$settled` cannot be empty. The
     * arm is kept because the alternative is reading an absence as AGREEMENT, which is the
     * direction `RefundDriver` rule 3 exists to forbid -- a defence that costs one comparison and
     * survives a change to either constructor.
     *
     * @return string|null
     */
    private function settlementDisagreement(
        \App\Services\Payments\Refunds\RefundOutcome $outcome,
        ?int $expectedMinorUnits,
        ?string $expectedCurrency
    ): ?string {
        if ($expectedMinorUnits !== null && $outcome->settledMinorUnits !== $expectedMinorUnits) {
            return 'the provider settled ' . var_export($outcome->settledMinorUnits, true)
                . ' minor units and this refund is ' . $expectedMinorUnits;
        }

        $expected = strtoupper(trim((string) $expectedCurrency));
        $settled = strtoupper(trim((string) $outcome->currencyCode));

        if ($expected !== '' && $settled !== '' && $settled !== $expected) {
            return 'the provider settled in ' . $settled . ' and this refund is in ' . $expected;
        }

        if ($expected !== '' && $settled === '') {
            return 'the provider named no currency and this refund is in ' . $expected;
        }

        /*
         * `GAP-1226` -- AN EXPECTATION THAT COULD NOT BE STATED IS NOT THE SAME AS NO EXPECTATION,
         * AND BOTH ARMS ABOVE READ IT AS AGREEMENT.
         *
         * `$expectedCurrency === null` means the CALLER has no expectation: that is the documented
         * contract above and `RefundSettlementEvidenceGateTest::
         * test_the_amount_and_currency_checks_are_skipped_only_when_nothing_was_asked` pins it. An
         * EMPTY STRING is a different fact -- the caller tried to state one and had nothing to
         * state. `OrderRefundController::RefundAmonut()` passes `(string) ($order->currency_code ??
         * '')`, and `amountActuallyPaid()`'s own note establishes a NULL `orders.currency_code` as a
         * real historical shape, so for that population the gate built to stop *"a provider settling
         * one minor unit in the wrong currency"* compared the amount and not the currency.
         *
         * MEASURED through the service: `settlementStatusFor('paypal', RefundOutcome::settled(
         * 'ref', 54000, 'EUR'), …, 54000, '')` answered **Refunded**, and the same call with
         * `'USD'` answered **Accept**.
         *
         * REFUSING IS `RefundDriver` RULE 3's OWN DIRECTION. That rule refuses a currency
         * disagreement rather than converting; reading an absence as agreement is the one direction
         * it forbids. The opposite reading -- *"unknown is not different"* -- is the right one for
         * `amountActuallyPaid()`, where the absence is in a STORED record and treating it as a
         * disagreement would loosen a bound. Here the absence is in the EXPECTATION handed to a
         * gate, and treating it as agreement is the loose direction. The two notes are not in
         * conflict; they are the same principle applied to opposite positions.
         *
         * INERT TODAY: `DRIVERS` is empty, so the live caller always passes `null` as the outcome
         * and this method is never reached. It is written now for the same reason `GAP-1109` wired
         * the gate at all -- the day a driver lands, THIS line refuses rather than settles.
         *
         * **AND IT IS A DEPENDENCY FOR THAT DRIVER, WHICH IS WORTH STATING RATHER THAN DISCOVERING.**
         * On the day one lands, an order whose `currency_code` is NULL can no longer reach
         * `STATUS_SETTLED` through this door at all -- the conservative answer, and `I6`'s own
         * (*"Missing credentials or provider capabilities are genuine dependencies, not
         * authorization to fabricate functionality"*) -- but the merchant's message is then chosen
         * by `$targetStatus` and would read *"no gateway refund was issued"* about one that was. The
         * POPULATION IS BOUNDED AND MEASURED: `Order`'s `creating` hook stamps `currency_code` from
         * `OrderCurrencyStamp::codeFor()` whenever it is empty, so only rows written before that
         * hook can be NULL. The driver's dependencies are recorded on `GAP-1116`; this is one of
         * them, and the remedy is to populate the column rather than to loosen the gate.
         */
        if ($expected === '' && $expectedCurrency !== null) {
            return 'this refund\'s own currency cannot be stated, so the provider\'s '
                . ($settled !== '' ? $settled : 'unnamed')
                . ' settlement cannot be checked against it';
        }

        return null;
    }

    /**
     * The refund status that may honestly be stored.
     *
     * @param  mixed  $paymentType  The order's payment type.
     * @param  mixed  $amount       The amount being recorded, for the log.
     * @param  string $site         A `Class::method` marker for the log.
     */
    public function resolveRefundStatus($paymentType, $amount, string $site): string
    {
        $type = strtolower(trim((string) $paymentType));

        if (in_array($type, self::OFFLINE_PAYMENT_TYPES, true)) {
            // The merchant hands the cash back themselves. Nothing to call,
            // and 'Refunded' is accurate. Behaviour preserved exactly.
            return self::STATUS_SETTLED;
        }

        /*
         * `I6` -- THE EXISTENCE OF A DRIVER IS NOT EVIDENCE THAT IT RAN, AND THIS BRANCH USED TO
         * TREAT IT AS IF IT WERE.
         * =========================================================================================
         *
         * It read *"Unreachable today. Left here so that adding a driver does not also require
         * finding this branch"* and returned `STATUS_SETTLED` -- i.e. the moment any driver existed
         * for a type, every refund on that type would be LABELLED `Refunded` **before any call was
         * placed**. That is precisely the owner's prohibition: *"Never label an approved request as
         * refunded before genuine settlement evidence exists."*
         *
         * IT WAS LATENT AND MY OWN CHANGE MADE IT CHEAPER TO REACH, which is why it is closed here
         * rather than left: `hasGatewayRefundDriver()` was a hardcoded `return false` and is now a
         * registry lookup, so this branch goes live on the day somebody adds ONE ROW to
         * `RefundDriverRegistry::DRIVERS` -- exactly the "adding a driver does not require finding
         * this branch" the comment promised, with the consequence the comment did not say. Found by
         * reviewing my own diff against the `tenant-authz-reviewer` checklist.
         *
         * SO IT REFUSES, AND NAMES WHERE THE QUESTION BELONGS. This method is handed a payment type
         * and an amount; it is never handed a provider's answer, so it CANNOT know whether money
         * moved and must not say that it did. {@see settlementStatusFor()} is the method that takes
         * a {@see \App\Services\Payments\Refunds\RefundOutcome} and can.
         *
         * IT WAS *"A TIGHTENING WITH NO BEHAVIOURAL FOOTPRINT TODAY"* AND IT HAS ONE NOW. That
         * sentence said *"the registry is empty, so this branch is unreachable either way and every
         * online type still resolves to `STATUS_APPROVED_NOT_SETTLED` through the arm below"*.
         * `P04-P6-05` registered a Stripe driver on 2026-12-06 and a Braintree one the same day, so
         * this branch is LIVE for both and the tightening is the only thing standing between a
         * gateway refund that was never placed and a `Refunded` label. THE ANSWER IS UNCHANGED -- `STATUS_APPROVED_NOT_SETTLED`
         * either way, which is why no caller of this method moved -- and what changed is which log
         * line says so. `GatewayRefundRailTest` pins both halves, and the live refund door no longer
         * asks this question at all: it asks {@see settlementStatusFor()} with the provider's own
         * answer.
         */
        if ($this->hasGatewayRefundDriver($type)) {
            Log::warning('Refund recorded as approved but NOT settled: a driver exists and was not asked', [
                'site' => $site,
                'payment_type' => $type !== '' ? $type : null,
                'amount' => (string) $amount,
                'stored_status' => self::STATUS_APPROVED_NOT_SETTLED,
                'reason' => 'I6: the existence of a refund driver is not evidence that it ran. '
                    . 'This method is never handed the provider\'s answer, so it cannot know '
                    . 'whether money moved. Use settlementStatusFor() with the RefundOutcome.',
            ]);

            return self::STATUS_APPROVED_NOT_SETTLED;
        }

        Log::warning('Refund recorded as approved but NOT settled: no gateway refund was made', [
            'site' => $site,
            'payment_type' => $type !== '' ? $type : null,
            'amount' => (string) $amount,
            'stored_status' => self::STATUS_APPROVED_NOT_SETTLED,
            'reason' => 'There is no refund driver for this payment type anywhere in the '
                . 'platform, so no money has moved. Recording "Refunded" would assert a '
                . 'settlement that did not happen.',
            'owner_action' => 'See RefundIntegrityService::gatewayRequirements().',
        ]);

        return self::STATUS_APPROVED_NOT_SETTLED;
    }

    /**
     * E13 REQUIREMENT E — THE REFUSAL NOW HAS A DESTINATION, not just a log line.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * **A DESTINATION IS NOT A SCREEN: THIS METHOD HAS NO PRODUCTION CALLER AND NO VIEW**
     * (`F6`(b) of the second authorization review, 2026-12-02)
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * Measured tree-wide across `app/`, `resources/` and `routes/`: this method's own declaration
     * and two docblock mentions, one of them in `RefundOutcome`, which claimed a `PENDING` outcome
     * *"goes on appearing in `RefundIntegrityService::awaitingSettlement()"* — i.e. told a reader
     * that such a refund is visible somewhere. It is not. That note is corrected.
     *
     * The method is the SUBJECT D-15 condition 6's *"pending review"* half needed in code, and the
     * argument below for why it needs no table stands. What it does not yet have is a caller, so
     * the review surface exists as a query and not as a surface. That is stated here rather than
     * implied, because the paragraphs below read as though somebody were looking at it.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHAT WAS MISSING, precisely
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * D-15 condition 6 is *"refusal-and-pending-review, never auto-replacement"*, and the REFUSAL
     * half has worked since this service existed: a refund with no driver is stored as
     * `STATUS_APPROVED_NOT_SETTLED` rather than `Refunded`, so nothing claims money moved that did
     * not. The **PENDING REVIEW** half was a `Log::warning`. A log line is a refusal nobody
     * reads — and `grep -rn "pending.review|pendingReview|PENDING_REVIEW|needs_review" app/`
     * returned **zero**, so there was no subject in code for that half of the condition at all.
     *
     * This is that subject, and it needed no migration: a refund awaiting settlement is already
     * fully described by `order_refunds.refund_status`. Inventing a table for a state the data
     * already carries would make the review surface disagree with the refunds themselves the first
     * time one was updated by any other path.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * WHY `APPROVED_NOT_SETTLED` IS THE WHOLE LIST, AND WHY THAT IS NOT A BUG
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * `hasGatewayRefundDriver()` answers `false` for every type -- `RefundDriverRegistry` is
     * empty and carries the measurement that makes it so -- so **every** online refund lands here, not
     * a subset. That is the honest state of the platform: no refund driver has been written, so no
     * online refund has ever settled automatically, and the queue is every one of them. It is
     * stated rather than filtered down to look smaller, because the size of this list IS the
     * finding — and on the day a driver exists, `resolveRefundStatus()` starts returning
     * `STATUS_SETTLED` for that type and those rows stop appearing here without this method
     * changing.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     * STORE-SCOPED BY ARGUMENT, and NOT for the reason this docblock used to give
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * This said: *"`OrderRefund` carries no `StoreScope` and is not in `config/tenancy.php`'s
     * `scoped_models`, so a bare query reaches every tenant's refunds (CLAUDE.md)."* **That is
     * FALSE, measured in the booted container 2026-11-26:** `getGlobalScopes()` answers
     * `[StoreScope]`, `scoped_models` membership is `true`, and `StoreScope::isActiveFor()` is
     * `true`. `OrderRefund` is one of the ELEVEN models CLAUDE.md lists as really filtering, and
     * CLAUDE.md's table has said so throughout -- the citation was to a claim the cited file
     * does not make.
     *
     * The CODE is right and unchanged; only the stated reason was wrong, which is the dangerous
     * kind: a reader trusts a security docblock and builds on it. Two things actually justify
     * the explicit predicate, and both survive the correction. (1) `withoutGlobalScopes()` is
     * called here deliberately, so whatever the scope would have contributed is dropped and the
     * predicate below is the ONLY tenant control on this query. (2) `config/tenancy.php` sets
     * `null_tenant => 'open'`, so even with the scope active it adds no predicate for a
     * principal that resolves no tenant -- CLAUDE.md's standing rule is never to let the scope
     * be the only tenant check. A review surface that showed one merchant another's refunds
     * would be a cross-tenant disclosure of money.
     *
     * READ-ONLY, and it introduces no refund or settlement behaviour — D-31 requirement 9 and
     * D-15 condition 3. It reports; it does not pay anybody.
     *
     * @return \Illuminate\Support\Collection
     */
    public function awaitingSettlement($storeId, int $limit = 200)
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            /*
             * No store, no answer. Returning everything would be the cross-tenant disclosure this
             * method exists to avoid, and "all stores" is never what a caller meant.
             *
             * AND THIS GUARD DOES NOT CURRENTLY BITE, which is worth saying rather than implying.
             * Removing it leaves the tests green, because `(int) null`, `(int) ''` and
             * `(int) 'not-a-store'` are all `0`, so the predicate below becomes
             * `where store_id = 0` and matches nothing anyway. It is kept for two reasons: it
             * states the intent where a reader will look for it, and it survives a change to the
             * predicate -- the day somebody makes the store clause conditional, or widens it to a
             * `whereIn`, the coercion stops saving us and this is the only thing that does.
             */
            return collect();
        }

        try {
            return \App\Models\OrderRefund::withoutGlobalScopes()
                ->where('store_id', (int) $storeId)
                ->where('refund_status', self::STATUS_APPROVED_NOT_SETTLED)
                ->orderBy('id')
                ->limit($limit)
                ->get();
        } catch (\Throwable $theQueryFailed) {
            /* An absent table or a renamed column must not take a merchant's finance screen down
               with it. The same failure direction `GatewayReference::unreconciled()` takes. */
            Log::warning('Refunds awaiting settlement could not be listed.', [
                'store_id' => $storeId,
                'reason' => $theQueryFailed->getMessage(),
            ]);

            return collect();
        }
    }

    /**
     * Whether a stored status would be claiming that money moved.
     *
     * For a caller that wants to branch rather than take the status.
     */
    public function mayRecordAsSettled($paymentType): bool
    {
        return $this->resolveRefundStatus($paymentType, 0, __METHOD__) === self::STATUS_SETTLED;
    }

    /**
     * WHAT A REFUND MAY BE CAPPED AGAINST — the OWNER'S J39 / `RET-005` RULING, 2026-11-29,
     * **AS EXTENDED BY THEIR TAX RULING OF 2026-11-30**.
     * =============================================================================================
     *
     * **"Goods plus shipping."** Verbatim. Cap at the value of the returned lines, plus the
     * shipping actually charged **when the whole order comes back**.
     *
     * **AND THE TAX, ON THE SAME CONDITION.** Verbatim, 2026-11-30: *"A full refund must include
     * the applicable tax **actually paid by the customer**, in addition to the refundable goods and
     * shipping amounts. **Use the original recorded order amounts, not current tax settings.** …
     * **Never refund more than the eligible amount actually paid.**"* So the ceiling for a
     * whole-order return is goods + shipping + tax, bounded by what the order records the customer
     * as having been charged. The section headed TAX below used to say the 20.00 of tax on the
     * 540.00 fixture *"sits outside the ceiling"*; that was true under the first ruling and is
     * now INVERTED rather than deleted, so the two readings stay comparable.
     *
     * WHAT THIS REPLACES, measured before it existed: `RefundAmonut()` passed `$order->final_price`
     * as the ceiling, so the limit on a refund was the ORDER'S OWN TOTAL however little had come
     * back. A one-unit return worth 100.00 on a 540.00 order admitted a **540.00** refund, and
     * because 540.00 WAS the ceiling it was not even reported as capped. Both halves of that are
     * closed: `cappedRefundAmount()` now receives the limit this method computes, and it therefore
     * reports `capped` at the figure a merchant can actually be refused on.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * "THE WHOLE ORDER CAME BACK" — SAID EXACTLY, because the ruling turns on it
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * EVERY LINE AND EVERY UNIT, read from the order's own `product_json`:
     *
     *   1. every line has nothing left on it — its remaining `qty` is 0; and
     *   2. at least one unit is recorded as returned — some line carries a positive `refunded_qty`.
     *
     * Condition 2 is what stops an order nobody returned anything from (no counters, every line at
     * `qty 0` only because the data says so) from being read as a whole-order return and collecting
     * the shipping. A line whose `qty` is not a readable number counts as NOT empty, so an
     * unreadable shape WITHHOLDS the shipping rather than granting it — the conservative direction
     * for a money ceiling, and the same posture `product_return()` takes on a shape it cannot read.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE GOODS FIGURE IS SERVER-COMPUTED, AND THAT IS THE WHOLE REASON IT IS NOT THE OBVIOUS ONE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * `order_refunds.product_refund_price` looks like the answer and is NOT usable: it is the
     * SHOPPER'S own `product_sub_total`, posted to the storefront door and stored after nothing but
     * a 32-character truncation. CLAUDE.md's standing rule is that a predicate built from
     * caller-supplied input is not a check. The authoritative figure is the per-line
     * `refunded_value` counter, which `AccountProfileController::order_refund_request()` computes
     * as `priceBefore - final_price` for each line it reduces — the same counter `RET-007`'s
     * "the original sale is reconstructable" claim already rests on, so this reads evidence the
     * platform already maintains rather than introducing a second record of the same fact.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE FALLBACK IS NULL-PERMISSIVE, DELIBERATELY, AND IT IS THE RISKIEST THING HERE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * When NO line carries a counter at all — a legacy order, a refund row written by hand, or an
     * order whose lines were replaced — the limit falls back to the order total, which is exactly
     * the pre-ruling ceiling. Capping such a refund at 0.00 would make every pre-existing refund
     * unpayable, which is a worse outcome than the one the ruling exists to prevent and is not what
     * was asked for. It is the same reasoning `RefundStock`'s clamp records for the same counter,
     * and it is LOGGED so a rising count is visible rather than silent.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * WHAT THIS DOES **NOT** DECIDE, named rather than left to be rediscovered
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * TAX — INVERTED ON THE RULING OF 2026-11-30, AND THE SOURCE IS THE NARROW PART.
     *
     * This said: *"`orders.tax_price` is a third, order-level column and is neither goods nor
     * shipping, so on a 500.00 + 20.00 delivery + 20.00 tax order a FULL return caps at 520.00 and
     * the 20.00 of tax the customer paid sits outside the ceiling."* The owner has now ruled it
     * in, and that same column is the figure used — `orders.tax_price`, read through
     * {@see taxActuallyPaid()}. WHY THAT COLUMN AND NOT ANOTHER:
     *
     *   * It is an ORIGINAL RECORDED ORDER AMOUNT, which is what the ruling requires. Every order
     *     writer sets it from the SERVER-built cart (`PaymentService::process()`,
     *     `Api\ApiController::place_order()`, the gateway writers), and **no return or refund path
     *     rewrites it**: `Order::product_return()` used to ZERO it and P1-INV-15 (C) stopped that
     *     under the owner's "preserve correct tax handling"; `order_refund_request()` writes
     *     `product_json` only (D3); and `RefundAmonut()` READS it to recompute the order's total
     *     but never writes it.
     *   * NOT `Tax::TaxCount()`, `TaxOption` or any `Tax` row — those are the store's CURRENT
     *     settings, which the ruling excludes in terms. A merchant who changed a rate, or switched
     *     `price_type` to inclusive, after the order would otherwise have the refund computed at
     *     the new one.
     *   * NOT `order_tax_details.tax_final_amount` — a per-TAX breakdown of the same figure rather
     *     than an independent record of it, so an absent row cannot be told from a zero-rated
     *     order. COUNTED RATHER THAN GUESSED, because a first draft of this line said "five
     *     separate writers" and that was invented: `grep -rn 'new OrderTaxDetail'` over `app/` and
     *     `packages/` gives **12 sites in 10 files** (`PaymentService`, `Api\ApiController` x2,
     *     `PaymentController` x2, `AuthorizeNetPaymnetController`, `PayUPaymentController`,
     *     `NMIPayController`, `KhaltiPaymnetController`, `EasebuzzController`,
     *     `PaiementProPaymentController`, `CinetPayController`), and every one of those ten files
     *     assigns `$order->tax_price` exactly as many times — so the order-level column is written
     *     wherever a detail row is, and is the figure with no writer of its own to miss.
     *   * NOT A PER-LINE FIGURE, because **there is none.** The `product_list` that becomes
     *     `product_json` is built by `Api\ApiController::cart_list()` for a signed-in shopper and
     *     by `Cart::cart_list_cookie()` for a guest, and BOTH were read key by key: `cart_id`,
     *     `cart_created`, `product_id`, `image`, `name`, `orignal_price`, `total_orignal_price`,
     *     `final_price`, `qty`, `variant_id`, `variant_name`, `return`, `shipping_price` (the
     *     signed-in one adds `per_product_discount_price` and `discount_price`) — and **no tax
     *     key in either.** The tax is accumulated into one basket-wide figure after the line loop.
     *     That is the second reason the arm rides on the whole-order predicate instead of being
     *     prorated across a partial return — the order's own record cannot apportion it, and a
     *     guessed share in a money column is the one thing this method must not write. Pinned by
     *     `RefundTaxEntitlementTest::test_the_order_record_carries_no_per_line_tax_figure`.
     *
     * NEVER MORE THAN WHAT THE ORDER RECORDS AS CHARGED — the ruling's own last sentence, and it is
     * a SECOND control rather than a restatement of the first. `goods + shipping + tax` is a sum of
     * three columns and nothing made it agree with the fourth; two reachable shapes make it exceed
     * the charge, and one bound closes both:
     *
     *   1. INCLUSIVE PRICING, **ON THE GUEST CART ONLY, and the two carts were read rather than
     *      assumed to agree.** `Cart::cart_list_cookie()` computes
     *      `$final_total = … + ($is_inclusive_tax ? 0 : $tax_price)`, so for a store on
     *      `price_type = inclusive` / `shop_price = including` a GUEST order RECORDS the tax and
     *      does not add it to the charge — it is already inside the line prices, and the returned
     *      goods therefore already give it back, so adding it on top would refund it twice.
     *      `Api\ApiController::cart_list()`, the signed-in cart, adds `$tax_price`
     *      UNCONDITIONALLY (`$final_total = $cart_final_price - $coupon_price + $shipping_price +
     *      $tax_price`, with no inclusive arm and no `round_tax` arm), so a signed-in order on the
     *      same store IS charged the tax on top. That disagreement between the two carts is
     *      pre-existing and is recorded at length in `Cart.php`'s own note; it is named here
     *      because it decides WHICH orders this bound protects, and the first draft of this
     *      paragraph said "both compute" — which is the correction CLAUDE.md's skill records
     *      being needed once already, for these same two methods.
     *   2. A COUPON. The lines are stored PRE-coupon while `final_price` is post-coupon, so the sum
     *      exceeds the charge by the coupon. Nothing here prorates it (see below); the bound does
     *      the work.
     *
     * WHAT THE BOUND IS NOW: `store_order_financials.paid_amount` — THE OWNER'S `J39`-b OF
     * 2026-11-30, verbatim **"Clamp against what was actually paid."**
     *
     * THIS PARAGRAPH SAID THE OPPOSITE, AND IS INVERTED RATHER THAN DELETED. It said the ledger
     * table was "deliberately not read here (a second, GATE F table and a new query on a money
     * path)", so the bound was `orders.final_price`. The independent financial review the owner
     * required measured what that costs: **a delivered, `Unpaid`, `cod` order admitted a 540.00
     * refund while `paid_amount` was 0.00**, and NEITHER refund door read `payment_status`
     * anywhere. `orders.final_price` is what the order is WORTH; it says nothing about what
     * arrived, and the ruling's last sentence is about what arrived. The query is one indexed read
     * of one row — {@see amountActuallyPaid()}, which owns the whole decision table, including the
     * two shapes that keep the old bound. That is where the tension inside the ruling ("fail closed
     * for an order with no financial row WITHOUT refusing legitimate refunds on historical ones")
     * is actually resolved.
     *
     * TWO BOUNDS RECORDED RATHER THAN FIXED, because each is a money decision or needs production
     * data:
     *
     *   * AN ORDER WITH NO RECORDED TOTAL GETS NO TAX. `GAP-294` measured that orders really do
     *     carry a NULL `final_price`. There is then nothing to bound the tax by, so it is WITHHELD
     *     and the goods-and-shipping ceiling is left exactly as it was — the null-permissive
     *     direction, for the same reason as the fallback above. THE TAX ARM'S OWN CHECK STILL READS
     *     `orders.final_price`, DELIBERATELY: it asks "does the order record a charge this tax
     *     could have been part of", which is a question about the ORDER, while `paid_amount` asks
     *     how much arrived. Routing the tax arm through the payment bound as well would make a
     *     part-paid order withhold the tax AND clamp the sum — one bound applied twice. The sum is
     *     bounded once, afterwards, where it belongs.
     *   * AN ALREADY-INFLATED `final_price` MAKES THE HISTORICAL FALLBACK LOOSER THAN THE TRUTH.
     *     `GAP-261` / `P4-F082` record that `product_return()` could drive `orders.final_price` UP
     *     by a flat coupon's amount, and that repairing rows already written needs a production
     *     read. For an order WITH a ledger row that is now CLOSED — `product_return()` cannot reach
     *     `paid_amount` — but an order with NO row still takes the inflated figure as its bound.
     *     The residual is narrowed to exactly the historical population rather than removed, and
     *     `store_order_financials.customer_total` is still not read: `paid_amount` is the figure the
     *     ruling names, and a second snapshot column would be a second thing to drift.
     *
     * A COUPON. The goods figure is the per-line value AFTER whatever the order's coupon already
     * took off those lines, because `refunded_value` is a difference of two stored line prices.
     * Nothing here prorates a flat coupon, for the same reason `product_return()`'s own note gives:
     * a guessed share written into a money column is worse than an unapportioned one.
     *
     * NOTHING ABOUT CALCULATION. No price, tax or shipping figure is computed or rewritten here.
     * This answers one question — how much MAY be recorded — and the caller still does the
     * capping, so `cappedRefundAmount()`'s own arithmetic, coercion and sign refusal are untouched.
     *
     * @param  \App\Models\Order|object $order  The order the refund is against.
     * @return array{limit: float, basis: string, goods: float, shipping: float, tax: float, order_total: float, order_total_recorded: float, whole_order_returned: bool, returned_units: int, shipping_offered: bool, shipping_policy_disclosure: string, shipping_source: string, tax_source: string, order_total_source: string, charge_shape: string, taxable_base: float, bound: string, bound_amount: float, already_refunded: float, bound_before_prior_settlements: float, paid_ceiling_applied: bool}
     */
    public function refundEntitlementLimit($order, string $site = __CLASS__): array
    {
        $recordedTotal = $this->toAmount($order->final_price ?? null);
        $orderTotal = $recordedTotal;
        $totalSource = self::TOTAL_AS_RECORDED;

        /*
         * `J49`(B) / `J39` -- THE CEILING IS CHECKED AGAINST THE **ORIGINAL** RECORDED TOTAL.
         * =========================================================================================
         *
         * `Order::product_return()` writes `orders.final_price` DOWN by what came back, so for an
         * order that went through that door the stored total is the amount STILL OWED. Checking a
         * refund against it bounds the customer by a post-return figure. MEASURED on the canonical
         * 500 goods / 20 shipping / 20 tax order whose every line was returned through that door:
         * stored total **40.00**, ceiling **40.00**, against a recorded payment of **540.00** -- a
         * **500.00 shortfall** to a customer who had returned everything.
         *
         * `max()` AND NOT AN ASSIGNMENT, so this can only ever RAISE the total. Three shapes depend
         * on that: `toAmount()` floors a negative stored total at 0.00 and must keep doing so
         * (`GAP-261` records that negative rows exist); an order with no flagged line reconstructs
         * to exactly its stored total, so every order that never met the return door is unaffected;
         * and a NULL `final_price` stays 0.00, which is `J7`'s *"unknown, not zero and not an
         * unlimited refund entitlement"* -- this must not turn unknown into a number.
         */
        $originalTotal = \App\Models\Order::originalRecordedTotalFor($order);

        if ($originalTotal > $orderTotal) {
            $orderTotal = $originalTotal;
            $totalSource = self::TOTAL_BEFORE_LINE_RETURNS;

            Log::info('Refund entitlement used the order total from before its line returns', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'stored_total' => (string) $this->toAmount($order->final_price ?? null),
                'original_total' => (string) $orderTotal,
                'reason' => 'J49(B). Order::product_return() writes final_price down by what came '
                    . 'back, so the stored figure is the amount still owed. J39 requires the '
                    . 'original recorded order amounts.',
            ]);
        }

        /*
         * ═════════════════════════════════════════════════════════════════════════════════════════
         * THE BOUND TAKES THE **STORED** TOTAL AND THE COMPONENTS TAKE THE **ORIGINAL** ONE, AND
         * THE SPLIT IS THE OWNER'S TWO SENTENCES SIDE BY SIDE.
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * `J39`: *"Use the original recorded order amounts"* -- so the goods, the shipping, the tax
         * and the charge shape are derived from what the customer was CHARGED.
         *
         * `J39`, last sentence: *"Never refund more than the eligible amount actually paid"*, and
         * `J7`: *"Do not automatically settle an amount that cannot be justified by authoritative
         * payment evidence."* -- so the BOUND is about what ARRIVED, and where there is no ledger
         * figure the stand-in must stay exactly the figure that shipped.
         *
         * THIS WAS WRONG IN THE FIRST FORM OF THE `J49`(B) FIX AND AN EXISTING TEST CAUGHT IT.
         * Handing the reconstructed total to this call raised the stand-in on a measured chain --
         * `RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`:
         * a COD order, one line returned (540.00 -> 240.00), the driver then collects **240.00**
         * and the merchant records it, leaving `orders.payment_status = Paid` with no ledger figure.
         * The written-down total IS what the driver collected there, and the reconstruction made
         * the bound **540.00**, admitting a refund of more than twice what was taken. That is the
         * ruling's last sentence, broken by the fix for its first.
         *
         * The engine cannot tell a COD order (collected post-return) from a card order (collected
         * in full, up front) by looking at `orders.final_price`, so it must not guess: the
         * authoritative figure is `store_order_financials.paid_amount` and everything else is a
         * stand-in. Both totals are reported below so a reviewer and an audit row can see which
         * question each answered.
         */
        [$bound, $boundSource] = $this->amountActuallyPaid($order, $recordedTotal, $site);

        /*
         * `GAP-294` / `J7` -- IS THE BOUND **AUTHORITATIVE PAYMENT EVIDENCE**, OR A STAND-IN?
         *
         * Read HERE, from the answer {@see amountActuallyPaid()} gave, because the cumulative
         * subtraction below rewrites `$boundSource` to `BOUND_LESS_PRIOR_SETTLEMENTS` and the
         * question *"did this figure come from the ledger's own `paid_amount`"* is then no longer
         * answerable from it. Exactly ONE of that method's six answers is the figure the owner's
         * ruling names: the other five are `orders.final_price` standing in for a ledger that has
         * no row, records no amount, records a payment the ledger does not, or is denominated in
         * another currency -- plus the nil answer for an order with nothing collected. Used by the
         * fallback arm below; see the note there for what it is used FOR.
         */
        $boundIsAuthoritativePayment = $boundSource === self::BOUND_PAID_AMOUNT;

        /*
         * `GAP-1103` -- THE BOUND IS CUMULATIVE ACROSS THE ORDER, AND IT WAS PER REQUEST.
         * =========================================================================================
         *
         * `J39`'s last sentence is *"Never refund more than the eligible amount actually paid"*,
         * and `amountActuallyPaid()` answers what arrived. Nothing took off what has already GONE
         * BACK -- this service read `order_refunds` nowhere except {@see awaitingSettlement()},
         * which lists and decides nothing -- so the whole-order ceiling was payable once PER REFUND
         * ROW. MEASURED at the parent commit on the canonical 500/20/20 order, paid 540.00, both
         * lines back through the line-return door:
         *
         *     two rows at 540.00 each, box unticked   540.00 + 540.00 = **1080.00**
         *     two rows at 500.00 each                 520.00 + 520.00 = **1040.00**
         *     three rows on the no-counter fallback                   = **1500.00**
         *
         * and after the first settlement the ledger read `payment_status = refunded`,
         * `paid_amount = 540.00`, which the bound went on reading as a 540.00 entitlement.
         *
         * IT ALSO ANSWERS THE SHIPPING HALF, which had its own device and its own hole: the flag
         * zeroing `orders.delivery_price` stopped a second shipping arm only on a TICKED refund,
         * and the unticked path is the default. This subtraction depends on no flag and on no
         * column being zeroed.
         *
         * **PRE-EXISTING, AND LATENT -- STATED BECAUSE THE DIFFERENCE MATTERS TO A READER.** No
         * shipped door creates a second `order_refunds` row for one order:
         * `AccountProfileController::order_refund_request()` is the only creator and refuses on an
         * `exists()` over the order. So these are engine properties rather than live payouts today
         * -- and `RefundCumulativeCapTest` asserts that single-writer premise, so if it stops
         * holding the suite says so. A money bound does not belong in one `exists()` in another
         * controller, and the `J49`(B) widening raised one row's exposure on the line-return
         * population from 40.00 to 520.00.
         */
        [$bound, $boundSource, $alreadyRefunded, $boundBeforePriorSettlements]
            = $this->lessWhatIsAlreadyRefunded($order, $bound, $boundSource, $site);

        /*
         * `GAP-1100`: READ ONCE, BEFORE THE FALLBACK IS BUILT, so that BOTH arms of this method
         * report the same answer. The fallback grants no shipping either (its components are all
         * 0.00 by construction), but it must still SAY which policy the store disclosed -- a
         * caller that renders the shipping box from this key would otherwise see it vanish on an
         * order whose lines happen to be unreadable, which is a different fact.
         */
        $shippingOffered = \App\Services\RefundPolicy::allows(
            \App\Services\RefundPolicy::SHIPPING_DEDUCT,
            $order->store_id ?? null
        );

        /*
         * `J371` / `J332` -- IS THAT ANSWER A CONFIRMED DISCLOSURE, OR IS IT AMBIGUOUS?
         * =========================================================================================
         *
         * `J371`, 2026-12-03: *"Require merchants to confirm their actual shipping-refund policy
         * once. ... Do not assume old stored settings necessarily represent the merchant's
         * intention."* The switch's label was BACKWARDS in both languages until `GAP-1114`, and
         * nothing seeds the table at all, so neither a stored value nor its absence is by itself a
         * deliberate disclosure.
         *
         * **THIS CHANGES NO FIGURE ON THIS METHOD'S ARMS, AND THAT IS THE POINT.** `$shipping`
         * above is decided by `$shippingOffered` exactly as it was; narrowing a ceiling a merchant
         * already had because a confirmation is outstanding is the retrospective financial change
         * both rulings forbid. It is REPORTED so the surfaces that render the shipping box, and the
         * exchange door that now takes this arm's own figure, can require the confirmation the owner
         * authorised instead of guessing on the merchant's behalf.
         *
         * Read once, before the fallback is built, for the reason `GAP-1100` gives for the toggle
         * beside it: both of this method's exits must report the same answer, or a caller that
         * renders a prompt from this key would see it appear and vanish with the readability of an
         * order's lines, which is a different fact.
         */
        $shippingDisclosure = \App\Services\RefundPolicy::shippingRefundDisclosure(
            $order->store_id ?? null
        );

        /*
         * ═════════════════════════════════════════════════════════════════════════════════════════
         * `GAP-294` / `J7` -- THE FALLBACK'S STAND-IN WHEN THE ORDER RECORDS NO TOTAL AT ALL.
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * OWNER RULING `J7`, 2026-12-02, verbatim: *"A missing `final_price` is **unknown, not zero
         * and not an unlimited refund entitlement**. Do not automatically settle an amount that
         * cannot be justified by authoritative payment evidence."*
         *
         * THE FALLBACK SATISFIED THE FIRST AND THIRD CLAUSES AND BROKE THE SECOND. Its ceiling is
         * `$orderTotal`, the pre-`J39` stand-in kept *"so no legacy refund becomes unpayable"* --
         * and for an order whose total was never written that stand-in is 0.00, so the arm that
         * exists to keep a legacy refund payable refused every one of them. MEASURED on `4b448d561`
         * through `RefundAmonut()`, `pos` order, 500 goods / 20 shipping / 20 tax, one request of
         * 500.00 each:
         *
         *     NULL total, line counters, ledger paid 540.00   limit 520.00   HTTP 200
         *     NULL total, NO counters,   ledger paid 540.00   limit   0.00   HTTP 422
         *     total 540,  NO counters,   ledger paid 540.00   limit 540.00   HTTP 200
         *
         * The first two carry IDENTICAL payment evidence and disagree by 520.00; the last two
         * differ only by a column that was never written. So the defect was never *"the ceiling is
         * `orders.final_price`"* -- `J39` stopped that being true -- but that this arm DISCARDED the
         * authoritative figure it had already read and reported as `bound_amount`.
         *
         * THE SUBSTITUTION IS THE PAYMENT, NOT A RECONSTRUCTED TOTAL, and that distinction is the
         * whole of why this is an engineering correction rather than a money rule. `PRICE-007` and
         * `J7`'s first clause refuse re-sourcing the total: nothing here adds
         * `product_price + delivery_price + tax_price - coupon_price`, reads the line sum, or
         * touches {@see \App\Models\Order::originalRecordedTotalFor()}, whose own `J7` guard
         * returns 0.00 for a non-numeric total and must keep doing so. The figure used is
         * `store_order_financials.paid_amount` -- the ledger row written by
         * `OrderFinancialService`, already the bound every other arm of this method is clamped by,
         * and the one `J39`'s *"Never refund more than the eligible amount actually paid"* names.
         * `NullRecordedTotalRefundCeilingTest::test_the_ceiling_is_not_a_reconstructed_order_total`
         * holds the components fixed and moves only the payment: the ceiling answers 0.00, 100.00
         * and 540.00 in step with it, which a reconstruction could not do.
         *
         * FIVE GUARDS, EACH PINNED, so the arm cannot widen into something nobody ruled:
         *
         *   1. `! is_numeric($order->final_price)` -- the total must be ABSENT, not merely small or
         *      zero. A recorded total still wins, even one BELOW the payment (a written-down total
         *      beside a full collection is what `Order::performProductReturn()` leaves), and a
         *      genuine 0.00 keeps its own *"not a positive amount"* refusal. So no healthy order's
         *      ceiling moves by a cent: the same predicate `originalRecordedTotalFor()` uses.
         *   2. `$boundIsAuthoritativePayment` -- only `BOUND_PAID_AMOUNT`. The recording-gap shapes
         *      (`F3`), the no-ledger-row carve-out, the `F4` order-records-the-payment shape and
         *      the `F2` currency mismatch are all `orders.final_price` standing in for a figure the
         *      ledger does not hold, and standing in for an absent total with an absent figure is
         *      not evidence. Each stays nil, with its own sentence.
         *      Guards 1 and 2 are NOT redundant, and establishing that took a mutation each:
         *      `is_numeric()` and {@see toAmount()} disagree about the same bytes (`'540abc'` is
         *      not numeric and coerces to 540.00), so a stand-in bound can be POSITIVE on an order
         *      guard 1 counts as having no readable total -- and there guard 2 is the only thing
         *      keeping the BASIS from naming a payment record that holds no figure.
         *   3. a positive bound, so `BOUND_NOTHING_PAID` cannot be reopened and `GAP-1103`'s
         *      exhausted order keeps `BASIS_ALREADY_REFUNDED` -- the one refusal with no remedy,
         *      which must not become *"record the order's total"*. **DECLARED SURVIVOR:** with
         *      guard 2 in place this is defensive only -- the bound comes from
         *      {@see amountActuallyPaid()}'s `if ($paid > 0)` branch, and `boundedByWhatWasPaid()`
         *      answers identically for a non-positive one -- so no case can distinguish it. Kept
         *      because that method's arm ORDER is not this arm's to depend on.
         *   4. the figure is the bound AFTER the cumulative subtraction, so a part-settled order
         *      gets the remainder and not the gross collection.
         *   5. {@see boundedByWhatWasPaid()} still runs over it, unchanged, so the result is
         *      bounded by the same figure every other arm is. **THIS IS THE GUARD THAT MAKES THE
         *      RE-SOURCING REFUSAL STRUCTURAL RATHER THAN A PROMISE**, and a mutation proved it:
         *      replacing the substituted figure with one derived from `orders.product_price` left
         *      every ceiling in `NullRecordedTotalRefundCeilingTest` unchanged, because the clamp
         *      pulls anything above the payment back to it. So no future edit to this arm can raise
         *      a ceiling past what the ledger records as collected -- it can only narrow one.
         *
         * `BASIS_AMOUNT_PAID` SO THE MERCHANT IS TOLD WHICH FIGURE CAPPED THEM. With `bound` at
         * `BOUND_PAID_AMOUNT` the door's own `match` already says *"The amount was reduced to what
         * this order records as paid"* -- true, translated, and actionable -- where
         * `BASIS_ORDER_TOTAL` would have said *"reduced to the total recorded for this order"*
         * about a total that does not exist, which is `GAP-316` exactly.
         */
        $fallbackCeiling = $orderTotal;
        $fallbackBasis = self::BASIS_ORDER_TOTAL;
        $fallbackCameFromThePayment = false;

        if (! is_numeric($order->final_price ?? null)
            && $boundIsAuthoritativePayment
            && $this->cents($bound) > 0) {
            $fallbackCeiling = $bound;
            $fallbackBasis = self::BASIS_AMOUNT_PAID;
            $fallbackCameFromThePayment = true;

            Log::warning('Refund entitlement stood the recorded payment in for an order with no recorded total', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'stored_total' => var_export($order->final_price ?? null, true),
                'bound' => $boundSource,
                'bound_amount' => (string) $bound,
                'reason' => 'GAP-294 / J7: "A missing final_price is unknown, not zero and not an '
                    . 'unlimited refund entitlement. Do not automatically settle an amount that '
                    . 'cannot be justified by authoritative payment evidence." The no-counter '
                    . 'fallback stands the order total in for what the customer was charged, and '
                    . 'this order records none -- so the ceiling was 0.00 and every refund on it '
                    . 'was refused, while store_order_financials records this amount collected in '
                    . 'the order\'s own currency. Nothing is reconstructed from the order\'s '
                    . 'components; the figure is the ledger\'s own, net of refunds already '
                    . 'settled, and it still cannot exceed what was paid.',
            ]);
        }

        $fallback = [
            'limit' => $fallbackCeiling,
            'basis' => $fallbackBasis,
            'goods' => 0.0,
            'shipping' => 0.0,
            'tax' => 0.0,
            'order_total' => $orderTotal,
            'whole_order_returned' => false,
            /* `J49`(B): the units the lines report having given back. Zero on this arm by
               construction -- the fallback is reached because no line records anything. Reported
               so a caller (and a test) can tell "no unit came back" from "every unit came back",
               which `whole_order_returned` alone cannot: both answer false. */
            'returned_units' => 0,
            /* `GAP-1100`: the store's disclosed answer is reported on this arm too -- see the note
               at the read. The SOURCE is the fallback's own, because no shipping arm ran. */
            'shipping_offered' => $shippingOffered,
            /* `J371`: whether that answer is a CONFIRMED disclosure. Reported on this arm too, for
               the reason given at the read -- a prompt must not appear and vanish with the
               readability of an order's lines. */
            'shipping_policy_disclosure' => $shippingDisclosure,
            'shipping_source' => self::SHIPPING_WITHHELD_ORDER_TOTAL_FALLBACK,
            /* The fallback ceiling IS the order's recorded total, which already contains whatever
               tax was charged, so there is nothing for the tax arm to add to it. */
            'tax_source' => self::TAX_WITHHELD_ORDER_TOTAL_FALLBACK,
            'order_total_source' => $totalSource,
            /* The figure the BOUND was checked against, which is a different question from the
               figure the components came from -- see the note at `amountActuallyPaid()`'s call. */
            'order_total_recorded' => $recordedTotal,
            'bound' => $boundSource,
            'bound_amount' => $bound,
            /* `GAP-1103`: what this order's already-SETTLED refunds have paid, and the bound
               BEFORE that was taken off -- so a reader can tell "nothing arrived" from "it all
               arrived and it has all gone back", which one 0.00 cannot say. */
            'already_refunded' => $alreadyRefunded,
            'bound_before_prior_settlements' => $boundBeforePriorSettlements,
            'paid_ceiling_applied' => false,
            /* `F1`: STATED RATHER THAN COMPUTED FOR THIS ARM. The fallback is reached because the
               order's LINES record nothing, and the charge cannot be decomposed into components
               that do not exist. It is not a judgement about the tax: the fallback's `tax` is 0.00
               and the completion cannot fire on it whatever this says. */
            'charge_shape' => self::CHARGE_NOT_DECOMPOSABLE,
            /* STATED FOR THE SAME REASON, 2026-12-03. This arm had no `taxable_base` at all, so
               the key the `@return` above advertises was absent on one of the two exits and every
               consumer's `?? 0` was load-bearing rather than defensive. 0.00 is the honest value:
               the components this basis is derived from are the ones that do not exist. */
            'taxable_base' => 0.0,
        ];

        /*
         * THE FALLBACK IS BOUNDED TOO, AND THAT IS THE HALF A REVIEWER FINDS FIRST.
         *
         * This fallback is null-permissive about the LINES -- an order whose `product_json` cannot
         * be read, or whose lines record nothing, keeps the pre-J39 ceiling rather than being
         * refused. It must NOT be null-permissive about the MONEY: if the bound applied only to the
         * computed ceiling below, an unpaid order with unreadable lines would still admit its whole
         * total, and a bound any shape can walk round is not a bound.
         * `RefundSettlementCarriesTheTaxTest::test_the_order_total_fallback_is_bounded_by_what_was_paid_as_well`
         * drives exactly that shape.
         */
        [$fallback['limit'], $fallback['basis'], $fallback['paid_ceiling_applied']] = $this->boundedByWhatWasPaid(
            $fallback['limit'],
            $fallback['basis'],
            $bound,
            $boundSource,
            $order,
            $site,
            ['goods' => 0.0, 'shipping' => 0.0, 'tax' => 0.0, 'order_total' => $orderTotal]
        );

        /*
         * `GAP-294`: AND THE AUDIT ROW HAS TO SAY THE PAYMENT BOUNDED THIS PAYOUT.
         *
         * {@see boundedByWhatWasPaid()} answers `true` only when it NARROWED a larger computed
         * ceiling, and on the substituted arm the two figures are the same number, so it answers
         * `false`. That would under-report what bounded the payout: `RefundAmonut()` writes this
         * key into the `refund.settled` audit row as `bounded_by_what_was_paid`, and on these
         * orders the recorded payment is the ONLY thing bounding it -- there is no order total
         * behind it. `||`, never an assignment: the arm above can also be reached with a bound that
         * the prior-settlement subtraction has already reduced, and that narrowing must keep
         * saying so.
         */
        $fallback['paid_ceiling_applied'] = $fallback['paid_ceiling_applied'] || $fallbackCameFromThePayment;

        $lines = json_decode((string) ($order->product_json ?? ''), true);

        if (! is_array($lines) || $lines === []) {
            Log::warning('Refund entitlement fell back to the order total: the order carries no readable lines', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'order_total' => (string) $orderTotal,
            ]);

            return $fallback;
        }

        $goods = 0.0;
        $returnedUnits = 0;
        $anyCounter = false;
        $everyLineEmpty = true;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                /* A non-canonical shape this method cannot read. The fallback is the honest
                   answer, and it is the same one the caller had before this method existed. */
                Log::warning('Refund entitlement fell back to the order total: a line is not an array', [
                    'site' => $site,
                    'order_id' => $order->id ?? null,
                ]);

                return $fallback;
            }

            $refundedQty = isset($line['refunded_qty']) && is_numeric($line['refunded_qty'])
                ? (int) $line['refunded_qty']
                : 0;

            $refundedValue = isset($line['refunded_value']) && is_numeric($line['refunded_value'])
                ? (float) $line['refunded_value']
                : 0.0;

            /*
             * `J49`(B) -- THE SECOND RETURN DOOR, WHICH WRITES NO COUNTER AT ALL.
             * =====================================================================================
             *
             * `Order::product_return()` stamps `return: 1` on the line, leaves `qty` and
             * `final_price` exactly as they were, and writes NEITHER `refunded_qty` NOR
             * `refunded_value`. MEASURED on the canonical order, both lines returned through that
             * door:
             *
             *     [{"product_id":501,"qty":3,"final_price":300,"return":1,"stock_restored":1},
             *      {"product_id":502,"qty":2,"final_price":200,"return":1,"stock_restored":1}]
             *
             * So before this branch `$anyCounter` was FALSE for every such order and the whole
             * method fell through to the order-total fallback: goods 0.00, shipping 0.00, tax 0.00,
             * `whole_order_returned` false. A customer who returned every unit of a 540.00 order
             * they had paid 540.00 for could be refunded **40.00**.
             *
             * THE PREDICATE IS *"HAS AS MUCH COME BACK AS WAS ORDERED"*, AND IT IS A **READ**. The
             * alternative -- teaching that door to zero a returned line's `qty`, which is what the
             * other door does -- destroys the record of what was ordered, and `RefundStock`'s clamp
             * and `restorationPlan`'s bound on cancel are both built on that record. Reading the
             * flag costs nothing and loses nothing.
             *
             * THE TWO DOORS COMPOSE RATHER THAN DOUBLE-COUNT, which is the half worth stating. A
             * line can carry both: the request door scales `final_price` DOWN by the part it
             * refunded and banks that part in `refunded_value`, so for a flagged line
             * `refunded_value + final_price` is the line's original value and
             * `refunded_qty + qty` its original quantity. Adding the remainder to the counters is
             * therefore the line's own total, once -- not the counters twice.
             */
            $flaggedReturned = (int) ($line['return'] ?? 0) === 1;

            if ($refundedQty > 0 || array_key_exists('refunded_value', $line) || $flaggedReturned) {
                $anyCounter = true;
            }

            $returnedUnits += max(0, $refundedQty);
            $goods += max(0.0, $refundedValue);

            /* `null` for an unreadable quantity, and `null` is NOT empty -- see the docblock. */
            $remaining = isset($line['qty']) && is_numeric($line['qty']) ? (float) $line['qty'] : null;

            if ($flaggedReturned) {
                /* The remainder the flag says also came back. `null` contributes no units, which
                   keeps an unreadable quantity from inventing one, and the VALUE is taken either
                   way because the flag is about the whole line. */
                $returnedUnits += $remaining === null ? 0 : (int) max(0.0, $remaining);
                $goods += max(0.0, isset($line['final_price']) && is_numeric($line['final_price'])
                    ? (float) $line['final_price']
                    : 0.0);
            } elseif ($remaining === null || $remaining > 0) {
                $everyLineEmpty = false;
            }
        }

        if (! $anyCounter) {
            Log::warning('Refund entitlement fell back to the order total: no line records what it lost', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'order_total' => (string) $orderTotal,
            ]);

            return $fallback;
        }

        /* `$everyLineEmpty` is now *"every line has given back as much as it was ordered"*: a
           line is satisfied by a zero remaining quantity (the request door) OR by its `return`
           flag (the line-return door). `$returnedUnits > 0` keeps an order of all-zero lines that
           lost nothing from reading as a whole-order return. */
        $wholeOrderReturned = $everyLineEmpty && $returnedUnits > 0;

        /*
         * ═════════════════════════════════════════════════════════════════════════════════════════
         * `GAP-1100` / `J1` -- THE DISCLOSED DEDUCT-SHIPPING POLICY IS PART OF THE **CEILING**, NOT
         * JUST OF A CLIENT FLAG. THIS ARM WAS UNCONDITIONAL AND IT WAS A LIVE PAYOUT.
         * ═════════════════════════════════════════════════════════════════════════════════════════
         *
         * OWNER RULING, 2026-12-02, verbatim: *"Honour the merchant's disclosed deduct-shipping
         * refund policy where applicable. **Never deduct shipping twice. Do not apply retrospective
         * financial changes.** Preserve statutory and customer refund rights."*
         *
         * `J1`'s FIRST ENFORCEMENT GUARDED THE FLAG AND NOT THE MONEY. It refused a request
         * carrying `isTrendingChecked=true` from a store with `shiping_deduct` off -- and this arm
         * went on granting that store's recorded shipping anyway, so a request that simply did not
         * mention the flag was paid in full. MEASURED at the parent commit, store with
         * `shiping_deduct = 0`, canonical 500/20/20 order, both lines back through the line-return
         * door, POST `refund_amount=540` with `isTrendingChecked=false`:
         *
         *     shipping 20.00   limit 540.00   HTTP 200   refund_amount 540.00
         *     orders.delivery_price 20.00 -- NOT zeroed   orders.final_price 520.00
         *
         * The 20.00 went to the customer AND stayed on the order as owed, which is the "twice" the
         * ruling names in the direction that costs the merchant. The right number for that store is
         * 520.00. `RefundShippingEntitlementPolicyTest` drives both directions.
         *
         * **IMPLEMENTING `J1`, NOT DECIDING ANYTHING NEW.** A store with the switch off has
         * disclosed that shipping is not refundable; honouring that disclosure is the ruling's own
         * first sentence. It is not a retrospective change (nothing stored is revisited -- the
         * ceiling is computed per request) and it preserves the customer's rights to the goods and
         * the recorded tax, which are untouched.
         *
         * **THIS IS NOW THE PLATFORM'S ONLY READ OF THE TOGGLE**, moved here from
         * `OrderRefundController::RefundAmonut()` so that the ceiling, the controller's refusal, the
         * screen's breakdown and the screen's own render condition all take ONE answer -- which is
         * what closes the screen/server disagreement `RefundPolicy`'s docblock records (`GAP-1102`).
         * `RefundPolicyEnforcementTest::test_the_shipping_deduction_toggle_is_read_at_exactly_one_door`
         * moved its expected set with it and still fails in both directions.
         *
         * DEFAULT-DENY, AND THAT IS `RefundPolicy::allows()`'s OWN POSTURE: an absent row, an
         * unresolvable store and a read that throws all answer false, which is exactly what the
         * three screens already show a merchant who has never saved the Refund tab. So the arm is
         * narrower than it was for most stores, and that narrowing IS the ruling.
         */
        /*
         * THE SHIPPING THE ORDER RECORDS, SEPARATELY FROM THE SHIPPING THIS REFUND MAY PAY, AND
         * THE DIFFERENCE COST A SECOND REDUCTION NOBODY RULED.
         *
         * `howTheTaxWasCharged()` asks *"is the recorded tax already inside the line prices"*, and
         * its arithmetic is about HOW THE ORDER WAS CHARGED -- its own docblock says it is *"a
         * question about the four figures the ORDER itself recorded"*. Handing it the
         * POLICY-NARROWED component made `excess = cents(500 + 0 + 20) - cents(540)` NEGATIVE on a
         * policy-OFF store, which since `GAP-1104` answers `CHARGE_NOT_DECOMPOSABLE` -- so the
         * TAX completion was withheld as well and the payout fell to 500.00. MEASURED while
         * writing the severity case below: the customer lost the 20.00 of tax because the
         * MERCHANT's shipping policy narrowed a component the tax question had no business
         * reading. `J39`'s tax sentence is unconditional on a whole-order return.
         */
        $shippingRecorded = $wholeOrderReturned
            ? $this->toAmount($order->delivery_price ?? null)
            : 0.0;

        if (! $wholeOrderReturned) {
            $shipping = 0.0;
            $shippingSource = self::SHIPPING_WITHHELD_PARTIAL_RETURN;
        } elseif (! $shippingOffered) {
            $shipping = 0.0;
            $shippingSource = self::SHIPPING_WITHHELD_POLICY;

            Log::info('Refund entitlement withheld the shipping: the store does not offer a shipping refund', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'store_id' => $order->store_id ?? null,
                'recorded_shipping' => (string) $this->toAmount($order->delivery_price ?? null),
                'reason' => 'J1 / GAP-1100. order_refund_settings.shiping_deduct is off for this '
                    . 'store, so its disclosed terms are that shipping is deducted. The goods and '
                    . 'the recorded tax are unaffected.',
            ]);
        } else {
            $shipping = $this->toAmount($order->delivery_price ?? null);
            $shippingSource = self::SHIPPING_RECORDED_WHOLE_ORDER;
        }

        /* THE SAME PREDICATE AS THE SHIPPING ARM, deliberately reused rather than re-derived: the
           owner scoped both to the whole order coming back, and a second derivation of "the whole
           order came back" is a second thing to drift. */
        [$tax, $taxSource] = $wholeOrderReturned
            ? $this->taxActuallyPaid($order, $orderTotal, $site)
            : [0.0, self::TAX_WITHHELD_PARTIAL_RETURN];

        $limit = $goods + $shipping + $tax;

        $basis = self::BASIS_GOODS;

        if ($wholeOrderReturned) {
            /*
             * `GAP-1100`: THE BASIS NAMES WHAT IS ACTUALLY IN THE CEILING, which it did not once the
             * shipping arm could be withheld by policy. `BASIS_GOODS_SHIPPING_AND_TAX` on a store
             * that pays no shipping is a false statement in the figure a merchant is shown and in
             * the `audit_logs` row, and it is the shape `charge_shape` was corrected for too: a
             * reported key that names a component it did not include.
             */
            if ($shipping > 0) {
                $basis = $tax > 0 ? self::BASIS_GOODS_SHIPPING_AND_TAX : self::BASIS_GOODS_AND_SHIPPING;
            } elseif ($tax > 0) {
                $basis = self::BASIS_GOODS_AND_TAX;
            }
        }

        /*
         * "NEVER REFUND MORE THAN THE ELIGIBLE AMOUNT ACTUALLY PAID" -- the ruling's own last
         * sentence, enforced in ONE place for every arm, {@see boundedByWhatWasPaid()}.
         *
         * THE COMPONENTS ARE REPORTED AS COMPUTED. The clamp changes `limit` and `basis` and says
         * so through `paid_ceiling_applied`; it does NOT rewrite `goods`, `shipping` or `tax`,
         * because a clamp that edits its own inputs cannot be told from a different computation.
         */
        [$limit, $basis, $paidCeilingApplied] = $this->boundedByWhatWasPaid(
            $limit,
            $basis,
            $bound,
            $boundSource,
            $order,
            $site,
            ['goods' => $goods, 'shipping' => $shipping, 'tax' => $tax, 'order_total' => $orderTotal]
        );

        /*
         * `P04-P6-04`, 2026-12-06 — AND IT IS A CLAMP ON THE **LIMIT**, WHICH THE FIRST ATTEMPT GOT
         * WRONG IN A WAY ONLY THE MEASUREMENT SHOWED.
         *
         * The obvious place for *"money already on its way to this customer"* is beside
         * {@see lessWhatIsAlreadyRefunded()}, which is what a settled payout reduces. Putting it
         * there changed NOTHING: that method reduces the BOUND — what was collected, 540.00 — and
         * on a partial return the binding figure is the LINE entitlement, 100.00. The bound went to
         * 440.00, the limit stayed 100.00, and the second press was still offered the whole
         * entitlement. A SETTLED refund does not need this clamp because settling writes
         * `refunded_value` back onto the line and the entitlement itself shrinks; an IN-FLIGHT one
         * has written no line, by design, because `I6` forbids recording it as refunded.
         *
         * So it is subtracted here, after the paid ceiling, with its own key — and only the
         * NON-CONFIRMED rows are counted, so a settled payout is never taken off twice.
         */
        $inFlight = $this->refundsInFlightAtTheProvider($order, $site);

        if ($this->cents($inFlight) > 0) {
            $limit = max(0.0, $this->centAligned($limit - $inFlight));
            $basis = self::BASIS_LESS_REFUNDS_IN_FLIGHT;
        }

        return [
            'limit' => $limit,
            'basis' => $basis,
            /* `P04-P6-04`: what this order has already sent its gateway and the gateway has not
               confirmed. Reported rather than only subtracted, so a merchant shown a reduced
               ceiling can be told why it is reduced -- and so the audit row says it. */
            'refunds_in_flight' => $inFlight,
            'goods' => $goods,
            'shipping' => $shipping,
            'tax' => $tax,
            'order_total' => $orderTotal,
            'whole_order_returned' => $wholeOrderReturned,
            'returned_units' => $returnedUnits,
            /* `GAP-1100`: the store's disclosed deduct-shipping answer, and WHICH of the three
               reasons this arm took -- reported so the controller's refusal and the screen read the
               same answer rather than asking the policy a second time. */
            'shipping_offered' => $shippingOffered,
            /* `J371` / `J332`: whether the merchant has CONFIRMED that preference. The figure above
               does not depend on it -- see the note at the read -- but whether the merchant is
               asked to confirm does, and so does what an exchange row records about the figure it
               took from this arm. */
            'shipping_policy_disclosure' => $shippingDisclosure,
            'shipping_source' => $shippingSource,
            'tax_source' => $taxSource,
            'order_total_source' => $totalSource,
            /* The figure the BOUND was checked against, which is a different question from the
               figure the components came from -- see the note at `amountActuallyPaid()`'s call. */
            'order_total_recorded' => $recordedTotal,
            'bound' => $boundSource,
            'bound_amount' => $bound,
            /* `GAP-1103`: what this order's already-SETTLED refunds have paid, and the bound
               BEFORE that was taken off -- so a reader can tell "nothing arrived" from "it all
               arrived and it has all gone back", which one 0.00 cannot say. */
            'already_refunded' => $alreadyRefunded,
            'bound_before_prior_settlements' => $boundBeforePriorSettlements,
            'paid_ceiling_applied' => $paidCeilingApplied,
            /* `F1`: WHETHER THE TAX IS ALREADY INSIDE THE LINE PRICES -- the ONE fact the
               completion needs, computed from the components as they were BEFORE the clamp, which
               is why this call is after them and takes them rather than the clamped `$limit`. */
            /* `$shippingRecorded`, NOT `$shipping`: the charge shape is a question about what the
               order was CHARGED, and the policy narrows what this refund may PAY. Passing the
               narrowed figure withheld the customer's tax as well -- see the note at its
               computation. */
            'charge_shape' => $this->howTheTaxWasCharged($order, $orderTotal, $goods, $shippingRecorded, $tax),
            /*
             * `J49-A`, 2026-12-03 -- THE NET TAXABLE MERCHANDISE THIS ORDER'S TAX WAS CHARGED ON.
             *
             * The owner ruled that a partial monetary refund must not receive the order's entire
             * recorded tax, and that the applicable adjustment is computed "from the eligible
             * refunded components and approved tax treatment". That needs a BASE, and this is it.
             *
             * DERIVED FROM THE IDENTITY THAT ALREADY ESTABLISHED THE SHAPE, not re-derived from
             * the coupon column. `CHARGE_TAX_ON_TOP` is `excess === coupon`, i.e.
             * `cents($goods + $shipping + $tax) - cents($orderTotal) === cents($coupon)`, so
             * `$orderTotal - $shipping - $tax` IS `$goods - $coupon` whenever that shape holds.
             * Reading it this way means the base and the shape cannot disagree, and it needs no
             * second look at `coupon_price` -- whose negative rows `GAP-261` records.
             *
             * `$shippingRecorded`, NOT `$shipping`, for the same reason the line above gives: the
             * base is a question about what the order was CHARGED. Passing the policy-narrowed
             * figure would inflate the base on a store that pays no shipping back and so
             * UNDER-refund the customer's tax.
             *
             * SHIPPING IS NOT IN IT, AND THAT IS MEASURED RATHER THAN ASSUMED:
             * `SingleTaxApplication::forBasket()` accumulates `$applicableTax` from
             * `lineComponents()` over the product lines and adds `$deliveryPrice` only to the
             * charge totals. The owner's `S21.4` ruling also forbids the repair making shipping
             * newly taxable. Asserted by `RefundSettlementCarriesTheTaxTest::
             * test_premise_the_approved_tax_treatment_leaves_shipping_out_of_the_taxable_base`.
             *
             * MEANINGFUL ONLY FOR `CHARGE_TAX_ON_TOP`, which is the only shape that reads it: an
             * inclusive order's tax is already inside the lines and a non-decomposable charge is
             * the case where this subtraction is exactly what cannot be trusted. Floored at zero
             * so a non-decomposable order cannot hand the completion a negative base.
             */
            'taxable_base' => round(max(0.0, $orderTotal - $shippingRecorded - $tax), 2),
        ];
    }

    /**
     * IS THE RECORDED TAX ALREADY INSIDE THE LINE PRICES? -- `F1`, 2026-11-30.
     *
     * The whole argument, the arithmetic it rests on and the measured sweep behind it are on the
     * `CHARGE_*` constants. This method is only that arithmetic, in cents.
     *
     * `(float)` ON THE COUPON AND NOT `toAmount()`, for the same reason {@see amountActuallyPaid()}
     * gives for `paid_amount`: that helper logs *"Refund amount request carried a sign and was
     * refused"*, which is a true sentence about a REQUEST and a false one about a stored column. A
     * negative coupon is a data problem upstream (`GAP-261` records that such rows exist) and it
     * floors at zero here, which leaves the excess unexplained and withholds the completion --
     * the conservative direction.
     *
     * @param  \App\Models\Order|object $order
     */
    private function howTheTaxWasCharged($order, float $orderTotal, float $goods, float $shipping, float $tax): string
    {
        if ($this->cents($orderTotal) <= 0) {
            /* No recorded charge to decompose. The tax arm has already withheld the tax for this
               shape (`TAX_WITHHELD_NO_RECORDED_TOTAL`), so this is a report, not a second gate. */
            return self::CHARGE_NO_RECORDED_TOTAL;
        }

        $excess = $this->cents($goods + $shipping + $tax) - $this->cents($orderTotal);

        /*
         * `GAP-1104` -- THE SHORTCUT THAT ANSWERED *"TAX ON TOP"* FOR A **NEGATIVE** EXCESS IS
         * GONE, AND ITS REASONING IS KEPT HERE BECAUSE IT IS WHY THE HOLE WAS INVISIBLE.
         * =========================================================================================
         *
         * IT READ: `if ($excess <= 0) { return self::CHARGE_TAX_ON_TOP; }`, with the comment
         * *"The components do not exceed the charge, so there is nothing to explain: whatever the
         * order was charged, it was at least the three components added up."*
         *
         * That sentence is true and it is not the question. The question is which of the TWO
         * expressions on the `CHARGE_*` constants the order's own figures satisfy -- `excess ===
         * coupon` (exclusive) or `excess === coupon + tax` (inclusive) -- and a negative excess
         * satisfies neither, because the coupon arm is floored at zero. A recorded total ABOVE the
         * components is the direction `CHARGE_NOT_DECOMPOSABLE`'s own note did not anticipate: it
         * names *"an order whose `final_price` a PRIOR SETTLED REFUND has written DOWN"*, which
         * makes the excess LARGER. The opposite happens too.
         *
         * MEASURED, and it reached a payout: an inclusive-tax order charged 520.00, whole order
         * back, first refund 500.00 settled correctly with the tax withheld -- and
         * `RefundAmonut()`'s settled branch then rewrote `orders.final_price` from `$lineTotal`,
         * which sums the FLAGGED lines at full value, so `Order::originalRecordedTotalFor()`
         * reconstructed **1020.00** against a true 520.00. `excess = cents(540) - cents(1020)` is
         * negative, the shape flipped to `CHARGE_TAX_ON_TOP`, and the second refund settled
         * **520.00** on a posted 500.00 with the merchant told the recorded tax had been added.
         *
         * SO THE TWO COMPARISONS BELOW ARE NOW THE WHOLE DECISION. An excess of exactly 0 with no
         * coupon still answers `CHARGE_TAX_ON_TOP` through `$excess === $coupon`, so the exclusive
         * shape is unchanged -- which is asserted rather than reasoned about
         * (`RefundReconstructionConsistencyTest::test_premise_the_two_decomposable_shapes_are_unchanged`).
         *
         * WHAT ELSE MOVES, STATED BECAUSE IT IS A REPORTED FIELD AND NOT A PAYOUT: on a PARTIAL
         * return the components are the returned goods alone and the excess is ordinarily very
         * negative, so `charge_shape` now reads `charge_does_not_decompose` there instead of
         * `tax_charged_on_top_of_the_lines`. No payout changes -- the completion in
         * `settlementAmount()` and its withheld-completion log both require `$tax > 0`, which only
         * a whole-order return produces -- and `charge_shape` is reported for a reader rather than
         * acted on anywhere else. "The charge does not decompose from a partial return's
         * components" is in any case the true statement.
         */
        /*
         * `P4-F120`, OWNER DECISION 2026-12-06: this reads `orders.coupon_price` as the LINE-LEVEL
         * COMPONENT it is, not as the applied total, and the decomposition below depends on that.
         * Measured: on a 10% coupon that took 22.00 off, this column holds 10.00 while
         * `product_price` and `tax_price` have already absorbed the other 12.00 -- so `$excess ===
         * $coupon` matches. Were the column to carry the applied 22.00, neither comparison would
         * match on an ordinary order and every such row would report `charge_does_not_decompose`.
         * The authoritative applied figure is `AppliedCouponDiscount::capFor()`, which this service
         * already uses where an applied TOTAL is what is wanted; the two are not interchangeable.
         */
        $coupon = max(0, $this->cents(max(0.0, (float) ($order->coupon_price ?? 0))));

        /* TESTED FIRST, and the order matters -- see the constants' docblock: an order whose coupon
           equals its tax satisfies both expressions, and it is EXCLUSIVE. */
        if ($excess === $coupon) {
            return self::CHARGE_TAX_ON_TOP;
        }

        if ($excess === $coupon + $this->cents($tax)) {
            return self::CHARGE_TAX_INSIDE_THE_LINES;
        }

        return self::CHARGE_NOT_DECOMPOSABLE;
    }

    /**
     * THE BOUND, APPLIED: "never refund more than the eligible amount actually paid".
     *
     * One place, called by every arm of {@see refundEntitlementLimit()} including its
     * null-permissive fallback, so there is no shape that escapes it.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * COMPARED IN CENTS, AND THE REASON IS A MEASUREMENT RATHER THAN A STYLE PREFERENCE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * This compared raw doubles. Over 40,000 CONSISTENT synthetic orders -- orders whose recorded
     * total IS the exact decimal sum of their three components, so every fire is spurious by
     * construction -- the raw comparison fired on **roughly a seventh** of them. In cents the same
     * 40,000 fire **0** times, and THAT is the load-bearing figure: it is not a sampling result,
     * because a consistent order's components and its total are the same integer number of cents,
     * so the comparison cannot fire. Why it was worth fixing at a femto-cent, where no money
     * moves: each fire wrote `cap_basis = amount_actually_paid` into `audit_logs` and emitted a
     * warning naming three causes that applied to NONE of them -- and that warning is this
     * control's only observability, so noise that common is how a real clamp gets rubber-stamped.
     *
     * **"ROUGHLY A SEVENTH" AND NOT A ONE-DECIMAL FIGURE -- `F9` OF THE SECOND INDEPENDENT
     * FINANCIAL REVIEW, AND THIS DOCBLOCK IS ONE OF THE SIX PLACES THAT CARRIED THE ERROR.** It
     * said **14.40%** (5,760 orders), largest spurious reduction **9.095e-13**, from a generator
     * that was NOT committed -- so the figure could not be reproduced from this repository, and
     * the review's own generator returned **16.54%** over the same 40,000. Both are right about
     * their own inputs: THE PERCENTAGE IS A FUNCTION OF A DISTRIBUTION THAT WAS NEVER STATED, and
     * so is the largest reduction, which is bounded by the double's spacing at the magnitudes
     * drawn rather than by the sample size. The generator is now committed, with its distribution
     * and its seed, as `tests/Support/Security/bin/measure-refund-bound-cents-incidence.php`:
     * 5,871 fires (14.68%) at seed 20261130, 0 in cents, largest spurious reduction 1.81899e-12.
     * Three generators agree on the order of magnitude and on nothing finer, which is why only the
     * order of magnitude is quoted here. The figures are kept in step across the five files that
     * quote them by `RefundSettlementCarriesTheTaxTest::test_the_documents_quote_the_committed_incidence_generator`.
     *
     * `RefundSettlementCarriesTheTaxTest::test_the_bound_does_not_fire_on_a_binary_representation_difference`
     * pins one such triple (499.00 + 19.07 + 19.07 against a recorded 537.14). It comes from the
     * original, uncommitted generator and is KEPT rather than replaced with the committed script's
     * own first firing triple, so the case does not move with a seed.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * IT APPLIES TO A PARTIAL RETURN TOO, AND THAT IS DELIBERATE
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The ruling scopes the SHIPPING and TAX arms to the whole order coming back. It does not
     * scope the bound, and the bound is on the AMOUNT rather than on the arms: a partial return
     * whose returned goods are worth more than the customer paid is reachable (a prior return
     * having written the total down is the ordinary way there), and such a refund is capped to
     * what was paid. The docblocks and tests used to present this as whole-order-only;
     * `RefundSettlementCarriesTheTaxTest::test_the_bound_applies_to_a_partial_return_too` pins it
     * as intended behaviour.
     *
     * @param  array{goods: float, shipping: float, tax: float, order_total: float} $components
     * @return array{0: float, 1: string, 2: bool} [limit, basis, the bound applied]
     */
    /**
     * `GAP-1103` — THE BOUND, LESS WHAT THIS ORDER'S ALREADY-SETTLED REFUNDS PAID.
     *
     * **ONLY `STATUS_SETTLED` ROWS COUNT, AND THE OTHER DIRECTION IS A REAL ERROR TOO.**
     * `order_refunds.refund_status` holds `Processing` (a shopper asked), `Accept` (a merchant
     * agreed, **no money moved**) and `Refunded` (money moved) — `App\Support\Metrics\
     * CompletedRefunds`'s docblock calls that distinction *"the sharpest exclusion in the
     * document"*. Subtracting an `Accept` row would withhold a customer's refund on the strength
     * of a row stating that it has not been paid; not subtracting a `Refunded` one pays it twice.
     * `RefundCumulativeCapTest` drives both directions.
     *
     * THE REFUND BEING SETTLED RIGHT NOW IS EXCLUDED BY CONSTRUCTION, not by an id filter: the
     * door reaches this while its own row is still `Accept`, and `Refunded` is terminal in
     * `OrderRefundController::LEGAL_TRANSITIONS` with the terminal-state check refusing a second
     * payout on one row. So the subtraction cannot exclude the current refund by accident and
     * cannot double-count it either.
     *
     * **SCOPED EXPLICITLY, AND `withoutGlobalScopes()` IS DELIBERATE.** `OrderRefund` IS one of the
     * eleven models `config/tenancy.php` really scopes — but `null_tenant => 'open'` means the
     * scope adds no predicate at all for a principal that resolves no tenant, and CLAUDE.md's
     * standing rule is never to let the scope be the only tenant check. Dropping it makes the
     * predicate written here the only one, which is the same posture {@see awaitingSettlement()}
     * takes for the same reason. A foreign tenant's row reducing this store's ceiling would be one
     * merchant writing down another's money.
     *
     * NO STORE PREDICATE WHEN THE ORDER CARRIES NO `store_id`: the `order_id` predicate still
     * holds, and inventing a store for an order that has none would silently widen the query
     * rather than narrow it. Such orders exist — `Order::performProductReturn()` logs
     * *"order return refused: the order carries no store_id"* for them.
     *
     * **WHAT THAT COSTS, STATED RATHER THAN LEFT TO BE FOUND.** For such an order a foreign
     * tenant's `order_refunds` row carrying this `order_id` WOULD reduce the ceiling. The
     * direction is the safe one -- it WITHHOLDS money from a customer rather than paying it out --
     * and it is not reachable through any door: the one production creator of those rows
     * (`AccountProfileController::order_refund_request()`) writes `order_id` from an order the
     * shopper owns, so no principal can plant a foreign one. Recorded because "the direction is
     * safe" and "nobody can reach it" are two different reasons and both should be checkable.
     *
     * **IT IS NOT A CONCURRENCY GUARD, AND THAT IS A RESIDUAL RATHER THAN AN OVERSIGHT.** The
     * caller computes the entitlement BEFORE opening its transaction, so two requests settling two
     * refund rows of ONE order can both read `already_refunded = 0` and both pay out -- the
     * pre-transaction-gate shape `OrderReplacement::cancelAndReplace()` closes with a `FOR UPDATE`
     * re-check of `paymentVerdict()`. It is not closed the same way here for one measured reason:
     * **the shape needs two `order_refunds` rows for one order and no shipped door creates one**
     * (`AccountProfileController::order_refund_request()` is the only creator and refuses on an
     * `exists()` over the order, asserted by `RefundCumulativeCapTest`), and `Refunded` is terminal
     * per row, so one row cannot settle twice. Adding a row-level lock to a money read that no
     * concurrent writer can race is cost without a defect. If a second refund row per order ever
     * becomes creatable, this re-check belongs inside `RefundAmonut()`'s transaction and
     * `GAP-1103`'s premise case is what will say so.
     *
     * **`GAP-1227` -- THAT SINGLE-WRITER PREMISE IS ACCURATE ONLY WHILE THE FIRST ROW EXISTS, AND
     * THE PARAGRAPH ABOVE RESTED THE WHOLE ARGUMENT ON "NO SHIPPED DOOR CREATES ONE".** Three
     * qualifications, none of which changes the premise's direction and all three of which a reader
     * building on it needs:
     *
     *   1. **A SHIPPED DOOR DELETES ONE, WHICH IS THE SAME HOLE FROM THE OTHER END.** The vendored
     *      `BulkDelete` module's controller maps `'order-refunds' => OrderRefund::class` and runs
     *      `$model::whereIn('id', $request->ids)->delete()`. Deleting the row satisfies the
     *      storefront creator's `exists()` guard AND removes this subtraction's subtrahend, so the
     *      full ceiling re-opens -- the state `GAP-1103` measured at 1080.00 against 540.00
     *      collected, reached in two steps rather than one. The row is `Cachable` and deleted
     *      through Eloquent, so this aggregate does invalidate; it is the RECORD that is gone, not
     *      a stale read. Contained today by the module being off unless an `add_on_managers` row
     *      exists, and the module is vendored, so the containment is not an edit here.
     *   2. **THE STOREFRONT GUARD IS A TOCTOU AND THE SCHEMA DOES NOT BACK IT.** That `exists()`
     *      and the `new OrderRefund()` that follows it are about two hundred lines apart with no
     *      lock between them, and `order_refunds` carries **no unique index on `order_id`** --
     *      `2024_02_07_071800_create_order_refunds_table.php` indexes `store_id` and declares a
     *      foreign key on `order_id`, and nothing else. `OrderReplacement` is the contrast worth
     *      drawing: its own docblock calls its `exists()` *"an early answer, not a guard"* and says
     *      *"this arm is where the guarantee actually lives"*, because
     *      `orders_replaced_order_id_unique` makes the second concurrent INSERT fail. There is no
     *      such key here, so "one row per order" is a property of one unlocked read.
     *   3. **THE COMPARISON IS STRICTER IN THE TESTS THAN IN PRODUCTION.** The subtraction matches
     *      the exact string `Refunded`; MySQL's default collation also matches `REFUNDED` and
     *      `refunded`, and SQLite's BINARY collation does not. A note rather than a defect -- the
     *      only writers of that column are this application's own, which write the canonical
     *      spelling -- but a test asserting that some other spelling is NOT subtracted would be
     *      measuring SQLite.
     *
     * Adding the unique key is a persistent migration on a live table and is therefore an owner
     * item rather than this method's; the qualifications are recorded so the premise is not read as
     * stronger than it is.
     *
     * **IT SUMS THROUGH A `Cachable` MODEL, AND THAT IS SAFE FOR A REASON WORTH WRITING DOWN
     * (`GAP-1227`).** `OrderRefund` is cached, so an aggregate read here can serve a figure from
     * before a write that did not go through the model layer. MEASURED, both directions, with the
     * aggregate warmed by an Eloquent read of 0.00: a raw `DB::table('order_refunds')->insert()`
     * left the Eloquent sum at **0.00** against a table reading **100.00**, and
     * `(new OrderRefund)->flushCache()` corrected it; a cold read answered 100.00 correctly. The
     * direction of a stale read is the dangerous one -- a bound that is too LOOSE -- and it is not
     * reachable in production because every writer of that table is Eloquent
     * (`AccountProfileController` creates, `RefundAmonut()` updates, `BulkDelete` deletes), each of
     * which invalidates. **A FUTURE RAW WRITER WOULD BREAK THIS BOUND SILENTLY**, and a TEST that
     * plants a row raw after warming the cache measures the cache rather than the predicate --
     * `RefundCumulativeCapTest::test_a_prior_settlement_does_not_replace_the_nothing_was_paid_cause`
     * flushes for exactly that reason, and its own comment carries the figures.
     *
     * FAILS OPEN ON A QUERY ERROR AND SAYS SO AT `warning`, which is the one direction worth
     * arguing about. The alternative — refusing every refund when the table cannot be read — takes
     * a merchant's whole refund surface down over a schema problem, and the same failure direction
     * is already taken by `awaitingSettlement()` and `GatewayReference::unreconciled()`. The
     * refusal it would protect against needs a SECOND refund row for one order, which no shipped
     * door creates.
     *
     * @return array{0: float, 1: string, 2: float, 3: string} [bound, source, already refunded, source before]
     */
    /**
     * WHAT THIS ORDER HAS ALREADY SENT A PROVIDER AND THE PROVIDER HAS NOT YET CONFIRMED —
     * `P04-P6-04`, 2026-12-06, and it closes a MEASURED double payout.
     *
     * `lessWhatIsAlreadyRefunded()` subtracts `order_refunds` rows whose status is `Refunded`, and
     * its own comment says so: *"Only Refunded rows are counted: an Accept row is a request, not a
     * payout."* That was exactly right while every rail settled SYNCHRONOUSLY, because an `Accept`
     * row then really was a request and nothing else. **The third rail broke the premise, not the
     * rule.** A Mollie refund's ordinary successful answer is `queued`, so `I6` requires the row to
     * stay `Accept` — it has not settled — while the provider is *already paying the customer*.
     * For such a row "a request, not a payout" is false, and it is false in the direction that
     * costs money.
     *
     * MEASURED BEFORE THIS EXISTED (`AsyncRefundDoublePayoutTest`): entitlement 100.00, capture
     * 540.00. Press for 100.00 → Mollie queues it, row stays `Accept`. Press again for 60.00 → a
     * different figure, so a different idempotency key, so a SECOND real refund; the transition
     * `Accept → Refunded` is legal, so the state machine does not object; this method subtracted
     * nothing; and Mollie's own ceiling is the CAPTURE, not the entitlement, so the provider did
     * not object either. **160.00 asked for against an entitlement of 100.00, by two ordinary
     * presses.**
     *
     * THE RECORD READ HERE IS `order_gateway_references` UNDER THE REFUND LABEL, written by
     * {@see \App\Services\Payments\Refunds\GatewayRefundExecutor::recordProviderReference()}, and
     * ONLY the rows that are NOT `CONFIRMED`. A confirmed refund has already promoted its
     * `order_refunds` row to `Refunded`, so counting it here as well would subtract one payout
     * twice and freeze an order that is owed more. The row does not claim the money arrived — its
     * state is `unknown`, which is the honest word for a payout in flight.
     *
     * IT IS PER ORDER, NOT PER REFUND ROW, AND THAT IS THE RIGHT GRANULARITY. The entitlement is an
     * order-level ceiling, so a genuinely separate second return on the same order is not blocked
     * by an in-flight first one — it is simply offered the entitlement that is left. A door refusal
     * keyed on the order would have frozen the order instead, which is why the fix is here.
     *
     * `amount` ON THOSE ROWS IS IN MINOR UNITS, written by the executor, and this method answers in
     * the order's own major units — so it is divided by the SAME rule the executor multiplied by,
     * `GatewayRefundExecutor::minorUnitsFor()`'s ISO zero-decimal set, asked through
     * {@see \App\Services\Payments\Refunds\GatewayRefundExecutor::majorUnitsFor()} rather than by a
     * second `/ 100` here. Two conversions of one amount is how a correct refund becomes a recorded
     * disagreement, which is `GAP-1116`'s rule applied in the opposite direction.
     *
     * A FAILURE TO READ IS NOT SILENT AND IT DOES NOT REDUCE THE BOUND, which keeps this method's
     * failure mode the same as its caller's: a cap that cannot be computed stays where it was,
     * stated at `warning`.
     */
    private function refundsInFlightAtTheProvider($order, string $site): float
    {
        $orderId = $order->id ?? null;
        $storeId = $order->store_id ?? null;

        if (! \App\Services\GatewayReference::available()
            || ! is_numeric($orderId) || ! is_numeric($storeId)) {
            return 0.0;
        }

        $label = app(\App\Services\Payments\Refunds\GatewayRefundExecutor::class)
            ->refundGatewayLabelFor($order->payment_type ?? null);

        try {
            $rows = \Illuminate\Support\Facades\DB::table(\App\Services\GatewayReference::TABLE)
                ->where('store_id', (int) $storeId)
                ->where('order_id', (int) $orderId)
                ->where('gateway', $label)
                ->where('capture_state', '!=', \App\Services\GatewayReference::CONFIRMED)
                ->pluck('amount');
        } catch (\Throwable $theQueryFailed) {
            Log::warning('Refund entitlement could not read what this order has in flight at its gateway; the bound was not reduced', [
                'site' => $site,
                'order_id' => $orderId,
                'reason' => $theQueryFailed->getMessage(),
            ]);

            return 0.0;
        }

        $executor = app(\App\Services\Payments\Refunds\GatewayRefundExecutor::class);
        $currency = (string) ($order->currency_code ?? '');
        $type = (string) ($order->payment_type ?? '');
        $inFlight = 0.0;

        foreach ($rows as $amount) {
            if (! is_numeric($amount)) {
                continue;
            }

            $inFlight += $executor->majorUnitsFor($type, (int) $amount, $currency);
        }

        return max(0.0, $inFlight);
    }

    private function lessWhatIsAlreadyRefunded($order, float $bound, string $boundSource, string $site): array
    {
        $orderId = $order->id ?? null;

        if (! is_numeric($orderId) || (int) $orderId <= 0) {
            return [$bound, $boundSource, 0.0, $boundSource];
        }

        try {
            $query = \App\Models\OrderRefund::withoutGlobalScopes()
                ->where('order_id', (int) $orderId)
                ->where('refund_status', self::STATUS_SETTLED);

            $storeId = $order->store_id ?? null;

            if (is_numeric($storeId) && (int) $storeId > 0) {
                $query->where('store_id', (int) $storeId);
            }

            $alreadyRefunded = max(0.0, (float) $query->sum('refund_amount'));
        } catch (\Throwable $theQueryFailed) {
            Log::warning('Refund entitlement could not read what this order has already refunded; the bound was not reduced', [
                'site' => $site,
                'order_id' => $orderId,
                'bound' => $boundSource,
                'reason' => $theQueryFailed->getMessage(),
            ]);

            return [$bound, $boundSource, 0.0, $boundSource];
        }

        if ($this->cents($alreadyRefunded) <= 0) {
            return [$bound, $boundSource, 0.0, $boundSource];
        }

        /*
         * `GAP-1225` -- THE *"NOTHING WAS PAID"* CAUSE IS NOT OVERWRITTEN, AND NO FIGURE CHANGES.
         *
         * `boundedByWhatWasPaid()`'s FIRST arm tests `$boundSource === BOUND_NOTHING_PAID` -- the
         * fail-closed half of `J39`-b, whose refusal tells the merchant to RECORD THE PAYMENT. This
         * method runs before it, so a settled refund row on such an order rewrote the source and
         * the merchant was told instead that the order *"has already been refunded in full"*. Both
         * answers refuse at 0.00, so no money is at stake; what was lost is the remedy, which is
         * `GAP-316` exactly -- and it is the one remedy the merchant has.
         *
         * THE SUBTRACTION IS A NO-OP ON THIS BOUND BY CONSTRUCTION: `max(0.0, centAligned(0.00 -
         * anything))` is 0.00. So this returns early rather than computing a figure it would then
         * have to explain, and `already_refunded` is still REPORTED to the caller -- the same
         * posture `boundedByWhatWasPaid()` takes for the components it clamps but does not rewrite.
         *
         * STATED AT `warning` ANYWAY, because the shape is a disagreement between two records of
         * one order: a settled payout against a ledger that says nothing was ever collected. No
         * shipped chain produces it in that order (the cumulative bound would have refused the
         * settlement), which is why it is logged rather than refused.
         */
        if ($boundSource === self::BOUND_NOTHING_PAID) {
            Log::warning('Refund entitlement found settled refunds on an order that records no payment', [
                'site' => $site,
                'order_id' => $orderId,
                'store_id' => $order->store_id ?? null,
                'already_refunded' => (string) $alreadyRefunded,
                'bound' => $boundSource,
                'reason' => 'GAP-1225. store_order_financials records nothing collected on this '
                    . 'order and order_refunds records a settled payout against it, which is a '
                    . 'disagreement between two records of one order. The nil-payment cause is '
                    . 'kept because its refusal names the remedy (record the payment) and the '
                    . 'subtraction changes no figure: the bound is already 0.00.',
            ]);

            return [$bound, $boundSource, $alreadyRefunded, $boundSource];
        }

        $reduced = max(0.0, $this->centAligned($bound - $alreadyRefunded));

        Log::warning('Refund entitlement was reduced by what this order has already refunded', [
            'site' => $site,
            'order_id' => $orderId,
            'store_id' => $order->store_id ?? null,
            'bound_before' => (string) $bound,
            'bound_source_before' => $boundSource,
            'already_refunded' => (string) $alreadyRefunded,
            'bound_after' => (string) $reduced,
            'reason' => 'J39: "Never refund more than the eligible amount actually paid." The bound '
                . 'was per REQUEST and nothing subtracted a prior settled payout, so the '
                . 'whole-order ceiling was payable once per order_refunds row (GAP-1103, measured '
                . 'at 1080.00 against 540.00 collected). Only Refunded rows are counted: an Accept '
                . 'row means a merchant agreed and no money moved.',
        ]);

        return [$reduced, self::BOUND_LESS_PRIOR_SETTLEMENTS, $alreadyRefunded, $boundSource];
    }

    private function boundedByWhatWasPaid(
        float $limit,
        string $basis,
        float $bound,
        string $boundSource,
        $order,
        string $site,
        array $components
    ): array {
        if ($boundSource === self::BOUND_NOTHING_PAID) {
            /*
             * THE FAIL-CLOSED HALF OF `J39`-b. The ledger has a row for this order and it records
             * that nothing was ever collected, so there is no eligible amount and no figure is
             * refundable. `BASIS_NOTHING_PAID` rather than `BASIS_AMOUNT_PAID` with a zero limit,
             * so the caller can say WHY -- see that constant's own note.
             */
            Log::warning('Refund entitlement is nil: the order records no payment to refund', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'computed_ceiling' => (string) $limit,
                'order_total' => (string) $components['order_total'],
                'reason' => 'store_order_financials records this order with nothing paid, and the '
                    . 'owner ruling of 2026-11-30 bounds a refund by the amount actually paid. A '
                    . 'delivered, Unpaid, cod order admitted its whole total before this bound '
                    . 'existed. Recording the payment makes the refund available again.',
            ]);

            return [0.0, self::BASIS_NOTHING_PAID, true];
        }

        if ($boundSource === self::BOUND_LESS_PRIOR_SETTLEMENTS && $this->cents($bound) <= 0) {
            /*
             * `GAP-1103`: EVERY ELIGIBLE UNIT HAS ALREADY GONE BACK, AND THAT IS ITS OWN CAUSE.
             *
             * Without this arm the zero falls through to `BASIS_NO_RECORDED_AMOUNT` below, whose
             * log line names three causes that apply to NONE of these rows (no recorded payment
             * amount, no recorded total, the `createForOrder()` shape) and whose refusal sentence
             * tells the merchant to record the order's total. That is `GAP-316` exactly: a
             * confidently wrong answer naming the one thing the merchant cannot change while
             * withholding the one fact they can act on. The remedy here is that there is none —
             * the money has been returned — and the merchant has to be told that.
             */
            Log::warning('Refund entitlement is nil: this order has already been refunded in full', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'computed_ceiling' => (string) $limit,
                'order_total' => (string) $components['order_total'],
                'reason' => 'J39: "Never refund more than the eligible amount actually paid." The '
                    . 'settled refunds on this order already account for everything it records as '
                    . 'collected, so nothing remains payable. A second full payout here is the '
                    . 'defect GAP-1103 measured at 1080.00 against 540.00 collected.',
            ]);

            return [0.0, self::BASIS_ALREADY_REFUNDED, true];
        }

        if ($this->cents($bound) <= 0) {
            /*
             * `F3` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30 -- AND THE HOLE WAS THE
             * SHAPE OF THIS GUARD RATHER THAN OF THE DECISION TABLE ABOVE IT.
             *
             * This condition was `$bound > 0 && ...`, so a bound of ZERO from a NON-nil source
             * applied NOTHING and the computed ceiling stood unbounded. MEASURED on real MariaDB:
             * `payment_status = 'paid'`, `paid_amount = 0.00`, `orders.final_price` NULL -- the
             * row {@see amountActuallyPaid()} answers `BOUND_ORDER_TOTAL_SILENT` for -- settled
             * **520.00** against a ledger recording **0.00** collected, and with 9,000.00 of goods
             * on the lines it settled 9,020.00.
             *
             * THAT POPULATION IS PRODUCED BY THE WRITER THIS ARM EXISTS TO ACCOMMODATE.
             * `createForOrder()` sets `paid_amount = (float) ($order->final_price ?? 0)`, so an
             * order created `Paid` with no recorded total gets `paid`/`0.00` BY CONSTRUCTION, and
             * `GAP-294` records that NULL-`final_price` orders exist. The decision table says such
             * a row is bounded by `orders.final_price` -- and for the only population it was
             * written for there is no such figure. So the ruling's last sentence had nothing to
             * check against and was not enforced at all.
             *
             * REFUSING IS NOT A NEW MONEY RULE, which is why it is an engineering correction.
             * Before `J39` existed `RefundAmonut()` passed `$order->final_price` as the ceiling, so
             * an order with no recorded total was ALREADY refused; `J39`'s goods-based ceiling is
             * what made it payable. This restores the earlier answer, and the remedy is in the
             * merchant's hands: recording the order's total gives the bound a figure again.
             *
             * `BASIS_NO_RECORDED_AMOUNT` AND NOT `BASIS_NOTHING_PAID`, because the two have
             * different remedies -- record the TOTAL, not the PAYMENT -- and GAP-316 is about
             * naming the one the merchant can act on.
             */
            Log::warning('Refund entitlement is nil: no recorded amount bounds this refund', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'computed_ceiling' => (string) $limit,
                'bound' => $boundSource,
                'order_total' => (string) $components['order_total'],
                'reason' => 'The owner ruling of 2026-11-30 bounds a refund by the amount actually '
                    . 'paid. This order records no payment amount AND no total, so there is no '
                    . 'figure to bound it by at all, and an unbounded ceiling is not bounded. '
                    . 'createForOrder() writes paid_amount from orders.final_price, so an order '
                    . 'created Paid with no total gets this shape by construction (GAP-294). '
                    . 'Recording the order total makes the refund available again.',
            ]);

            return [0.0, self::BASIS_NO_RECORDED_AMOUNT, true];
        }

        if ($this->cents($limit) > $this->cents($bound)) {
            Log::warning('Refund entitlement was bounded by the amount recorded as paid', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'computed_ceiling' => (string) $limit,
                'bound' => $boundSource,
                'bound_amount' => (string) $bound,
                'order_total' => (string) $components['order_total'],
                'goods' => (string) $components['goods'],
                'shipping' => (string) $components['shipping'],
                'tax' => (string) $components['tax'],
                'reason' => 'The returned goods, the shipping charged and the recorded tax add to '
                    . 'more than this order records as paid. The known causes are a part-paid '
                    . 'order, inclusive tax pricing on a GUEST order (Cart::cart_list_cookie '
                    . 'records the tax and does not add it to the charge; the signed-in cart does '
                    . 'add it), an un-prorated coupon, and a total a prior return wrote down. '
                    . 'Compared in cents, so a binary representation difference is not one of '
                    . 'them.',
            ]);

            return [$this->centAligned($bound), self::BASIS_AMOUNT_PAID, true];
        }

        return [$this->centAligned($limit), $basis, false];
    }

    /**
     * AN AMOUNT AT THE PRECISION THE PAYOUT IS STORED AT -- `F11` of the second independent
     * financial review, 2026-11-30.
     *
     * {@see settlementAmount()} ends `round($amount, 2)`, so that the sum of three `double`
     * columns cannot carry a femto-cent tail into a money column. The CEILING it is bounded by was
     * not rounded, so the two disagreed: MEASURED with components 100.125 + 5.005 + 5.005 =
     * 110.135 and `paid_amount` 110.14, a posted 105.13 stored **110.14** while the
     * `refund.settled` audit row recorded `cap_limit` **110.135** -- a row saying the payout
     * exceeded the ceiling it was computed from, which makes it useless as the evidence it exists
     * to be. The "never more than actually paid" invariant survived (110.14 is what was paid); the
     * audit row did not.
     *
     * `cents()` AND NOT A SEPARATE `floor()`, deliberately: this class already has exactly one
     * answer to "how many cents is this", and the bound's own comparison uses it. A second
     * quantisation here would make the ceiling 110.13 while the comparison still read 11014 cents
     * -- two answers in one class, which is the shape of the defect being fixed rather than a
     * tighter version of it.
     *
     * THE COST, STATED: a three-decimal currency (KWD, BHD, OMR, TND) has its ceiling quantised to
     * two places. The PAYOUT already was, by the `round()` above, so this adds no new loss -- it
     * removes a disagreement. Honouring a currency's real minor unit needs a per-currency figure
     * `currency_rates` does not carry (it has `currency_code`, `currency_name`, `symbol`,
     * `rate_per_usd`, `is_active` and nothing about precision), and inventing one is a money
     * decision.
     */
    private function centAligned(float $amount): float
    {
        return $this->cents($amount) / 100;
    }

    /**
     * WHAT THE ORDER RECORDS AS ACTUALLY PAID, and which figure that came from.
     *
     * THE OWNER'S `J39`-b, 2026-11-30, verbatim: **"Clamp against what was actually paid."** The
     * figure is `store_order_financials.paid_amount`, `decimal(15,2)` in the measured production
     * DDL ({@see \App\Support\Database\GateFProductionSchema}) and in its own migration.
     *
     * WHY THAT COLUMN IS USABLE AS A BOUND -- three facts, each verified rather than assumed:
     *
     *   1. ONE FILE WRITES IT. `OrderFinancialService` and nothing else: `createForOrder()` behind
     *      its own `$exists` guard (so one row per order), `markFinancialAsPaid()` when a payment
     *      is confirmed, `markFinancialAsUnpaid()` when one is reversed. A census over every PHP
     *      file under `app/`, keyed on the WRITE and not on the spelling, asserts it --
     *      `RefundSettlementCarriesTheTaxTest::test_premise_no_refund_path_writes_the_paid_amount`.
     *      (Keyed on the spelling it reported `StoreFinanceController` too, where the occurrence is
     *      an `AuditLog::record()` field. CLAUDE.md records that census failure eight times.)
     *   2. NO REFUND PATH WRITES IT. `OrderEntitlementReversal::reverse()` -- the one thing a
     *      settled refund does to this table -- writes `payment_status` alone and deliberately
     *      PRESERVES `paid_amount` and `paid_at` (P4-F124, its own docblock's principle 2). So the
     *      bound cannot be moved by the workflow it bounds.
     *   3. `product_return()` CANNOT REACH IT, which is what makes it tighter than
     *      `orders.final_price` for the GAP-261 / P4-F082 inflation.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE DECISION TABLE, AND THE TENSION IN THE RULING IT RESOLVES
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The ruling requires BOTH "fail closed for an order with no financial row" and "without
     * refusing legitimate refunds on historical ones". Those pull opposite ways, so each shape is
     * decided on its own evidence:
     *
     *   | the row                          | bound                  | why                        |
     *   |----------------------------------|------------------------|----------------------------|
     *   | `paid_amount` > 0                | that figure            | the ruling, directly       |
     *   | 0, state records a payment       | `orders.final_price`   | a RECORDING gap, not a nil |
     *   | 0, state records no payment      | NOTHING is refundable  | the fail-closed half       |
     *   | no row at all                    | `orders.final_price`   | historical; see below      |
     *   | the table cannot be read         | `orders.final_price`   | unmigrated environment     |
     *
     * WHY "NO ROW" FALLS BACK RATHER THAN REFUSING, measured rather than assumed. The row is
     * written by `OrderObserver::created` -> `createForOrder()` and by nothing else; the table's
     * migration is dated 2026-11-02 and BACKFILLS NOTHING; and that observer SWALLOWS its own
     * failure (P4-F032: a store with no wallet row lost the ledger entry permanently). So "no row"
     * is not a tampering shape -- it is EVERY ORDER OLDER THAN THE TABLE, plus every order whose
     * observer threw. Refusing those would refuse a legitimate refund on a real, paid, historical
     * order, which is the failure direction the ruling's own second clause forbids. 20 of 20 orders
     * written through the model DO get a row
     * (`RefundSettlementCarriesTheTaxTest::test_premise_an_order_created_through_the_product_gets_a_financial_row`),
     * so the fallback is not the ordinary path. It is LOGGED and REPORTED through `bound`, so a
     * rising count is visible rather than silent.
     *
     * THE TENANT PREDICATE IS EXPLICIT. `store_order_financials` is a raw-query table and
     * `null_tenant => 'open'` means no global scope would help even if it were a model, so the
     * order's own `store_id` is in the WHERE -- CLAUDE.md's "never let the scope be your only
     * tenant check". An order with no `store_id` matches no row and takes the fallback. So does an
     * order whose financial row names a DIFFERENT store, which is a shape `OrderFinancialService`
     * records as reachable ("an order and its financial row naming different stores"): such a
     * refund is bounded by the order's own total rather than refused, because a data disagreement
     * between two tables is not evidence that the customer paid nothing.
     *
     * A QUERY FAILURE IS CAUGHT, AND THAT IS NOT A SWALLOW. The table is a GATE F one; an
     * environment where the migration has not run must not have every refund refused by a missing
     * table, and the reversal tests already skip for exactly that reason. The exception is logged
     * at `critical` and the historical fallback applies.
     *
     * @return array{0: float, 1: string}
     */
    private function amountActuallyPaid($order, float $orderTotal, string $site): array
    {
        $orderId = $order->id ?? null;
        $storeId = $order->store_id ?? null;

        if ($orderId === null || $storeId === null) {
            return [$orderTotal, self::BOUND_ORDER_TOTAL];
        }

        try {
            $rows = \Illuminate\Support\Facades\DB::table('store_order_financials')
                ->where('order_id', $orderId)
                ->where('store_id', $storeId)
                ->orderBy('id')
                /* `F2`: `currency_code` is read for the denomination check below, which is the one
                   thing that makes `paid_amount` comparable with the order's own columns. */
                ->get(['id', 'paid_amount', 'payment_status', 'currency_code']);
        } catch (\Throwable $e) {
            Log::critical('Refund entitlement could not read what was paid; the order total stood in', [
                'site' => $site,
                'order_id' => $orderId,
                'error' => $e->getMessage(),
                'reason' => 'store_order_financials is a GATE F table. Refusing every refund in an '
                    . 'environment where its migration has not run would be a worse failure than '
                    . 'bounding by the order total, which is what shipped before this ruling.',
            ]);

            return [$orderTotal, self::BOUND_ORDER_TOTAL];
        }

        if ($rows->isEmpty()) {
            Log::warning('Refund entitlement bounded by the order total: the order has no financial record', [
                'site' => $site,
                'order_id' => $orderId,
                'order_total' => (string) $orderTotal,
                'reason' => 'store_order_financials is written only by OrderObserver::created and '
                    . 'its migration backfills nothing, so an order older than the table has no '
                    . 'row. Refusing such a refund would refuse a legitimate historical one.',
            ]);

            return [$orderTotal, self::BOUND_ORDER_TOTAL];
        }

        $row = $rows->first();

        /* `(float)` AND NOT `toAmount()`, deliberately: that helper logs *"Refund amount request
           carried a sign and was refused"* for a value containing a minus, which is a true
           sentence about a REQUEST and a false one about a ledger column. A negative figure here is
           a data problem upstream; it floors at zero and is then decided by the row's own state
           below, exactly as a zero is. */
        $paid = max(0.0, (float) ($row->paid_amount ?? 0));

        if ($rows->count() > 1) {
            /* DEFENSIVE, AND MEASURED UNREACHABLE RATHER THAN ASSUMED SO: one row per order is
               enforced three ways -- `createForOrder()`'s own `$exists` guard, the migration's
               `$table->unique('order_id', 'uq_store_order_financial_order')`, and that same UNIQUE
               KEY in the measured production DDL (`GateFProductionSchema`). A second row is
               therefore a schema that is not this one, which is exactly when a bound must not be
               computed from an assumption. The LOWEST id is used: summing could add a duplicate's
               figure to the bound, and that is the only direction that could over-refund. */
            Log::critical('Refund entitlement read the first of several financial records for one order', [
                'site' => $site,
                'order_id' => $orderId,
                'rows' => $rows->count(),
                'used' => (string) $paid,
            ]);
        }

        if ($paid > 0) {
            /*
             * `F2` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30 -- A BOUND IN ANOTHER
             * DENOMINATION IS NOT A BOUND, AND THIS ARRIVED WITH THE BOUND ITSELF.
             *
             * `StoreCurrencyConversionService::convertStoreCurrentValues()`, reached from the
             * merchant's own Settings screen through `StoreCurrencyChange::apply()`, rewrites
             * `orders.product_json` line prices, `delivery_price`, `tax_price`, `coupon_price`,
             * `return_price`, `final_price` AND `orders.currency_code` for every
             * `payment_type = 'cod'`, `delivered_status = 0` order -- and touches
             * `store_order_financials` NOT AT ALL, neither `paid_amount` nor that table's own
             * `currency_code`. MEASURED on real MariaDB: an order converted to SYP (goods
             * 6,500,000 / shipping 260,000 / tax 260,000, charged 7,020,000) beside an untouched
             * ledger row reading `USD` / `540.00` answered `basis = amount_actually_paid`,
             * `limit = 540.00`, and a posted 6,500,000 SETTLED 540.00 -- with the merchant told
             * *"the amount was reduced to what this order records as paid"* on a refund that was
             * fully owed. A 7,019,460.00 shortfall, and the error is a RATIO rather than an amount.
             *
             * BEFORE `J39`-b THIS COULD NOT HAPPEN: the bound was `orders.final_price`, which is
             * in the same denomination as the components by construction.
             *
             * NOT CONVERTED HERE, DELIBERATELY. Converting would read `CurrencyRate` -- the
             * store's CURRENT rates -- which the owner's ruling excludes in terms (*"use the
             * original recorded order amounts, not current tax settings"* is the same principle),
             * and would put a rate multiplication on a refund path with no rate history to do it
             * honestly. The figure is simply not comparable, so the bound falls back to the
             * order's own recorded total, which IS in the right denomination and IS the bound that
             * shipped before this ruling.
             *
             * BOTH CODES MUST BE PRESENT TO DISAGREE. Either column may be NULL on a historical
             * row, and "unknown" is not "different" -- treating it as different would quietly
             * loosen the bound for every order written before `orders.currency_code` existed.
             *
             * THE RESIDUAL, STATED RATHER THAN HIDDEN: the two writers derive the code from
             * DIFFERENT fallback chains (`OrderCurrencyStamp::codeFor()` is
             * `defult_currancy ?? currency ?? 'USD'`; `createForOrder()` is
             * `defult_currancy ?? $wallet->currency_code ?? 'USD'`), so a store with no
             * `defult_currancy` setting and a wallet denominated in something else disagrees with
             * no conversion having happened, and falls back to the order's own total. That is
             * logged at `critical` on every such refund rather than left silent.
             *
             * THE DIRECTION OF THAT COST IS **BOTH**, AND THIS SAID "A BOUND ONE STEP LOOSER"
             * UNTIL THE THIRD INDEPENDENT FINANCIAL REVIEW ASKED. The fallback is
             * `orders.final_price`, so which way a spurious mismatch moves the bound depends on
             * how the two figures compare:
             *
             *   - `paid_amount < final_price`  -> the fallback is LOOSER. The sentence this
             *     replaces described only this case.
             *   - `paid_amount > final_price`  -> the fallback is TIGHTER, and it **refuses money
             *     that is owed.** This is reachable rather than theoretical:
             *     `Order::performProductReturn()` writes `final_price` DOWN by the returned value
             *     (`$final_price = $original_total - $return_price`, then
             *     `$Order->final_price = SetNumber($final_price)`) and never touches
             *     `store_order_financials`, so after a line return the ledger still records the
             *     full amount collected while the order's total records less.
             *
             * SO THE HONEST STATEMENT IS: a spurious mismatch costs accuracy in EITHER direction,
             * a missed real one costs a refund wrong by an exchange RATIO, and the `critical` line
             * is what makes either visible. The arm is still preferred because a ratio error is
             * unbounded and these are bounded by the order's own recorded total.
             *
             * WHAT IT CANNOT DO, which is the half that keeps it safe: it sits inside
             * `if ($paid > 0)`, so it can never reopen `BOUND_NOTHING_PAID` -- an order with
             * nothing recorded as collected is refused before this arm is reached, whatever the
             * two currency codes say. Verified by reading the enclosure, not by reasoning about
             * it.
             */
            $orderCurrency = strtoupper(trim((string) ($order->currency_code ?? '')));
            $ledgerCurrency = strtoupper(trim((string) ($row->currency_code ?? '')));

            if ($orderCurrency !== '' && $ledgerCurrency !== '' && $orderCurrency !== $ledgerCurrency) {
                Log::critical('Refund entitlement ignored the recorded payment: it is in another currency', [
                    'site' => $site,
                    'order_id' => $orderId,
                    'order_currency' => $orderCurrency,
                    'ledger_currency' => $ledgerCurrency,
                    'paid_amount' => (string) $paid,
                    'order_total' => (string) $orderTotal,
                    'reason' => 'StoreCurrencyConversionService::convertStoreCurrentValues rewrites '
                        . 'the order columns and orders.currency_code for a cod, undelivered order '
                        . 'and does not touch store_order_financials, so the two can be in '
                        . 'different denominations. Comparing them as numbers made a refund wrong '
                        . 'by an exchange rate. The order total stands in because it is in the same '
                        . 'denomination as the components.',
                ]);

                return [$orderTotal, self::BOUND_ORDER_TOTAL_CURRENCY_MISMATCH];
            }

            return [$paid, self::BOUND_PAID_AMOUNT];
        }

        if (in_array(strtolower(trim((string) ($row->payment_status ?? ''))), self::LEDGER_STATES_THAT_RECORD_A_PAYMENT, true)) {
            Log::warning('Refund entitlement bounded by the order total: the financial record states a payment but no amount', [
                'site' => $site,
                'order_id' => $orderId,
                'ledger_state' => (string) ($row->payment_status ?? ''),
                'order_total' => (string) $orderTotal,
                'reason' => 'GAP-294: an order created Paid with no recorded total gets '
                    . 'paid_amount 0 beside payment_status paid. That is a recording gap in the '
                    . 'writer, not evidence that nothing was collected, so it must not refuse the '
                    . 'refund.',
            ]);

            return [$orderTotal, self::BOUND_ORDER_TOTAL_SILENT];
        }

        /*
         * `F4` OF THE SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30 -- THE SAME RECORDING GAP
         * WITH THE OTHER RECORD NAMING THE PAYMENT.
         *
         * THE SIX-STEP CHAIN, DRIVEN END TO END RATHER THAN READ
         * (`RefundSettlementCarriesTheTaxTest::test_a_line_return_then_a_cod_collection_does_not_make_the_rest_unrefundable`
         * executes every link; measured HTTP 422 before this arm existed):
         *
         *   a delivered COD order; the owning customer calls `POST api/{slug}/product-return`,
         *   which writes `orders.return_price` UP and `orders.final_price` DOWN (540.00 -> 240.00)
         *   and leaves `delivered_status` at 1; the driver collects the written-down total and the
         *   merchant records it on the panel door, which flips `orders.payment_status` to `Paid`;
         *   `OrderObserver::updated()` -> `syncFromOrder()` -> `markFinancialAsPaid()` then RETURNS
         *   BEFORE WRITING ANYTHING, because `SettledOrderRule::isSettled(1, 300)` is true -- the
         *   `J20` refusal, whose purpose is to withhold the WALLET CREDIT, not to decline to record
         *   what arrived. So `paid_amount` stays 0.00 and the ledger state stays `unpaid`.
         *
         * The shopper then files a refund on the remaining lines and the merchant was refused
         * *"Nothing has been recorded as paid on this order ... Record the payment against the
         * order first"* -- PERMANENTLY, because recording it re-enters the same refused credit for
         * as long as `return_price` is positive. Before `J39`-b the bound was
         * `orders.final_price`, which this chain writes down but leaves positive, so the remaining
         * goods were refundable: the slice turned a payable refund into a permanent refusal.
         *
         * THIS IS THE ROW ABOVE, NOT A NEW RULE. That row says a ledger state naming a payment
         * beside a zero amount is a RECORDING GAP rather than evidence that nothing was collected.
         * Here the record naming the payment is the ORDER's own `payment_status` and the ledger is
         * the one with no figure. Same disagreement, same evidence, same answer: the order's own
         * recorded total -- which in this chain is exactly what the driver collected.
         *
         * IT DOES NOT REOPEN THE GAP `J39`-b CLOSED. That gap was *"a delivered, **Unpaid**, cod
         * order admitted 540.00 while paid_amount was 0.00"*: `orders.payment_status` says `Unpaid`
         * there, so it still falls through to `BOUND_NOTHING_PAID`.
         * `test_f4_does_not_reopen_the_unpaid_order_the_bound_was_written_for` drives it.
         *
         * `normalizePaymentStatus()`'S OWN SPELLINGS, not a bare `=== 'paid'`. That method maps
         * `paid`/`success`/`succeeded`/`completed` to `paid`, and the order column is free text
         * written by several doors, so keying on one spelling would answer differently from the
         * ledger writer for the same order.
         */
        if (in_array($this->orderPaymentState($order), self::LEDGER_STATES_THAT_RECORD_A_PAYMENT, true)) {
            Log::warning('Refund entitlement bounded by the order total: the order records a payment the ledger does not', [
                'site' => $site,
                'order_id' => $orderId,
                'order_payment_status' => (string) ($order->payment_status ?? ''),
                'ledger_state' => (string) ($row->payment_status ?? ''),
                'order_total' => (string) $orderTotal,
                'reason' => 'markFinancialAsPaid() returns before writing when '
                    . 'SettledOrderRule::isSettled() is true, so a COD order whose line was '
                    . 'returned and whose remaining total was then collected has orders.'
                    . 'payment_status Paid beside paid_amount 0.00. That is a recording gap in the '
                    . 'writer, not evidence that nothing was collected, and refusing it made the '
                    . 'remaining goods permanently unrefundable.',
            ]);

            return [$orderTotal, self::BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT];
        }

        return [0.0, self::BOUND_NOTHING_PAID];
    }

    /**
     * `orders.payment_status`, in the ledger's own vocabulary -- `F4`, 2026-11-30.
     *
     * The ledger column is an enum; the ORDER column is free text that several doors write. This
     * maps the order's value with the same spellings
     * `OrderFinancialService::normalizePaymentStatus()` accepts, so the two records of one fact are
     * compared in one vocabulary rather than by whichever word a particular door happened to use.
     * Kept here rather than shared: that method is `private` and reaching into it would couple a
     * read-only refund ceiling to a service that writes the ledger, which is the coupling
     * {@see amountActuallyPaid()}'s first premise ("one file writes it") depends on NOT existing.
     * `RefundSettlementCarriesTheTaxTest::test_premise_the_order_payment_vocabulary_matches_the_ledger_writer`
     * asserts the two agree on every spelling, so they cannot drift.
     *
     * @param  \App\Models\Order|object $order
     */
    private function orderPaymentState($order): string
    {
        return match (strtolower(trim((string) ($order->payment_status ?? '')))) {
            'paid', 'success', 'succeeded', 'completed' => 'paid',
            'partial', 'partially_paid' => 'partially_paid',
            default => '',
        };
    }

    /**
     * An amount as whole cents, for a comparison that is not an IEEE-754 artefact.
     *
     * `round()` BEFORE the integer cast, not `(int)` alone: `(int) (0.29 * 100)` is **28**, because
     * the cast truncates toward zero. That would make the comparison wrong in the opposite,
     * money-moving direction -- a real one-cent excess would stop being seen.
     */
    private function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * THE TAX THE CUSTOMER ACTUALLY PAID, from the order's own recorded figure.
     *
     * Called only when the whole order has come back. Returns `[amount, source]` where the source
     * is one of the `TAX_*` constants and is ALWAYS populated, because a bare 0.00 cannot tell a
     * zero-rated order from one whose record could not be read -- and the brief's instruction for
     * the second case is to withhold and report it, not to compute anything.
     *
     * `is_numeric()` ON THE RAW VALUE, NOT `toAmount()`, and the difference is the whole point.
     * `toAmount()` reproduces the controller's `preg_replace('/[^0-9.]/', '', ...)`, so it would
     * read a stored `'20.00abc'` as 20.00 and a stored `'twenty'` as 0.00 -- the first is a guess
     * about a money column and the second is indistinguishable from a zero-rated order. Here an
     * unreadable figure is withheld and SAID.
     *
     * AND UNTIL THE OWNER'S `J39`-d OF 2026-11-30 THAT CLAIM WAS FALSE FOR THE LIVE CALLER, which
     * is the correction this paragraph carries. `Order::$casts` declares `'tax_price' => 'float'`,
     * so for a real `Order` the cast ran FIRST and `is_numeric()` was handed a float that is
     * numeric by construction: measured on a persisted `Order`, a stored `'20.00abc'` GRANTED
     * 20.00 with `tax_source = orders.tax_price`, while the same bytes through a `DB::table()`
     * stdClass -- which the test and the MySQL harness pass, and the live caller never does --
     * reported `recorded_tax_unreadable`. So the branch was dead where it mattered and alive only
     * in its own evidence. {@see recordedTax()} now reads the RAW stored attribute for a persisted
     * model, which makes the branch reachable from `RefundAmonut()` and is also the literal reading
     * of "use the ORIGINAL RECORDED order amounts".
     *
     * AN ENGINE DIFFERENCE, stated rather than assumed: production runs MySQL with
     * `'strict' => false`, which COERCES a non-numeric write into the double column, so a sloppy
     * write lands as a number there and this branch is not reached; SQLite's type affinity stores
     * the text and it is. Measured both ways by §H of
     * `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`. That is a statement
     * about the ENGINE and it is unchanged by the fix above: on MySQL the column holds a number
     * whichever way it is read, so the branch stays unreachable THERE -- for a reason in the
     * database rather than a reason in this class.
     *
     * A NON-POSITIVE RECORDED TAX CONTRIBUTES NOTHING in either direction. A negative one is a
     * data problem upstream, and letting it REDUCE the ceiling would be this method quietly making
     * a money decision about a figure it does not trust.
     *
     * @return array{0: float, 1: string}
     */
    private function taxActuallyPaid($order, float $orderTotal, string $site): array
    {
        $recorded = $this->recordedTax($order);

        if ($recorded === null || (is_string($recorded) && trim($recorded) === '')) {
            return [0.0, self::TAX_WITHHELD_NOT_RECORDED];
        }

        if (! is_numeric($recorded)) {
            /* NO APOSTROPHE IN THIS MESSAGE, and that is deliberate rather than style.
               `SecurityLogInventoryTest::censusFromSource()` captures the message with
               `[\'"]([^\'"]{10,200})`, so an escaped quote TRUNCATES the census key -- this line
               and the one below would both have been inventoried as "Refund entitlement withheld
               the tax: the order", two rows with one key, and the resync tool re-points rows by
               (file, message). Measured on the first run of the resync. */
            Log::warning('Refund entitlement withheld the tax: the recorded tax is not a number', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'recorded_tax' => (string) (is_scalar($recorded) ? $recorded : gettype($recorded)),
                'reason' => 'The owner ruling requires the tax ACTUALLY PAID, taken from the '
                    . 'original recorded order amounts. A figure that cannot be read is withheld '
                    . 'rather than guessed at.',
            ]);

            return [0.0, self::TAX_WITHHELD_UNREADABLE];
        }

        $tax = (float) $recorded;

        if ($tax <= 0) {
            return [0.0, self::TAX_WITHHELD_NOT_RECORDED];
        }

        if ($orderTotal <= 0) {
            Log::warning('Refund entitlement withheld the tax: the order records no total to bound it by', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'recorded_tax' => (string) $tax,
                'reason' => 'GAP-294: orders really do carry a NULL final_price. "Never refund '
                    . 'more than the eligible amount actually paid" cannot be honoured for a tax '
                    . 'arm with no recorded charge to check it against, so the tax is withheld '
                    . 'while the goods and shipping ceiling is left exactly as it was.',
            ]);

            return [0.0, self::TAX_WITHHELD_NO_RECORDED_TOTAL];
        }

        return [$tax, self::TAX_SOURCE_RECORDED];
    }

    /**
     * THE TAX AS IT WAS RECORDED, before any cast had an opinion about it.
     *
     * `Order::$casts` carries `'tax_price' => 'float'`, so `$order->tax_price` on a real model is
     * always numeric -- which silently disarmed {@see taxActuallyPaid()}'s `is_numeric()` guard for
     * every live caller. The raw attribute is the figure the column actually holds.
     *
     * THREE GUARDS, each for a shape that exists:
     *
     *   * NOT A MODEL. The MySQL harness and several tests pass the engine's own `stdClass`
     *     deliberately (`Order` is `Cachable`, and a model read can serve a pre-write row), and it
     *     has no raw-attribute bag at all.
     *   * NOT PERSISTED. `new Order(['tax_price' => 20])` has an EMPTY original bag, so
     *     `getRawOriginal()` would answer null and withhold a tax that is plainly there. Measured.
     *   * NOT LOADED. A model hydrated by a partial `select()` has no entry either, and null here
     *     means "say nothing", not "withhold": the caller falls back to the attribute, which is the
     *     behaviour that shipped.
     *
     * `getRawOriginal()` AND NOT `getAttributes()`: for a model whose `tax_price` a caller has
     * changed in memory but not saved, the ORIGINAL is the recorded amount, and the ruling says to
     * use the recorded amounts. `RefundAmonut()` does not touch the column before computing the
     * ceiling, so the two agree there anyway.
     *
     * @param  \App\Models\Order|object $order
     * @return mixed the stored value, or the cast attribute when there is no stored one
     */
    private function recordedTax($order)
    {
        if ($order instanceof \Illuminate\Database\Eloquent\Model && $order->exists) {
            $raw = $order->getRawOriginal('tax_price');

            if ($raw !== null) {
                return $raw;
            }
        }

        return $order->tax_price ?? null;
    }

    /**
     * THE FIGURE THAT IS ACTUALLY PAID OUT -- the owner's `J39`-a of 2026-11-30, verbatim:
     * **"Complete it: the figure must carry the tax."**
     * =============================================================================================
     *
     * WHY THIS METHOD EXISTS AT ALL, which is the finding an independent financial review made
     * after the first form of `J39`'s tax arm shipped. That change raised the CEILING from 520.00
     * to 540.00 and changed nothing about what any client sends, so the requirement -- a FULL
     * REFUND MUST INCLUDE THE TAX ACTUALLY PAID -- was not met. Measured end to end on the
     * canonical order: the screen posts 520.00, the settlement stored 520.00, `capped = false`, and
     * the tax did not come back. `resources/views/order/refund_details.blade.php` had ZERO
     * occurrences of `tax` and ZERO editable `refund_amount` inputs -- it posts the TEXT of a
     * rendered cell -- so a merchant could not cause the tax to be refunded even deliberately.
     *
     * SERVER-SIDE, AND THE RULING SAYS SO IN TERMS: *"rather than relying on a client to send it."*
     * This is the one place every door shares and the one place no client can reach, which is why
     * the arm is here and not in the view's script or in the controller.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     * THE ARITHMETIC, AND WHAT EACH PART OF IT REFUSES
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     *     amount = min(capped(requested) + tax, ceiling)
     *
     *   * `cappedRefundAmount()` STILL DOES THE CAPPING AND IS UNTOUCHED, so the sign refusal, the
     *     coercion and the `capped` flag all still describe the live primitive and its own tests
     *     and MySQL harnesses still measure what runs.
     *   * ONLY A POSITIVE REQUEST IS COMPLETED. A signed or unreadable request collapses to 0.00
     *     and must STAY 0.00: completing it would turn a refusal into a tax-sized payout, which is
     *     the one way this change could invent money.
     *     `RefundSettlementCarriesTheTaxTest::test_a_signed_request_is_still_refused_and_does_not_become_a_tax_refund`.
     *   * `min(..., ceiling)` IS WHAT MAKES DOUBLE-COUNTING UNREACHABLE. The ceiling already
     *     contains the tax and is itself bounded by what was actually paid, so a client that posts
     *     a figure already carrying the tax is not topped up past it. No client posts such a figure
     *     today; `RefundTaxEntitlementTest` does, and the API could.
     *   * THE COMPLETION IS WITHHELD WHEN THE TAX IS ALREADY INSIDE THE LINE PRICES, and this is
     *     the subtlest rule here. **IT WAS GATED ON `paid_ceiling_applied` UNTIL `F1` OF THE
     *     SECOND INDEPENDENT FINANCIAL REVIEW, 2026-11-30, AND THAT WAS WRONG BY 19.00 ON A
     *     539.00 ORDER.** That flag is `cents(goods + shipping + tax) > cents(paid_amount)`, which
     *     is true for ANY couponed order -- the lines are stored PRE-coupon -- so the completion
     *     was suppressed and the customer's tax never came back. The intent was right: on an
     *     INCLUSIVE-tax order (a guest basket, where `Cart::cart_list_cookie()` records the tax and
     *     does NOT add it to the charge) the tax is already inside the line prices, so *"the
     *     returned goods therefore already give it back, and adding it on top would refund it
     *     twice"*. The SIGNATURE was wrong, because one flag was carrying three facts. The gate is
     *     now {@see howTheTaxWasCharged()}, which asks only that one question, of the order's own
     *     recorded figures. MEASURED on the inclusive fixture (500.00 goods, 20.00 shipping, 20.00
     *     recorded tax, 520.00 charged): a merchant who does not tick the shipping box posts
     *     500.00, and with this ungated the completion would raise it to 520.00 -- refunding the
     *     shipping they chose to keep, under the name of tax, which is the `J1` family of decisions
     *     and not this one. That case is unchanged by `F1`.
     *     THE COST OF THE OLD RULE, WHICH `F1` REMOVES: a part-paid EXCLUSIVE order used to go
     *     uncompleted too, so its refund fell short of the bound by the clamp's own margin. It is
     *     now completed up to the bound, because `min(..., $limit)` is what enforces the bound and
     *     the clamp has already put the bound into `$limit`. Nothing can step over it either way --
     *     `test_no_branch_settles_more_than_the_order_records_as_paid` asserts that over every
     *     shape the bound resolves to.
     *     A WITHHELD COMPLETION IS NO LONGER SILENT. The clamp's own log line
     *     (*"Refund entitlement was bounded by the amount recorded as paid"*) no longer coincides
     *     with a withheld completion, so the withholding says so itself: at `info` for the ordinary
     *     inclusive case and at `warning` for `CHARGE_NOT_DECOMPOSABLE`, which means the order's
     *     own four figures do not add up to its recorded charge in any way this platform can
     *     explain.
     *   * `capped` IS NOT RAISED BY THE COMPLETION. It reports whether the MERCHANT'S OWN figure
     *     was reduced. A merchant who asks for exactly their entitlement and is told "the amount
     *     was reduced" gets GAP-316's confidently wrong sentence about a figure nobody reduced.
     *   * `tax_added` IS REPORTED, because the server moved a money figure and an audit row that
     *     cannot say by how much cannot tell a completion from a merchant who typed the larger
     *     number.
     *
     * ROUNDED TO CENTS, which the ruling asks for in terms ("preserve ... rounding"): the sum of
     * three columns is an IEEE-754 double, so without this a payout can carry a femto-cent tail
     * into a money column -- harmless on MySQL's `decimal`, visible on SQLite, and meaningless to
     * a merchant either way.
     *
     * NOT SCOPED TO AN OFFLINE PAYMENT TYPE. The figure is recorded for an online gateway too, as
     * `Accept` -- approved, not settled -- and when a refund driver is finally written it must pay
     * the amount the customer is owed rather than one short by the tax.
     *
     * @param  mixed $requested   whatever the client posted.
     * @param  array $entitlement the ceiling, exactly as refundEntitlementLimit() returned it.
     * @return array{amount: float, capped: bool, requested: float, limit: float, tax_added: float, tax_basis: float}
     */
    public function settlementAmount($requested, array $entitlement, string $site = __CLASS__): array
    {
        $limit = (float) ($entitlement['limit'] ?? 0.0);

        $capped = $this->cappedRefundAmount($requested, $limit, $site);

        $amount = $capped['amount'];
        $taxAdded = 0.0;

        /* THE SAME PREDICATE THE CEILING'S OWN TAX AND SHIPPING ARMS USE, read rather than
           re-derived: the owner scoped the tax to the whole order coming back, and a second
           derivation of "the whole order came back" is a second thing to drift. */
        $wholeOrder = (bool) ($entitlement['whole_order_returned'] ?? false);
        $tax = (float) ($entitlement['tax'] ?? 0.0);

        /*
         * `F1`: THE TAX IS ONLY ADDED WHEN THE ORDER RECORDS IT AS HAVING BEEN CHARGED ON TOP OF
         * THE LINE PRICES. This read `! $entitlement['paid_ceiling_applied']`, which is a different
         * question and answered it wrongly for every couponed order -- see the docblock.
         *
         * AN ABSENT KEY WITHHOLDS. `settlementAmount()` is public and takes the entitlement as an
         * array, so a caller that does not say how the tax was charged has not established the one
         * fact the completion needs, and the completion is not a default. `refundEntitlementLimit()`
         * always populates it (asserted by
         * `RefundTaxEntitlementTest::test_every_entitlement_says_how_the_tax_was_charged`).
         */
        $chargeShape = (string) ($entitlement['charge_shape'] ?? '');

        /*
         * `J49-A`: THE TAX-EXCLUSIVE BASIS THE SHARE IS COMPUTED AGAINST, read from the
         * entitlement for the same reason `$chargeShape` is -- one derivation, in the one place
         * that has the order's own figures. AN ABSENT OR NON-POSITIVE KEY WITHHOLDS THE
         * COMPLETION: a caller that has not established what the tax was charged on has not
         * established the one fact the share needs, and a share of an unknown base is a guess.
         * {@see refundEntitlementLimit()} always populates it.
         */
        $taxableBase = (float) ($entitlement['taxable_base'] ?? 0.0);

        /*
         * `GAP-398` / `J49-A` -- THE OWNER RULED ON 2026-12-03. THE TAX IS NOW A **SHARE OF THE
         * PAYOUT**, NOT THE ORDER'S WHOLE RECORDED TAX.
         * ========================================================================================
         *
         * WHAT THIS USED TO DO, kept because the correction is only legible against it. The gate
         * was `$amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === CHARGE_TAX_ON_TOP`.
         * `$wholeOrder` is a fact about the GOODS -- every line and every unit came back -- and
         * nothing in it required the PAYOUT to be a full refund, so ANY positive amount received
         * the whole tax. MEASURED on goods 500 / shipping 20 / tax 20 / `final_price` 540, `Paid`:
         *
         *     posted   settled   tax_added         settled NOW   tax_added NOW
         *     0.01      20.01      20.00                 0.01            0.00
         *     1.00      21.00      20.00                 1.04            0.04   <- the named case
         *     100.00   120.00      20.00               104.00            4.00
         *     250.00   270.00      20.00               260.00           10.00
         *     500.00   520.00      20.00               520.00           20.00   <- UNCHANGED
         *     520.00   540.00      20.00               540.00           20.00   <- UNCHANGED
         *
         * THE RULING: *"A whole-order physical return does not automatically authorize a full
         * monetary refund or return of the entire recorded tax... For partial monetary refunds, do
         * not automatically add the order's entire recorded tax. Calculate the applicable tax
         * adjustment from the eligible refunded components and approved tax treatment... The
         * regression case where a requested 1.00 payout becomes 21.00 solely because all goods
         * were returned must be corrected. Preserve all valid full-refund cases."*
         *
         * ------------------------------------------------------------------------------------------
         * WHY PRO RATA AND **NOT** THE COMPARISON THE REVIEW SUGGESTED
         * ------------------------------------------------------------------------------------------
         *
         * The third independent financial review proposed `cents($amount) >= cents($goods +
         * $shipping)` as a full-refund gate. The owner refused it in the same message: *"Do not
         * blindly introduce an unconditional goods-plus-shipping comparison where approved
         * shipping deductions, discounts or inclusive taxes make that comparison incorrect"* --
         * and `S21.4` already said *"shipping must not become newly taxable through this repair."*
         *
         * A SHARE NEEDS NO SUCH COMPARISON, and that is the whole argument for it:
         *
         *   - **A full refund still carries the whole tax, arithmetically.** At `$amount ===
         *     $taxableBase` the share is `$taxableBase * $tax / $taxableBase`, which is `$tax`
         *     exactly. No second gate exists to disagree with the payout.
         *   - **The shipping-ticked figure is preserved by the `min($tax, ...)` cap.** A posted
         *     520.00 on a 500.00 base would pro-rate to 20.80; the cap holds it at the 20.00
         *     actually recorded, so the customer never receives tax that was never charged.
         *   - **Cumulative refunds can neither duplicate the tax nor fall short of it.** Bases
         *     that sum to the taxable base give shares that sum to `$tax`: `b1*r + b2*r =
         *     (b1+b2)*r`. Where a later refund would still reach past it, the UNCHANGED ceiling
         *     below stops it, and `$limit` has the refunds already **settled** taken off --
         *     `returnedAmountOf()` counts `STATUS_SETTLED` rows only, so an approved-but-unsettled
         *     row reduces nothing, which is the correct reading of *"prior settlement records"*
         *     and is stated here because *"already refunded"* reads wider than it is.
         *   - **Discounts are in the base, not bolted on.** `$taxableBase` is
         *     `order_total - shipping_recorded - tax`, which is `goods - coupon` under the very
         *     identity that established `CHARGE_TAX_ON_TOP`. A couponed order therefore pro-rates
         *     against what the tax was really charged on -- **UP TO THE POINT WHERE THE COUPON
         *     EATS THE BASIS, WHICH IS `F1` AND IS WHY THE CONDITION BELOW IS NOT `> 0`.**
         *
         * `F1` -- THE IMPLIED RATE IS SANITY-CHECKED, AND WITHOUT IT THE RULING'S OWN NAMED
         * REGRESSION CAME BACK THROUGH THE COUPON ARM.
         * -----------------------------------------------------------------------------------------
         * `goods - coupon` goes to zero as a coupon approaches the goods value while the recorded
         * tax stays put, so the share -- a RATIO -- explodes. MEASURED on goods 500.00, coupon
         * 499.99, shipping 20.00, tax 20.00, charged 40.01, basis **0.01**: a posted 1.00 pro-rated
         * to `min(20.00, 2000.00)` and settled **21.00**, which is the owner's sentence word for
         * word -- *"The regression case where a requested 1.00 payout becomes 21.00 solely because
         * all goods were returned must be corrected."* Found by the independent financial review of
         * this implementation, not by the implementation.
         *
         * SO THE SHARE IS TAKEN ONLY WHERE THE IMPLIED RATE IS POSSIBLE, `cents(base) >=
         * cents(tax)` -- a tax no larger than the amount it was charged on. Above that the tax is
         * WITHHELD and says so (the `rateImpossible` arm below). A SECOND BASIS WAS THE OTHER
         * CANDIDATE AND IS REFUSED: the stored figures cannot say whether the tax was computed
         * before or after the coupon, because the identity constrains only the SUM, so choosing
         * the undiscounted goods would be the guess *"do not invent statutory tax obligations"*
         * forbids. Withholding is the arm the ruling already names -- *"Prevent cumulative refunds
         * exceeding the legitimate entitlement."*
         *
         * 100% IS A POLICY FLOOR, NOT ARITHMETIC. No tax regime charges more tax than its own
         * basis; every real rate (5-27%) and this file's own 50% cap case are far below it. A
         * genuine regime above it would be an owner decision, and the threshold is written as one
         * comparison so that decision is a one-line change rather than a re-derivation.
         *   - **Inclusive-tax orders never reach here.** `CHARGE_TAX_INSIDE_THE_LINES` falls to
         *     the withholding branch, where it already belonged.
         *
         * THE CEILING, THE BOUND, THE CURRENCY AND PRIOR SETTLEMENTS ARE UNTOUCHED, which is the
         * ruling's *"Preserve the original captured payment, currency, refund ceiling and prior
         * settlement records."* NO HISTORICAL ROW IS REWRITTEN: this changes what a NEW settlement
         * computes, per *"No retrospective financial adjustment is authorized."*
         *
         * Pinned in both directions by `RefundSettlementCarriesTheTaxTest::
         * test_a_partial_payout_on_a_whole_order_return_receives_only_its_own_share_of_the_tax`,
         * which carries the table above, by its premise test on the taxable base, and -- for `F1`
         * and its two controls, including the row that sits exactly ON the 100% threshold --
         * `RefundSettlementCarriesTheTaxTest::
         * test_a_coupon_that_nearly_cancels_the_goods_withholds_the_tax_instead_of_multiplying_it`.
         */
        if ($amount > 0 && $wholeOrder && $tax > 0 && $chargeShape === self::CHARGE_TAX_ON_TOP
            && $this->cents($taxableBase) >= $this->cents($tax)) {
            /* The share of the recorded tax that belongs to THIS payout, capped at the tax the
               order actually recorded so a payout covering untaxed shipping cannot invent any. */
            $applicable = min($tax, round($amount * $tax / $taxableBase, 2));

            $completed = min($amount + $applicable, $limit);
            $taxAdded = max(0.0, $completed - $amount);
            $amount = $completed;

            if ($taxAdded > 0) {
                Log::info('Refund amount completed with this payout\'s share of the tax the customer paid', [
                    'site' => $site,
                    'requested' => (string) $capped['amount'],
                    'tax_basis' => (string) $taxableBase,
                    'tax_recorded' => (string) $tax,
                    'tax_added' => (string) $taxAdded,
                    'amount' => (string) $amount,
                    'tax_source' => (string) ($entitlement['tax_source'] ?? ''),
                    'reason' => 'Owner rulings J39-a (2026-11-30) and J49-A (2026-12-03): a full '
                        . 'refund must include the applicable tax actually paid, server-side '
                        . 'rather than relying on a client to send it -- and a PARTIAL payout '
                        . 'receives only the share of that tax which its own tax-exclusive basis '
                        . 'carries, never the order\'s entire recorded tax.',
                ]);
            }
        } elseif ($amount > 0 && $wholeOrder && $tax > 0) {
            /*
             * `F1`: A WITHHELD COMPLETION NOW SAYS SO ITSELF.
             *
             * Under the old gate a withheld completion always coincided with the clamp's own log
             * line, and the docblock relied on that rather than logging. It no longer does: a
             * couponed order is clamped AND completed, while an inclusive order may be neither. So
             * the withholding is recorded where it happens.
             *
             * THREE LEVELS, because the three causes are not equally normal.
             * `CHARGE_TAX_INSIDE_THE_LINES` is ordinary operation on an inclusive-pricing store.
             * `CHARGE_NOT_DECOMPOSABLE` means the order's own goods, shipping, tax and coupon do
             * not add up to its recorded charge in either way this platform knows how to charge
             * tax -- the reachable cause is a prior settled refund having written `final_price`
             * down -- and a money column that does not reconcile with its own components is worth
             * a `warning` even when the conservative answer is taken.
             *
             * `J49-A` ADDS THE THIRD, AND IT WOULD OTHERWISE HAVE LIED. A tax-on-top order whose
             * `taxable_base` is absent or non-positive now withholds too, and the inclusive
             * sentence -- *"the order records the tax inside its line prices"* -- is FALSE of it.
             * A zero base under `CHARGE_TAX_ON_TOP` means the recorded total does not exceed its
             * own shipping and tax, which is the same class of unreconciled money column as a
             * non-decomposable charge, so it warns.
             *
             * `F1` ADDS THE FOURTH AND IT IS A DIFFERENT FACT, WHICH IS WHY IT IS NOT FOLDED
             * INTO THE THIRD. A basis of 0.01 against a recorded tax of 20.00 is not "no basis"
             * -- the basis is there and the order decomposes; what is impossible is the RATE. A
             * reader chasing a withheld payout needs to know which, because the remedies differ:
             * a non-positive basis points at the recorded total, an impossible rate points at the
             * coupon or at how the tax was computed against it. Both warn, separately.
             */
            $onTop = $chargeShape === self::CHARGE_TAX_ON_TOP;
            $noBasis = $onTop && $this->cents($taxableBase) <= 0;
            $rateImpossible = $onTop && ! $noBasis && $this->cents($taxableBase) < $this->cents($tax);
            $notDecomposable = $chargeShape === self::CHARGE_NOT_DECOMPOSABLE;

            $withheld = [
                'site' => $site,
                'amount' => (string) $amount,
                'tax_withheld' => (string) $tax,
                'charge_shape' => $chargeShape,
                'tax_basis' => (string) $taxableBase,
                'order_total' => (string) ($entitlement['order_total'] ?? ''),
                'goods' => (string) ($entitlement['goods'] ?? ''),
                'shipping' => (string) ($entitlement['shipping'] ?? ''),
                'reason' => 'The recorded tax is not added on top of the returned goods unless the '
                    . 'order records it as having been charged on top of its line prices AND the '
                    . 'tax-exclusive basis that tax was charged on is known. An inclusive-tax '
                    . 'order already gives the tax back with the goods; a charge that does not '
                    . 'decompose into its own components cannot be topped up from them without '
                    . 'guessing; and a share of an unknown basis is a guess too.',
            ];

            if ($noBasis) {
                Log::warning('Refund tax withheld: the order records tax on top of its lines but no tax-exclusive basis can be derived', $withheld);
            } elseif ($rateImpossible) {
                Log::warning('Refund tax withheld: the order records more tax than the basis it could have been charged on', $withheld);
            } elseif ($notDecomposable) {
                Log::warning('Refund tax withheld: the order charge does not decompose into its own components', $withheld);
            } else {
                Log::info('Refund tax not added: the order records the tax inside its line prices', $withheld);
            }
        }

        return [
            'amount' => round($amount, 2),
            'capped' => $capped['capped'],
            'requested' => $capped['requested'],
            'limit' => $limit,
            'tax_added' => round($taxAdded, 2),
            /* `J49-A`: *"Distinguish the requested payout from the tax-exclusive refund basis."*
               `requested` above is the payout; this is the basis its tax share was computed
               against. Reported so the figure is reconstructible from the durable record rather
               than only from a log line the observability census cannot see (`F12`). */
            'tax_basis' => round($taxableBase, 2),
        ];
    }

    /**
     * The amount that may be recorded, capped at what the order was for.
     *
     * The request value is never trusted: `RefundAmonut()` takes it raw and
     * compares it against nothing, so a refund larger than the order could be
     * stored. Negative and non-numeric values collapse to 0 rather than
     * becoming a charge.
     *
     * @param  mixed $requested  The amount asked for.
     * @param  mixed $orderTotal The order's final_price.
     * @return array{amount: float, capped: bool, requested: float, limit: float}
     */
    public function cappedRefundAmount($requested, $orderTotal, string $site = __CLASS__): array
    {
        $requestedAmount = $this->toAmount($requested);
        $limit = $this->toAmount($orderTotal);

        $amount = $requestedAmount;
        $capped = false;

        if ($amount > $limit) {
            $amount = $limit;
            $capped = true;

            Log::error('Refund amount exceeded the order total and was capped', [
                'site' => $site,
                'requested' => (string) $requestedAmount,
                'order_total' => (string) $limit,
            ]);
        }

        return [
            'amount' => $amount,
            'capped' => $capped,
            'requested' => $requestedAmount,
            'limit' => $limit,
        ];
    }

    /**
     * Coerce to a non-negative amount; anything unusable becomes 0.
     *
     * The controller normalises with `preg_replace('/[^0-9.]/', '', ...)`,
     * which STRIPS A MINUS SIGN: '-500' becomes '500', so a request for a
     * negative amount is silently reinterpreted as a positive refund of the
     * same size. This deliberately does NOT reproduce that. A signed request is
     * ambiguous about what the caller meant, and the safe reading of an
     * ambiguous money instruction is zero, so a sign anywhere in the string
     * yields 0 and says so.
     *
     * This is the one place this service diverges from the controller's own
     * arithmetic, and it diverges in the refusing direction.
     */
    private function toAmount($value): float
    {
        if (is_string($value)) {
            if (str_contains($value, '-')) {
                Log::error('Refund amount request carried a sign and was refused', [
                    'note' => 'The controller regex strips a minus sign, which would turn a '
                        . 'negative request into a positive refund of the same size.',
                ]);

                return 0.0;
            }

            // Otherwise the controller's own normalisation, so the cap is
            // applied to the same number the controller would have stored.
            $value = preg_replace('/[^0-9.]/', '', $value);
        }

        if (!is_numeric($value)) {
            return 0.0;
        }

        $amount = (float) $value;

        return $amount > 0 ? $amount : 0.0;
    }

    /**
     * EXACTLY what each gateway would need before a refund could move money.
     *
     * Recorded, not guessed. No endpoint path, no parameter name and no
     * credential below is invented: each entry names the gateway's own
     * integration document as the source, because that is where the answer
     * genuinely is, and the gateways were not and must not be contacted to find
     * out. An item marked `in_repo` already exists in this codebase and is
     * named by config key, never by value.
     *
     * This is the owner gate for the refund limb, in machine-readable form so a
     * later driver can be checked against it rather than against prose.
     *
     * @return array<string, array<string, mixed>>
     */
    public function gatewayRequirements(): array
    {
        return [
            'paymera' => [
                'status' => 'blocked_on_owner',
                'needs' => [
                    'refund endpoint URL (no refund endpoint appears anywhere in this repo)',
                    'request field names for the original payment reference and the amount',
                    'the amount unit — the capture path sends the total through '
                        . "str_replace([' ', ',', '.'], ''), so 1250.50 goes out as 125050 "
                        . 'while 1250 goes out as 1250; the refund unit is unresolved for the '
                        . 'same reason',
                    'an authenticated credential',
                ],
                'in_repo' => [
                    'config key services.paymera.username (read by '
                        . 'PaymentController::pollPaymentStatus; NOT currently defined anywhere '
                        . 'under config/)',
                ],
                'source' => "Paymera's own integration document",
                'note' => 'The only gateway with any server-to-server call in this platform, '
                    . 'and even that one is a status poll, not a refund.',
            ],
            /*
             * `I6`, 2026-12-02 -- THE DEPENDENCY THAT APPLIES TO **EVERY** GATEWAY AND THAT NO
             * PER-GATEWAY ROW COULD STATE, because it is a property of this platform rather than
             * of any provider.
             */
            'original_captured_payment' => [
                /* WAS `blocked_on_owner` AND IS NO LONGER WHOLLY BLOCKED: two rails are built,
                   neither of which needed an owner answer, because the identifier was already in
                   this server's hands in both cases. What is still the owner's is `J261` -- which
                   gateways are contractually in use -- and that is what the remaining `needs` ask
                   for. Stating it as `blocked_on_owner` after two drivers landed would have told a
                   reader the rail cannot be worked on, which is the claim this whole row got
                   wrong once already. */
                'status' => 'partly_built_rest_blocked_on_owner',
                'applies_to' => 'every online payment type',
                'measured' => 'A refund names its capture in the PROVIDER\'s own identifier. '
                    . '`GuardsGatewayReturn::gatewayTransactionIdentity()` is the single producer '
                    . 'of `order_gateway_references.reference`, and it reads a provider reference '
                    . 'for exactly three labels: khalti (payload.token), cinetpay (cpm_trans_id) '
                    . 'and storefront-return (tap_id, supplied only by the Tap and benefit rails). '
                    . 'Every other label takes its `return $absent` branch and records '
                    . '`checkout:<nonce>` -- this server\'s own nonce, which names no payment at '
                    . 'any provider. `orders` carries no gateway reference of any kind either '
                    . '(measured in the order_gateway_references migration).',
                'consequence' => 'Ten gateways have their refund contract here (the provider\'s '
                    . 'own SDK is an installed composer dependency: stripe, mollie, braintree, '
                    . 'midtrans, xendit, iyzipay, authorizenet, yookassa, paypal, coingate). SEVEN '
                    . 'of them now also record the provider\'s own capture identifier and have a '
                    . 'driver -- stripe, braintree, mollie, xendit and authorizenet (P04-P6-05, '
                    . '2026-12-06), midtrans (2026-12-12) and iyzipay (2026-12-13) -- and '
                    . 'not one needed anything asked of a provider: each was already handed the '
                    . 'identifier and dropped it, mollie and xendit having gone one further and '
                    . 'PERSISTED it on a path nothing read, and midtrans refunding by the order id '
                    . 'this server mints and sends at initiation. XENDIT IS ALSO THE ONE RAIL OF THE FOUR '
                    . 'THAT CAN NEVER REPORT A SETTLEMENT: the installed Xendit\'s Refund model '
                    . 'declares no status (only its webhook model does) and routes/ has no Xendit '
                    . 'refund webhook, so every accepted refund there is PENDING by measurement '
                    . 'rather than by caution. THE REMAINDER WAS RE-MEASURED THE SAME DAY AND THE '
                    . 'SINGLE CAUSE WAS WRONG ABOUT FOUR OF THE SIX. ONE still has its reference '
                    . 'reachable in this server\'s own hands and merely dropped -- midtrans, which '
                    . 'accepts the order id this server mints -- so it carries '
                    . 'RefundDriverRegistry::REFERENCE_REACHABLE_BUT_UNRECORDED, a cause with no '
                    . 'provider dependency at all; Xendit and AuthorizeNet were the other two and '
                    . 'both left that cause when their rails were built. AUTHORIZENET IS THE ONE '
                    . 'RAIL OF THE FIVE WITH NO PROVIDER IDEMPOTENCY AND NO REFUNDED-SO-FAR TOTAL: '
                    . 'createTransaction takes no idempotency argument (the schema\'s '
                    . 'duplicateWindow setting is named but its semantics are not established '
                    . 'here), TransactionDetailsType reports no refunded figure, and '
                    . 'TransactionSummaryType carries no refTransId to tie a refund to its '
                    . 'capture -- so the guard against a second payout there is this platform\'s '
                    . 'own entitlement cap, and a refund made by hand in the merchant interface is '
                    . 'invisible to it. THE SINGLE CAUSE "reachable but unrecorded" NOW NAMES NO '
                    . 'GATEWAY: AuthorizeNet, Xendit and midtrans all carried it in turn and all '
                    . 'left it when their rails were built (midtrans 2026-12-12, accepting the '
                    . 'order id this server mints), each a reading task with no provider dependency. '
                    . 'ONE was wrong on both axes: '
                    . 'coingate has NO refund method anywhere in its installed SDK, so the contract '
                    . 'is not here either, and it takes the default cause. THE ORIGINAL CAUSE NOW NAMES NO '
                    . 'GATEWAY AT ALL: iyzipay left it on 2026-12-13 as the SEVENTH rail, and its '
                    . 'departure is a seventh distinct shape -- the reference WAS reachable at '
                    . 'initiation (the checkout-form token, which processIyziPay() drops in favour '
                    . 'of getpaymentPageUrl) but it is the wrong KIND: iyzico refunds a '
                    . 'paymentTransactionId, which exists only inside the payment, so that rail '
                    . 'keeps the token and spends one CheckoutForm retrieve resolving it. IYZIPAY '
                    . 'IS ALSO THE SECOND RAIL WITH NEITHER PROVIDER IDEMPOTENCY NOR A '
                    . 'REFUNDED-SO-FAR TOTAL, measured as an absence: CreateRefundRequest declares '
                    . 'no replay key, and a search of the whole installed library for any '
                    . 'refunded-amount field returns nothing, so it takes AuthorizeNet\'s answer -- '
                    . 'the provider ceiling is the capture\'s own paid figure and the guard against '
                    . 'a second payout is this platform\'s entitlement cap, leaving a refund made '
                    . 'by hand in the iyzico panel invisible to it. IT ALSO CANNOT REPORT A '
                    . 'SETTLEMENT, for a reason unlike Xendit\'s: the installed library carries no '
                    . 'refund-status field at all, only the API-CALL status that every call in it '
                    . 'shares, so an accepted refund is PENDING by measurement. ONE gateway '
                    . 'is withdrawn by owner decision and must not be given a rail at all: '
                    . 'yookassa (App\\Payments\\RetiredGateways, with payhere). '
                    . 'PAYPAL WAS MEASURED ON 2026-12-13 AND IS THE ONE GATEWAY WHOSE ANSWER MADE '
                    . 'ITS POSITION WORSE: the three-shape question presupposes a capture, and the '
                    . 'storefront leg takes none. processPayPal() calls createOrder with '
                    . 'intent CAPTURE and returns the approve link; the SDK call that takes the '
                    /*
                     * THE CALL IS NAMED WITHOUT ITS PARENS ON THE NEXT LINE, AND THAT IS NOT STYLE.
                     * `GatewayRefundRailTest` counts the CALL form in `app/` as the tripwire for a
                     * storefront capture appearing, and A PHP STRING IS NOT A COMMENT -- spelling
                     * it with parens here put THIS file into that census and turned the required
                     * run red on the first try. CLAUDE.md's comment-census hazard, arriving through
                     * a string literal rather than a docblock.
                     */
                    . 'money (capturePaymentOrder, named without its parens so this sentence does '
                    . 'not enter the census that counts its call sites) occurs '
                    . 'ONCE in the whole of app/, on the SaaS plan path '
                    . '(PaypalPaymentController::planGetPaymentStatus), and the only paypal routes '
                    . 'in routes/ are that controller\'s two plan routes. The installed '
                    . 'srmklive/paypal refund contract is refundCapturedPayment(capture_id) and '
                    . 'refundCapturedPaymentInFull(capture_id), both keyed on a CAPTURE id that '
                    . 'only the capture call mints -- so remembering PayPal\'s order id would '
                    . 'record an identifier its own refund contract cannot accept. It therefore '
                    . 'takes RefundDriverRegistry::NO_CAPTURE_IS_TAKEN, a seventh cause, and the '
                    . 'consequence is larger than refunds: an approved-and-uncaptured PayPal order '
                    . 'is one the shopper was NEVER CHARGED for, written Pending by the owner\'s '
                    . 'approved no-unverified-Paid default, which is why it has been invisible. '
                    . 'GAP-483 carries it; adding the capture call changes what a shopper is '
                    . 'charged and is the owner\'s, not engineering\'s. SO THE BUILDABLE '
                    . 'REMAINDER IS NOW ZERO: every gateway whose refund contract is installed '
                    . 'here either has a rail, has no capture to refund (paypal), has no refund '
                    . 'method in its own SDK (coingate), or is retired by the owner (yookassa). '
                    . 'What is left on this row is not engineering: J261 (which gateways are '
                    . 'contractually in use), the per-rail residuals named above, and the '
                    . 'mandatory independent financial review. The three rails '
                    . 'that record a reference without a contract '
                    . '(khalti, cinetpay, Tap/benefit) are unchanged.',
                'corrected_2026_12_06' => 'This row said "The intersection is EMPTY, so a driver '
                    . 'written today would have nothing to pass as the original captured payment" '
                    . 'and that `RefundDriverRegistry` "exists, is empty, and carries the matrix". '
                    . 'Both are now false. The measurement behind them was also taken on each '
                    . 'gateway\'s INITIATION leg only, which is the wrong leg for any rail whose '
                    . 'capture is made on the return: braintree mints a browser client token at '
                    . 'initiation and takes the money on the return, where the platform held the '
                    . 'transaction id and discarded it. A THIRD shape then appeared with mollie: '
                    . 'its payment id was being PERSISTED at initiation all along -- PaymentService'
                    . '::processMollie() has always ended session()->put(mollie_payment_id) -- and '
                    . 'simply had no reader on the storefront return leg, so the cause read true as '
                    . 'a statement about order_gateway_references while the identifier sat in the '
                    . 'session. An identifier written and never read is indistinguishable from one '
                    . 'never minted, from inside that table. The gateways that remain have been '
                    . 're-measured on NEITHER their return legs nor for that third shape.',
                /*
                 * NAMED WITHOUT ITS PARENS BELOW, FOR THE REASON THE COMMENT ABOVE GIVES: a PHP
                 * STRING IS NOT A COMMENT, and `GatewayRefundRailTest` counts the CALL form across
                 * `app/` as its tripwire for a capture appearing outside the sandbox gate. Spelling
                 * it with parens here would put this file into that census and turn the required
                 * run red -- which it already did once, on 2026-12-13.
                 */
                'corrected_2026_12_14' => 'This row said the SDK call that takes the money occurs '
                    . 'ONCE in the whole of app/, on the SaaS plan path, and that adding the '
                    . 'capture call "is the owner\'s, not engineering\'s". The owner has since '
                    . 'ruled: "Complete PayPal capture safely in sandbox; keep unverified '
                    . 'production payment functionality disabled." So the storefront leg NOW '
                    . 'CAPTURES -- capturePaymentOrder, without parens, occurs TWICE in app/, the '
                    . 'second site being PaymentController::capturePaypalOrder(), reached from '
                    . 'getProductStatus()\'s paypal arm ONLY when the store\'s own paypal_mode '
                    . 'setting is sandbox; every other configuration, an absent setting included, '
                    . 'is refused naming PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX. The '
                    . 'shopper-was-never-charged half of GAP-483 is therefore closed for sandbox '
                    . 'and deliberately still open for production. THIS GATEWAY\'S REFUND CAUSE IS '
                    . 'UNCHANGED, which is the inference to get right: a merchant taking real money '
                    . 'is in live, where no capture is taken at all, and in sandbox the capture id '
                    . 'is logged rather than persisted, so neither refund call above has anything '
                    . 'to be keyed on. Re-causing paypal needs the capture id PERSISTED, not '
                    . 'merely taken, and that belongs with the rail it unblocks.',
                'needs' => [
                    'TAKEN 2026-12-06 for all six, and it corrected four of them -- see '
                        . 'consequence. PAYPAL WAS TAKEN 2026-12-13 and answered with a FOURTH '
                        . 'shape the question did not anticipate: there is no capture at all on '
                        . 'the storefront leg, so every shape of "where is the reference" is '
                        . 'vacuous for it (GAP-483, and NOT engineering\'s to close). IYZIPAY WAS '
                        . 'TAKEN THE SAME DAY and answered with a FIFTH: the reference IS in this '
                        . 'server\'s hands at initiation and is the wrong KIND, which is why that '
                        . 'rail keeps the checkout-form token and resolves it at refund time. '
                        . 'NOTHING IS LEFT UNMEASURED ON THIS AXIS -- the entry is kept as the '
                        . 'record of what the question was and of the two answers it did not '
                        . 'anticipate, because a question with no remaining subjects is still the '
                        . 'evidence that the ones it had were answered',
                    'for AuthorizeNet, Xendit and midtrans: nothing to measure and nothing to ask '
                        . 'a provider -- each needs its reference recorded at the point it is '
                        . 'already in hand, then a driver over an injected API interface. '
                        . 'AuthorizeNet needs no session handoff at all, its capture and its order '
                        . 'write being in one method; what is NOT established for it is whether '
                        . 'Authorize.Net accepts a linked refund without the card\'s last four '
                        . 'digits, which this platform deliberately does not store '
                        . '(AuthorizeNetPaymnetController sets orders.card_number to the empty '
                        . 'string). That is a provider-contract question, not an engineering one',
                    'which gateways are contractually in use, so the reference field each return '
                        . 'already carries can be read for those rails (J261)',
                ],
                'source' => 'measured in this repository; no provider was contacted',
                'note' => 'This is `I6`\'s "original captured payments" clause as a measurement. '
                    . 'It was a genuine dependency in the ruling\'s own words and it is now '
                    . 'partly discharged: `RefundDriverRegistry` holds the drivers and the matrix, '
                    . 'and `payment_types_with_a_driver` below is the live answer rather than this '
                    . 'prose -- which is why no count of rails is written in this sentence.',
                /*
                 * `GAP-1113`: THE MATRIX IS READ FROM THE REGISTRY RATHER THAN RESTATED HERE.
                 *
                 * The `measured` and `consequence` prose above and `RefundDriverRegistry`'s own
                 * `CONTRACT_WITHOUT_A_CAPTURE_REFERENCE` / `CAPTURE_REFERENCE_WITHOUT_A_CONTRACT`
                 * lists were TWO STATEMENTS OF THE SAME FACTS with nothing checking one against the
                 * other -- the duplicated-figure hazard CLAUDE.md records, on a money surface. The
                 * prose stays (it is the argument, and an owner reads it) and the per-gateway
                 * answers now come from the registry, so a gateway added to one cannot be missing
                 * from the other. `unsupportedMatrix()` and `paymentTypes()` had zero callers
                 * before this; they are what makes the two agree by construction.
                 */
                'per_payment_type' => app(\App\Services\Payments\Refunds\RefundDriverRegistry::class)
                    ->unsupportedMatrix(),
                'payment_types_with_a_driver' => app(\App\Services\Payments\Refunds\RefundDriverRegistry::class)
                    ->paymentTypes(),
            ],
            'all_other_gateways' => [
                'status' => 'blocked_on_owner',
                'applies_to' => 'the remaining payment arms in PaymentService::process()',
                'needs' => [
                    'whether each gateway is contractually in use at all, before any refund '
                        . 'driver is written for it',
                    'per gateway: refund endpoint, request/response field names, amount unit, '
                        . 'idempotency key semantics, and partial-refund support',
                    'what the platform should do when a gateway accepts a refund '
                        . 'asynchronously, since there is no refund webhook route in routes/',
                ],
                'source' => 'each gateway\'s own integration document',
            ],
            'offline' => [
                'status' => 'no_gateway_needed',
                'applies_to' => self::OFFLINE_PAYMENT_TYPES,
                'note' => 'The merchant returns the money by hand, so "Refunded" is already a '
                    . 'true statement and this path is preserved unchanged.',
            ],
        ];
    }
}
