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
     */
    public const BASIS_GOODS = 'returned_goods';
    public const BASIS_GOODS_AND_SHIPPING = 'returned_goods_and_shipping';
    public const BASIS_GOODS_SHIPPING_AND_TAX = 'returned_goods_shipping_and_tax';
    public const BASIS_AMOUNT_PAID = 'amount_actually_paid';
    public const BASIS_ORDER_TOTAL = 'order_total';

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
    public const TAX_SOURCE_RECORDED = 'orders.tax_price';
    public const TAX_WITHHELD_PARTIAL_RETURN = 'partial_return';
    public const TAX_WITHHELD_NOT_RECORDED = 'no_tax_recorded';
    public const TAX_WITHHELD_UNREADABLE = 'recorded_tax_unreadable';
    public const TAX_WITHHELD_NO_RECORDED_TOTAL = 'no_recorded_total_to_bound_it';
    public const TAX_WITHHELD_ORDER_TOTAL_FALLBACK = 'order_total_fallback';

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
     * Hardcoded false, and deliberately a method rather than a constant: it is
     * the single place that becomes a real lookup on the day a refund driver is
     * written, and until then it states the truth plainly instead of leaving
     * callers to assume.
     */
    public function hasGatewayRefundDriver(?string $paymentType): bool
    {
        return false;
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

        if ($this->hasGatewayRefundDriver($type)) {
            // Unreachable today. Left here so that adding a driver does not
            // also require finding this branch.
            return self::STATUS_SETTLED;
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
     * `hasGatewayRefundDriver()` is hardcoded `false`, so **every** online refund lands here, not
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
     * TWO BOUNDS RECORDED RATHER THAN FIXED, because each is a money decision or needs production
     * data:
     *
     *   * AN ORDER WITH NO RECORDED TOTAL GETS NO TAX. `GAP-294` measured that orders really do
     *     carry a NULL `final_price`. There is then nothing to bound the tax by, so it is WITHHELD
     *     and the goods-and-shipping ceiling is left exactly as it was — the null-permissive
     *     direction, for the same reason as the fallback above.
     *   * AN ALREADY-INFLATED `final_price` MAKES THE BOUND LOOSER THAN THE TRUTH. `GAP-261` /
     *     `P4-F082` record that `product_return()` could drive `orders.final_price` UP by a flat
     *     coupon's amount and that repairing such rows needs a production read.
     *     `store_order_financials.customer_total` is an immutable snapshot of the original total and
     *     `min(final_price, customer_total)` would close it; it is deliberately not read here (a
     *     second, GATE F table and a new query on a money path), and the other query-free candidate
     *     — `product_price + delivery + tax − coupon` — was measured to clamp a legitimate
     *     2,500,000.56 ceiling down to 520.07 on the MySQL harness's own §C fixture, i.e. it
     *     refuses real refunds when `product_price` is stale. Refusing a legitimate refund is the
     *     failure direction the null-permissive posture exists to avoid.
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
     * @return array{limit: float, basis: string, goods: float, shipping: float, tax: float, order_total: float, whole_order_returned: bool, tax_source: string, paid_ceiling_applied: bool}
     */
    public function refundEntitlementLimit($order, string $site = __CLASS__): array
    {
        $orderTotal = $this->toAmount($order->final_price ?? null);

        $fallback = [
            'limit' => $orderTotal,
            'basis' => self::BASIS_ORDER_TOTAL,
            'goods' => 0.0,
            'shipping' => 0.0,
            'tax' => 0.0,
            'order_total' => $orderTotal,
            'whole_order_returned' => false,
            /* The fallback ceiling IS the order's recorded total, which already contains whatever
               tax was charged, so there is nothing for the tax arm to add to it. */
            'tax_source' => self::TAX_WITHHELD_ORDER_TOTAL_FALLBACK,
            'paid_ceiling_applied' => false,
        ];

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

            if ($refundedQty > 0 || array_key_exists('refunded_value', $line)) {
                $anyCounter = true;
            }

            $returnedUnits += max(0, $refundedQty);
            $goods += max(0.0, $refundedValue);

            /* `null` for an unreadable quantity, and `null` is NOT empty -- see the docblock. */
            $remaining = isset($line['qty']) && is_numeric($line['qty']) ? (float) $line['qty'] : null;

            if ($remaining === null || $remaining > 0) {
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

        $wholeOrderReturned = $everyLineEmpty && $returnedUnits > 0;

        $shipping = $wholeOrderReturned
            ? $this->toAmount($order->delivery_price ?? null)
            : 0.0;

        /* THE SAME PREDICATE AS THE SHIPPING ARM, deliberately reused rather than re-derived: the
           owner scoped both to the whole order coming back, and a second derivation of "the whole
           order came back" is a second thing to drift. */
        [$tax, $taxSource] = $wholeOrderReturned
            ? $this->taxActuallyPaid($order, $orderTotal, $site)
            : [0.0, self::TAX_WITHHELD_PARTIAL_RETURN];

        $limit = $goods + $shipping + $tax;

        $basis = self::BASIS_GOODS;

        if ($wholeOrderReturned) {
            $basis = $tax > 0 ? self::BASIS_GOODS_SHIPPING_AND_TAX : self::BASIS_GOODS_AND_SHIPPING;
        }

        /*
         * "NEVER REFUND MORE THAN THE ELIGIBLE AMOUNT ACTUALLY PAID" -- the ruling's own last
         * sentence, enforced here against the order's OWN recorded total.
         *
         * `$orderTotal > 0` AND NOT `!== null`, for the reason the docblock gives: with no recorded
         * total there is nothing to bound by, and clamping to 0.00 would make such a refund
         * unpayable and hand the merchant GAP-316's confidently wrong sentence. The tax arm is
         * withheld for that case instead, inside `taxActuallyPaid()`.
         *
         * THE COMPONENTS ARE REPORTED AS COMPUTED. The clamp changes `limit` and `basis` and says
         * so through `paid_ceiling_applied`; it does NOT rewrite `goods`, `shipping` or `tax`,
         * because a clamp that edits its own inputs cannot be told from a different computation.
         */
        $paidCeilingApplied = false;

        if ($orderTotal > 0 && $limit > $orderTotal) {
            Log::warning('Refund entitlement was bounded by the total recorded for the order', [
                'site' => $site,
                'order_id' => $order->id ?? null,
                'computed_ceiling' => (string) $limit,
                'order_total' => (string) $orderTotal,
                'goods' => (string) $goods,
                'shipping' => (string) $shipping,
                'tax' => (string) $tax,
                'reason' => 'The returned goods, the shipping charged and the recorded tax add to '
                    . 'more than the order records the customer as having been charged. The known '
                    . 'causes are inclusive tax pricing on a GUEST order (Cart::cart_list_cookie '
                    . 'records the tax and does not add it to the charge; the signed-in cart does '
                    . 'add it), an un-prorated coupon, and a total a prior return wrote down.',
            ]);

            $limit = $orderTotal;
            $basis = self::BASIS_AMOUNT_PAID;
            $paidCeilingApplied = true;
        }

        return [
            'limit' => $limit,
            'basis' => $basis,
            'goods' => $goods,
            'shipping' => $shipping,
            'tax' => $tax,
            'order_total' => $orderTotal,
            'whole_order_returned' => $wholeOrderReturned,
            'tax_source' => $taxSource,
            'paid_ceiling_applied' => $paidCeilingApplied,
        ];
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
     * AN ENGINE DIFFERENCE, stated rather than assumed: production runs MySQL with
     * `'strict' => false`, which COERCES a non-numeric write into the double column, so a sloppy
     * write lands as a number there and this branch is not reached; SQLite's type affinity stores
     * the text and it is. Measured both ways by §H of
     * `tests/Support/Security/bin/verify-refund-entitlement-cap-on-mysql.php`.
     *
     * A NON-POSITIVE RECORDED TAX CONTRIBUTES NOTHING in either direction. A negative one is a
     * data problem upstream, and letting it REDUCE the ceiling would be this method quietly making
     * a money decision about a figure it does not trust.
     *
     * @return array{0: float, 1: string}
     */
    private function taxActuallyPaid($order, float $orderTotal, string $site): array
    {
        $recorded = $order->tax_price ?? null;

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
