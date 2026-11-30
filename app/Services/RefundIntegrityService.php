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
     * The three bases {@see refundEntitlementLimit()} can cap against, named so the caller can
     * tell a merchant WHAT their amount was reduced to rather than guessing.
     *
     * `BASIS_ORDER_TOTAL` is the pre-J39 ceiling and survives only as the null-permissive fallback
     * for an order whose lines record nothing -- see that method's docblock for why that is kept.
     */
    public const BASIS_GOODS = 'returned_goods';
    public const BASIS_GOODS_AND_SHIPPING = 'returned_goods_and_shipping';
    public const BASIS_ORDER_TOTAL = 'order_total';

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
     * WHAT A REFUND MAY BE CAPPED AGAINST — the OWNER'S J39 / `RET-005` RULING, 2026-11-29.
     * =============================================================================================
     *
     * **"Goods plus shipping."** Verbatim. Cap at the value of the returned lines, plus the
     * shipping actually charged **when the whole order comes back**.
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
     * TAX. `orders.tax_price` is a third, order-level column and is neither goods nor shipping, so
     * on a 500.00 + 20.00 delivery + 20.00 tax order a FULL return caps at **520.00** and the
     * 20.00 of tax the customer paid sits outside the ceiling. The ruling says goods plus shipping
     * and names no tax arm; inventing one would be writing a money rule. Asserted, not glossed, by
     * `RefundCapBasisTest::test_a_full_order_return_caps_at_the_goods_plus_the_shipping`.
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
     * @return array{limit: float, basis: string, goods: float, shipping: float, order_total: float, whole_order_returned: bool}
     */
    public function refundEntitlementLimit($order, string $site = __CLASS__): array
    {
        $orderTotal = $this->toAmount($order->final_price ?? null);

        $fallback = [
            'limit' => $orderTotal,
            'basis' => self::BASIS_ORDER_TOTAL,
            'goods' => 0.0,
            'shipping' => 0.0,
            'order_total' => $orderTotal,
            'whole_order_returned' => false,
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

        return [
            'limit' => $goods + $shipping,
            'basis' => $wholeOrderReturned ? self::BASIS_GOODS_AND_SHIPPING : self::BASIS_GOODS,
            'goods' => $goods,
            'shipping' => $shipping,
            'order_total' => $orderTotal,
            'whole_order_returned' => $wholeOrderReturned,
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
