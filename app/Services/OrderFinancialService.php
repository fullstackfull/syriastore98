<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\StoreWallet;
use App\Models\StoreWalletTransaction;
use App\Models\Setting;
use App\Services\OrderEntitlementReversal;
use App\Services\CodSettlementRule;
use App\Services\SettledOrderRule;
use App\Services\StoreWalletProvisioning;
use Illuminate\Support\Facades\DB;

class OrderFinancialService
{
    /**
     * إنشاء السجل المالي للطلب.
     */
    public function createForOrder(Order $order): void
    {
        DB::transaction(function () use ($order) {

            /*
             * P4-F032 -- THIS WAS `firstOrFail()`, AND IT LOST MONEY.
             * =====================================================================================
             *
             * A store whose `store_wallets` row did not exist threw `ModelNotFoundException` from
             * here into `OrderObserver::created()`'s catch. The order committed, no
             * `store_order_financials` row was written at all, and nothing on any path ever
             * revisited it: the merchant's credit for that order was gone permanently. Two store
             * writers created stores in exactly that state -- `RegisteredUserController::store` and
             * `DashboardController::createStoreApi` -- while `StoreController` provisioned one.
             *
             * THE PROVISIONING IS NOT `firstOrCreate`, AND THE REASON IS MEASURED. Laravel's
             * `firstOrCreate()` recovers from a lost race with a PLAIN consistent read, which under
             * REPEATABLE READ is served from the snapshot this transaction took at its first read
             * -- and the read is already behind us by the time any order gets here. Measured on
             * MariaDB 10.11.14/InnoDB: in exactly this shape it RE-THROWS, so the obvious fix would
             * have left the defect in place while looking repaired. `StoreWalletProvisioning` uses
             * a locking re-read instead, which is a current read and does see the winner's row.
             * Evidence: tests/Support/Security/bin/verify-store-wallet-provisioning-on-mysql.php.
             *
             * THE LOCK IS NOT LOST IN THE MOVE. `ensure()` opens with the same
             * `lockForUpdate()->first()` this line used to take, so the balance mutation below is
             * serialised exactly as before.
             *
             * THIS CREDITS NO PAST ORDER. A wallet appearing now does not and must not reach back:
             * the orders that already lost their credit are a separate, approval-gated,
             * read-only reconciliation question.
             */
            $wallet = app(StoreWalletProvisioning::class)->ensure(
                (int) $order->store_id,
                $this->storeCurrencyCode($order)
            );

            /*
             * منع إنشاء السجل مرتين لنفس الطلب
             */
            $exists = DB::table('store_order_financials')
                ->where('order_id', $order->id)
                ->where('store_id', $order->store_id)
                ->exists();

            if ($exists) {
                return;
            }

            /*
             * `P4-F120`, OWNER DECISION 2026-12-06: `orders.coupon_price` IS A LINE-LEVEL
             * COMPONENT, NOT THE APPLIED TOTAL, and this pair must be read together.
             *
             * Measured on a 2 x 100.00 basket at 10% tax with a 10% coupon that really took 22.00
             * off: `product_price` is 190.00 and `coupon_price` is 10.00, because the cart's
             * per-line allocator had already absorbed 10.00 of the discount into the product
             * subtotal and 2.00 into the tax. So `190 - 10 = 180` IS the merchandise net, and the
             * subtraction below is right.
             *
             * IT WOULD BE WRONG IF `coupon_price` EVER BECAME THE APPLIED TOTAL: `190 - 22 = 168`
             * understates merchandise by 12.00 and with it the gross profit on this row. The
             * authoritative applied figure is `order_coupon_details.applied_discount_amount`
             * through `AppliedCouponDiscount::capFor()`; do not swap it in here, because this
             * expression wants the component. Pinned by
             * `CouponedOrderRecordReconcilesTest::test_the_merchandise_net_is_the_pair_and_not_either_column`.
             */
            $productAmount = (float) ($order->product_price ?? 0);
            $discountAmount = (float) ($order->coupon_price ?? 0);
            $taxAmount = (float) ($order->tax_price ?? 0);
            $shippingAmount = (float) ($order->delivery_price ?? 0);
            $customerTotal = (float) ($order->final_price ?? 0);

            /*
             * Snapshot تكلفة المنتجات وقت الطلب
             */
            $productCost = $this->calculateProductCost($order);

            /*
             * الربح من المنتجات فقط حاليًا.
             */
            $grossProfit =
                ($productAmount - $discountAmount) - $productCost;

            $paymentStatus = $this->normalizePaymentStatus(
                $order->payment_status
            );

            /*
             * `J57` -- THE CREATION DOOR IS A THIRD WALLET-CREDIT WRITER AND DID NOT ASK THE RULE.
             * =====================================================================================
             *
             * OWNER RULING `J57`, verbatim: **"COD payment settlement must not be represented as
             * completed without authoritative cash-collection evidence. ... Prevent inappropriate
             * wallet credit and stock restocking for goods still in transit."**
             *
             * {@see \App\Services\CodSettlementRule}'s class docblock listed "three readers, one
             * definition" and named `markFinancialAsPaid()` (whose two callers both inherit it) and
             * the two payment-status doors. **This branch was the fourth credit site and was not on
             * that list**, so the omission was in the file claiming completeness. Found by an
             * independent review grepping `available_balance` rather than by following the
             * documented callers.
             *
             * UNREACHABLE THROUGH ANY SHIPPED DOOR TODAY, AND CHECKED RATHER THAN ASSUMED:
             * `OrderController::store()` and `Api\DashboardController::createOrderViaApi()` both
             * refuse `cod` + `Paid` (`P4-F126`), `PaymentVerificationService::
             * resolveOrderPaymentStatus()` returns Pending unconditionally for COD,
             * `PosController::store()` hard-codes `POS`/`Paid`, and `OrderReplacement` and
             * `Api\ApiController::ordersave` write `Unpaid`. **Every one of those is a door-level
             * validator**, i.e. the control is "one caller deep", twice -- which is the exact shape
             * `J20` had to collapse into {@see SettledOrderRule} and `GAP-257` had to collapse
             * again one guard below. A third creation door (the COD-statement importer named in
             * `DECISION-ID-REGISTER.md` §04-D bullet 8) would inherit nothing.
             *
             * THE ROW IS WRITTEN NOT-`paid` RATHER THAN `paid`, AND THAT IS NOT A WIDER CHANGE
             * THAN THE GUARD -- IT IS WHAT MAKES THE GUARD SAFE. Two measured consequences of
             * leaving it `paid`:
             *
             *   1. `markFinancialAsUnpaid()` and `OrderEntitlementReversal::amountToReverse()` both
             *      fall back to `paid_amount`, so a row reading `paid` with an unfunded
             *      `paid_amount` makes a later reversal DEBIT a credit that was never made. The two
             *      guards in `markFinancialAsPaid()` leave the row alone for exactly this reason
             *      and say so in terms.
             *   2. It would foreclose the credit FOR EVER. `syncFromOrder()` calls
             *      `markFinancialAsPaid()` only when the row is NOT already `paid`, so a merchant
             *      who afterwards records a genuine collection could never be paid for it. Written
             *      not-`paid`, the existing credit path is still REACHABLE -- which is the
             *      self-completing staging `CodSettlementRule` describes for the doors.
             *
             * **AND THE VALUE IS `pending`, NOT `unpaid`. THE FIRST FORM OF THIS GUARD WROTE
             * `unpaid` AND THAT PUT THE ROW IN THE WRONG SUB-METRIC** -- found by an independent
             * review of this change, and the sentence that stood here (*"it keeps the row inside
             * `Support\Metrics\UnpaidOrders`, which is the truthful place for an uncollected
             * parcel"*) was true of the CLASS and false of the FIGURE. That class splits three
             * facts on purpose: `AWAITING_COD_COLLECTION` is `pending` **and** a COD payment type,
             * `GENUINELY_UNPAID` is `unpaid`. So the one row this guard exists to describe was
             * reported as an order nobody intends to pay for -- *"a merchant's receivables are at
             * risk when most of it is cash in a bag"*, which is that class's own docblock naming
             * the collapse it exists to prevent.
             *
             * `pending` IS CONSISTENCY, NOT A NEW VALUE: it is what the SAME order gets when its
             * creator writes the honest status, because a COD checkout records
             * `orders.payment_status` as `Pending` (owner decision `D-06`) and
             * `normalizePaymentStatus()` maps that to `pending`. It satisfies the credit path's
             * only precondition identically -- `markFinancialAsPaid()` returns early on **exactly**
             * `paid` -- and every other reader of this column was read before the change: the
             * terminal guards and `OrderEntitlementReversal` key on `paid`/`cancelled`/`refunded`,
             * `RefundIntegrityService::LEDGER_STATES_THAT_RECORD_A_PAYMENT` is
             * `paid`/`partially_paid`, `Support\Marketing\RecoveryCandidates::UNPAID_STATUSES`
             * holds both spellings, and `Support\Finance\EntitlementStateLabel` labels `pending`
             * *Pending* where it labelled `unpaid` *Not Received*. `CodSettlementWorkflowTest::
             * test_the_withheld_creation_row_is_reported_as_awaiting_collection` measures the
             * bucket in both directions.
             *
             * NOTHING IS REFUSED AT THE DOOR, which is `J20` standing: `orders.payment_status`
             * keeps whatever the caller wrote and no creation request fails. What is withheld is
             * the WALLET CREDIT.
             *
             * -----------------------------------------------------------------------------------
             *  THE DISAGREEMENT THIS LEAVES HAS **THREE** READERS, AND THE THIRD READS IT THE
             *  OTHER WAY ROUND
             * -----------------------------------------------------------------------------------
             * The disclosed consequence is that `orders.payment_status` reads `Paid` while this
             * row reads `pending` with `paid_amount` 0 -- deliberate, and identical to what the
             * `markFinancialAsPaid()` refusal already produces. The two consumers above read that
             * disagreement as *"the assertion is not money"*. **A THIRD READS IT AS
             * *"the assertion IS money and the ledger is merely behind"*,** and it was not named
             * here until an independent review found it:
             * `RefundIntegrityService::amountActuallyPaid()`'s last arm before
             * `BOUND_NOTHING_PAID` asks the ORDER's own status and, when it normalises to `paid`,
             * bounds a refund by `BOUND_ORDER_TOTAL_ORDER_RECORDS_PAYMENT` -- the whole order
             * total -- logging *"That is a recording gap in the writer, not evidence that nothing
             * was collected"*.
             *
             * FOR THE CHAIN THAT ARM WAS WRITTEN FOR (`J20`/`isSettled`: a line returned, the
             * written-down remainder genuinely collected) THAT PREMISE IS TRUE. For this guard it
             * is INVERTED -- the writer refused *because* there is no collection evidence -- so a
             * merchant who asserts `Paid` on an uncollected COD parcel and then settles a refund
             * is told to hand back cash this row says never arrived. No wallet is debited
             * (`OrderEntitlementReversal::reverse()` returns on a row that was not `paid`), so no
             * balance goes negative; what moves is the PAYOUT INSTRUCTION, because for an offline
             * type *"Refunded"* means cash over the counter.
             *
             * **THAT ARM IS DELIBERATELY NOT TOUCHED.** While `cod_collection_events` has no table
             * no COD order can carry evidence at all, so it is the only thing keeping a COD refund
             * payable -- its own docblock records that refusing it *"turned a payable refund into a
             * permanent refusal"*. Today the two premises are indistinguishable BECAUSE there is no
             * mechanism.
             *
             * **GATE F PROMOTION MUST RE-DECIDE IT FOR COD.** The moment the draft is promoted,
             * *"the ledger says it is not paid"* stops meaning *"there was no mechanism"* and
             * starts meaning *"there is no evidence"* -- and the same arm then funds refunds from
             * unevidenced assertions. Recorded in `MASTER-PLAN-GAP-REGISTER.md` (`GAP-1260`) and in
             * `OWNER-DECISION-PACKAGE.md`'s `J271`, which is the entry the owner reads at
             * promotion.
             *
             * THE TWO DOOR VALIDATORS ARE DELIBERATELY NOT TOUCHED. They are `P4-F126`'s and they
             * refuse the request; this withholds the money for the callers that do not go through
             * them.
             */
            $codCreditRefusal = $paymentStatus === 'paid'
                ? CodSettlementRule::refusalForCredit($order)
                : null;

            if ($codCreditRefusal !== null) {
                \Log::warning('Refused to credit a cash-on-delivery order at creation with no authoritative collection evidence.', [
                    'order_id' => (int) $order->id,
                    'store_id' => $order->store_id,
                    'payment_type' => $order->payment_type ?? null,
                    'reason' => $codCreditRefusal,
                    'mechanism_available' => CodSettlementRule::mechanismIsAvailable(),
                ]);

                $paymentStatus = 'pending';
            }

            $paidAmount = $paymentStatus === 'paid'
                ? $customerTotal
                : 0;

            $remainingAmount = max(
                0,
                $customerTotal - $paidAmount
            );

            /*
             * Snapshot عملة الطلب وقت إنشائه.
             */
            $currencyCode = Setting::where(
                    'store_id',
                    $order->store_id
                )
                ->where('name', 'defult_currancy')
                ->value('value')
                ?? $wallet->currency_code
                ?? 'USD';

            $currencySymbol = Setting::where(
                    'store_id',
                    $order->store_id
                )
                ->where('name', 'defult_currancy_symbol')
                ->value('value')
                ?? '$';

            /*
             * إنشاء السجل المالي التاريخي.
             */
            DB::table('store_order_financials')->insert([
                'store_id' => $order->store_id,
                'wallet_id' => $wallet->id,
                'order_id' => $order->id,

                'currency_code' => $currencyCode,
                'currency_symbol' => $currencySymbol,

                'product_amount' => $productAmount,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'shipping_amount' => $shippingAmount,

                'customer_total' => $customerTotal,

                'product_cost' => $productCost,
                'gross_profit' => $grossProfit,

                'payment_status' => $paymentStatus,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,

                'paid_at' => $paymentStatus === 'paid'
                    ? now()
                    : null,

                'created_at' => now(),
                'updated_at' => now(),
            ]);

            /*
             * إذا الطلب مدفوع من البداية:
             * نحرك القيمة فعليًا إلى المحفظة.
             */
            if ($paymentStatus === 'paid') {

                $walletCurrency = $wallet->currency_code
                    ?? $currencyCode;

                /*
                 * إذا لسبب ما عملة الطلب مختلفة
                 * عن عملة المحفظة، نحول قبل الإضافة.
                 */
                $walletAmount = app(
                    StoreCurrencyConversionService::class
                )->convertAmount(
                    $customerTotal,
                    $currencyCode,
                    $walletCurrency,
                    (int) $order->store_id
                );

                $before = (float) $wallet->available_balance;
                $after = $before + $walletAmount;

                $wallet->available_balance = $after;

                $wallet->total_income =
                    (float) $wallet->total_income
                    + $walletAmount;

                $wallet->save();

                /*
                 * حركة Cash فعلية.
                 */
                StoreWalletTransaction::create([
                    'store_id' => $order->store_id,
                    'wallet_id' => $wallet->id,

                    'currency_code' => $walletCurrency,

                    'type' => 'order_paid',
                    'direction' => 'credit',

                    'amount' => $walletAmount,

                    'balance_before' => $before,
                    'balance_after' => $after,

                    'reference_type' => 'order',
                    'reference_id' => $order->id,

                    'description' =>
                        'Payment received for order #' .
                        $order->product_order_id,

                    'status' => 'completed',

                    'created_by' => auth()->id(),
                ]);
            }
        }, 3);
    }


    /**
     * The store's configured currency, or null when it has never set one.
     *
     * Lifted out so it can be read BEFORE the wallet exists. The `$currencyCode` computation
     * further down falls back to `$wallet->currency_code`, which is unavailable at provisioning
     * time by definition -- so a wallet this service opens is denominated in the store's own
     * currency, and the order that opened it needs no conversion. Returning null rather than
     * 'USD' keeps that fallback decision in `StoreWalletProvisioning`, where it is documented.
     */
    private function storeCurrencyCode(Order $order): ?string
    {
        $value = Setting::where('store_id', $order->store_id)
            ->where('name', 'defult_currancy')
            ->value('value');

        return is_string($value) && trim($value) !== '' ? $value : null;
    }


    /**
     * حساب تكلفة المنتجات وقت إنشاء الطلب.
     */
    private function calculateProductCost(Order $order): float
    {
        /*
         * P4-F029 (a) -- THE TILL'S LINES ARE AN OBJECT, NOT A LIST, AND `is_iterable` REFUSED THEM.
         *
         * `PosController::store()` encodes the session cart, which is KEYED BY PRODUCT ID, so that
         * order's `product_json` is a JSON object. `json_decode()` without the associative flag
         * turns it into a `stdClass`, `is_iterable()` is false, and this method returned 0 before
         * reading a single quantity -- so every till sale reported its whole revenue as profit, by
         * a different mechanism from the key mismatch below and one step earlier.
         *
         * `true` makes every line an ARRAY, so the reads below move from `->` to `[...]`. A list
         * still decodes to a list and an object decodes to a map; `foreach` walks both, and the
         * keys are ignored, so the storefront's list shape behaves exactly as before.
         *
         * The cross-tenant exclusion below is untouched by this, and that is asserted rather than
         * assumed: `ManualOrderProductCostTest::test_an_object_shaped_blob_still_refuses_a_foreign_product`
         * drives the object shape against another store's product.
         */
        $items = json_decode($order->product_json, true);

        if (empty($items) || !is_iterable($items)) {
            return 0;
        }

        $totalCost = 0;

        foreach ($items as $item) {

            if (!is_array($item)) {
                continue;
            }

            $productId = $item['product_id'] ?? null;

            /*
             * P4-F029 (b) -- THE WRITER SAYS `quantity` AND THIS READ ONLY `qty`.
             *
             * The three MERCHANT-side order writers key the line quantity as `quantity` and write
             * no `qty` at all: `OrderController::store()`, `Api\DashboardController::createOrderViaApi()`
             * and `PosController::store()` (through the session cart). This read `$item->qty`, so
             * every such line was skipped as zero-quantity, `product_cost` was written as 0, and
             * `gross_profit` became the whole of `product_amount - discount_amount` -- which the
             * merchant's finance screen prints verbatim.
             *
             * THE STOREFRONT WRITER KEYS `qty`, which is why the asymmetry was invisible from the
             * shop and why the one existing positive control
             * (`GateFActivatedSurfacesTest::test_the_stores_own_product_is_still_costed`) is green.
             *
             * A TOLERANCE, NOT A SWAP, and `qty` WINS when a line carries both: it is the
             * established spelling, it is what the storefront writes, and deciding by key order in
             * a JSON blob is how one merchant's figure would differ from another's. Pinned.
             *
             * NO DEFAULT OF 1. A line with neither key, or a zero one, is still skipped by the
             * guard below -- inventing a quantity would manufacture cost out of a malformed line.
             *
             * REPORTING ONLY: the merchant's wallet credit is computed from `customer_total`, not
             * from `product_cost` or `gross_profit`, so nothing about when a payment is received or
             * what a customer is charged moves here.
             */
            $qty = (float) ($item['qty'] ?? $item['quantity'] ?? 0);

            if (!$productId || $qty <= 0) {
                continue;
            }

            /*
             * P1-SEC-44 -- THE PRODUCT MUST BELONG TO THE ORDER'S OWN STORE.
             *
             * This was `Product::find($productId)`, and `Product` is NOT in
             * `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
             * short-circuits and that call added NO predicate for any principal -- not a
             * customer, not a merchant, not the operator. `$productId` comes out of
             * `orders.product_json`, which is caller-influenced: this repository already records
             * that a cart line naming another merchant's product reaches an order (the S19/S32
             * cross-tenant stock drain).
             *
             * So another store's confidential `cost_price` was multiplied by the quantity the
             * ordering store chose and written into THEIR `store_order_financials.product_cost`
             * and `gross_profit`, which their own finance screen displays. Divide by the quantity
             * and you have a competitor's exact unit cost.
             *
             * MEASURED before the fix: store B's product at `cost_price` 77.00, a store A order
             * naming it with qty 2 -> store A's row carried `product_cost = 154`,
             * `gross_profit = 46`.
             *
             * [CORRECTED 2026-11-02, owner Decision 4. THE PARAGRAPH BELOW IS WRONG AND IS KEPT
             * SO THE CORRECTION HAS SOMETHING TO POINT AT.]
             *
             *     > DOUBLY CREATED BY GATE F, which is why nothing saw it. Until 2026-11-02 the
             *     > persistence threw (`store_order_financials` was declared by no migration)
             *     > into `OrderObserver::created()`'s catch, AND `$product->cost_price` was null
             *     > because `products.cost_price` was undeclared too -- `?? 0` made every cost
             *     > zero. Both became real on the same day.
             *
             * THIS REPOSITORY'S OWN MEASURED PRODUCTION DUMP REFUTES BOTH HALVES, and
             * `docs/GATE-F-VERIFIED-SCHEMA.md` says so in a table headed "The three claims the
             * dump refuted": `store_order_financials` holds 92 live P&L rows, "the service does
             * not throw. The subsystem is running, and has been"; and `products.cost_price`
             * "exists, decimal(15,2) NOT NULL DEFAULT 0.00, populated on all 45 products". Three
             * of those 92 rows carry a NON-ZERO `product_cost`, written by the unscoped lookup
             * this comment sits above.
             *
             * SO THE INFERENCE WAS THE ONE CLAUDE.md §1 EXISTS TO STOP -- "The migrations are not
             * the schema ... the restored dump refuted it" -- and it was made anyway, in the
             * comment on the fix for the defect it concerns.
             *
             * WHAT IS TRUE: no test produces a non-zero `product_cost` through this service, which
             * is why the SUITE saw nothing. That is a statement about the suite, and it stands.
             *
             * AND THE HISTORICAL QUESTION IS NOW ANSWERED, against an isolated restore rather than
             * by assumption: NONE of the 92 rows carries a foreign store's product cost. The only
             * cross-store product references in the data (row 37, order 110 -> products 5 and 6,
             * owned by store 3) sit on a row whose `product_cost` is 0.00, because those products
             * carry no cost themselves. The mechanism was present in real data and had no payload.
             * Reproducible: tests/Support/Security/bin/verify-p1sec44-reconciliation-on-mysql.php.
             * That evidence is a point-in-time snapshot, and `DEPLOYED` is NO -- production still
             * runs the unscoped lookup -- so the window is open until this fix ships.
             *
             * A FOREIGN LINE IS EXCLUDED AND LOGGED, not costed at zero. Both answers give a wrong
             * figure, because the ORDER is wrong -- but a zero silently inflates gross profit,
             * while a warning names the order and the product so the real defect is findable.
             */
            $product = Product::withoutGlobalScopes()
                ->where('id', $productId)
                ->where('store_id', $order->store_id)
                ->first();

            if (!$product) {
                \Log::warning('OrderFinancialService: an order line names a product that is not '
                    . 'this order\'s own, so it is excluded from product_cost. The order itself is '
                    . 'the defect -- see P1-SEC-44.', [
                        'order_id' => $order->id,
                        'order_store_id' => $order->store_id,
                        'product_id' => $productId,
                    ]);

                continue;
            }

            $unitCost = (float) ($product->cost_price ?? 0);

            $totalCost += ($unitCost * $qty);
        }

        return round($totalCost, 2);
    }


    /**
     * مزامنة الحالة المالية مع payment_status بالـOrder.
     */
    public function syncFromOrder(Order $order): void
    {
        $financial = DB::table('store_order_financials')
            ->where('order_id', $order->id)
            ->where('store_id', $order->store_id)
            ->first();

        if (!$financial) {
            return;
        }

        /*
         * P4-F124 -- A TERMINAL REVERSAL IS NOT UNDONE BY A LATER SETTLEMENT CHANGE.
         * =========================================================================================
         *
         * Once `OrderEntitlementReversal` has moved this row to `cancelled` or `refunded`, the
         * merchant's entitlement has been reversed and a wallet transaction records it. This method
         * must not then move the row back.
         *
         * WITHOUT THIS GUARD THE RECORD IS ERASED, and it is erased silently. The method ends in an
         * UNCONDITIONAL `update(['payment_status' => $orderStatus])`, so ANY later movement of the
         * ORDER's own payment status -- a merchant correcting it, a late gateway callback arriving
         * after a cancellation, a staff member fixing a typo -- rewrote `cancelled` back to `paid`
         * or `unpaid`. The wallet stayed debited and the ledger stopped saying why. Measured: both
         * directions reproduce, and they are pinned by
         * `CancellationLedgerSemanticsTest::test_a_later_payment_status_change_does_not_erase_the_cancellation`
         * and `::test_a_late_paid_does_not_resurrect_a_cancelled_entitlement`.
         *
         * THE `paid` DIRECTION IS THE DANGEROUS ONE. A late `Paid` on a cancelled order would reach
         * `markFinancialAsPaid()` and CREDIT the merchant a second time for an order that was
         * cancelled and already reversed.
         *
         * This is the owner's principle 2 one layer down: "Cancellation does not erase evidence of a
         * captured payment." The evidence lives on this row, and this is what stops a routine status
         * edit destroying it.
         *
         * IT IS NOT A DEAD END FOR LEGITIMATE CORRECTIONS. A merchant who genuinely needs to move a
         * reversed order's entitlement does it through the finance surface, which acts on the
         * financial record deliberately and with its own authorization -- not as a side effect of
         * editing the customer's payment status.
         */
        if (in_array((string) $financial->payment_status, [
            OrderEntitlementReversal::REASON_CANCELLED,
            OrderEntitlementReversal::REASON_REFUNDED,
        ], true)) {
            return;
        }

        $orderStatus = $this->normalizePaymentStatus(
            $order->payment_status
        );

        /*
         * أصبح Paid.
         */
        if (
            $orderStatus === 'paid' &&
            $financial->payment_status !== 'paid'
        ) {
            $this->markFinancialAsPaid(
                (int) $financial->id
            );

            return;
        }

        /*
         * كان Paid ولم يعد Paid.
         */
        if (
            $orderStatus !== 'paid' &&
            $financial->payment_status === 'paid'
        ) {
            $this->markFinancialAsUnpaid(
                (int) $financial->id
            );

            return;
        }

        /*
         * تحديث الحالة فقط بدون حركة مالية.
         */
        DB::table('store_order_financials')
            ->where('id', $financial->id)
            ->update([
                'payment_status' => $orderStatus,
                'updated_at' => now(),
            ]);
    }


    /**
     * تحويل سجل مالي إلى Paid.
     */
    public function markFinancialAsPaid(
        int $financialId
    ): void {
        DB::transaction(function () use ($financialId) {

            $financial = DB::table(
                'store_order_financials'
            )
                ->where('id', $financialId)
                ->lockForUpdate()
                ->first();

            if (
                !$financial ||
                $financial->payment_status === 'paid'
            ) {
                return;
            }

            /*
             * A REVERSED ENTITLEMENT IS NOT RE-CREDITED. GAP-257, and the guard this one is a copy
             * of lives one caller up.
             * =====================================================================================
             *
             * P4-F124 put exactly this check in {@see self::syncFromOrder()}, whose docblock names
             * the danger: *"A late `Paid` on a cancelled order would reach `markFinancialAsPaid()`
             * and CREDIT the merchant a second time for an order that was cancelled and already
             * reversed."* It was right about the destination and it was placed in the CALLER, and
             * this function has two:
             *
             *     self::syncFromOrder():344                      -- had the check
             *     StoreFinanceController:527                      -- calls this directly
             *
             * so the control was one caller deep and the other caller is the FINANCE SURFACE --
             * the very door `syncFromOrder()`'s docblock nominates as the safe route for a
             * deliberate correction. MEASURED through that real door, with a merchant holding
             * `Edit Finance Payment Status` on a 250.00 cancelled order: wallet 0.00 -> **250.00**,
             * the financial row `cancelled` -> **paid**, and the ledger
             * `[credit:order_paid, debit:order_cancelled, credit:order_paid]` -- TWO credits
             * against ONE debit, money held for goods that were never sold, and nothing left on the
             * row saying the entitlement had ever been reversed. `refunded` behaves identically.
             *
             * IT IS LIVE RATHER THAN LATENT, and the screen renders the control for exactly these
             * rows: `StoreFinanceController:572-577` records that *"the screen's select offers only
             * unpaid/paid, so on a cancelled row NEITHER option carries `selected`"*. That
             * paragraph then reasons -- correctly -- that the `unpaid` direction is a no-op on such
             * a row, because {@see self::markFinancialAsUnpaid()} writes nothing unless the row is
             * exactly `paid`. The `paid` direction is the one nobody checked, and the two were
             * ASYMMETRIC in the dangerous direction.
             *
             * SO THIS IS SYMMETRY, NOT A NEW RULE, and that is the whole argument for taking it
             * here rather than escalating it. `markFinancialAsUnpaid()` already declines on a
             * terminal row and already does so silently, with the door's own audit entry recording
             * the state that RESULTED rather than the one requested (P4-F128). This makes the credit
             * decline the same way, so both directions answer a terminal row identically and the
             * audit trail keeps telling the truth about both. The only behaviour removed is a
             * second credit.
             *
             * NO CAPABILITY IS LOST, AND THAT IS WHY THIS IS TAKEN RATHER THAN ESCALATED. The
             * deliberate route the docblock above describes ALREADY EXISTS and is a different door:
             * `StoreFinanceController::addBalance()` (`:1169`), gated on its own permission
             * `Add Finance Balance`, validating an explicit `amount` and REQUIRING a `description`.
             * That is what "acts on the financial record deliberately and with its own
             * authorization" means. What this guard removes is not that route -- it is a silent,
             * full-`customer_total`, unamounted duplicate of it reached through a `<select>` that
             * renders on terminal rows and whose own handler's comment believed the click was a
             * no-op. A merchant who genuinely must restore a reversed entitlement still can, by
             * naming the figure and the reason.
             *
             * WHAT IT DID **NOT** DECIDE, AND WHAT HAS SINCE BEEN DECIDED. This guard reads only
             * the financial row, so a RETURNED-but-unrefunded order's `Paid` still credited --
             * measured as a RESTORED single credit rather than a double one
             * (`TerminalEntitlementSecondCreditTest`'s returned-order case) -- which is why it was
             * a rule question and not this defect, and GAP-257's two dispositions stayed the
             * owner's.
             *
             * **THE OWNER TOOK THEM BOTH ON 2026-11-29 AS `J20`: "Terminal for credit, pay what it
             * is now worth."** The guard immediately below this one is that ruling, and it asks the
             * ORDER rather than the row. So the sentence above now describes what THIS guard does
             * not cover, not what the method does not cover. The returned-order case is INVERTED
             * accordingly.
             *
             * And the "deliberate correction through the finance surface" that `syncFromOrder()`
             * promises still **does not exist** as a new door: these guards close the accidental
             * route, and the deliberate one is the EXISTING `addBalance()` named above. That is
             * what the ruling means by routing a late payment through the finance surface.
             *
             * `syncFromOrder()`'s OWN GUARD STAYS. It is not redundant: it also stops that method's
             * closing unconditional `update(['payment_status' => $orderStatus])` from overwriting a
             * terminal row with `unpaid` or `pending`, which is a different loss and is not reached
             * through this function at all.
             *
             * `Log::warning` rather than silence ALONE, so a merchant's refused correction is
             * reconstructible: the door's audit row records the resulting state, and this records
             * that a credit was attempted and on which row.
             */
            if (in_array((string) $financial->payment_status, [
                OrderEntitlementReversal::REASON_CANCELLED,
                OrderEntitlementReversal::REASON_REFUNDED,
            ], true)) {
                \Log::warning('Refused to credit a financial record whose entitlement was reversed.', [
                    'financial_id' => (int) $financial->id,
                    'order_id' => (int) $financial->order_id,
                    'store_id' => (int) $financial->store_id,
                    'entitlement_state' => (string) $financial->payment_status,
                ]);

                return;
            }

            /*
             * J20 / GAP-257 -- A SETTLED ORDER IS TERMINAL FOR THE CREDIT DIRECTION.
             * =====================================================================================
             *
             * OWNER DECISION, 2026-11-29, verbatim: **"Terminal for credit, pay what it is now
             * worth."**
             *
             * THE GUARD ABOVE READS THE FINANCIAL ROW, AND TWO REAL STATES REACH HERE WITHOUT IT
             * BEING TERMINAL -- both MEASURED through the real panel route in
             * `SettledOrderPaymentCreditTest`, not traced:
             *
             *   (C) A RETURNED ORDER. **Nothing calls `OrderEntitlementReversal` for a return at
             *       all** -- the row is moved to `refunded` only by `OrderRefundController` -- so a
             *       returned-but-not-refunded order's row sits at `unpaid` and a late `Paid` moved
             *       the wallet 0.00 -> 100.00 on a fixture whose goods had come back.
             *   (D) A CANCELLATION WHOSE ROW IS NON-TERMINAL: a `reverseOrLog()` whose reversal
             *       threw, or a cancellation predating P4-F124, whose unconditional update wrote the
             *       row back AFTER the debit. The ledger ended holding TWO `order_paid` credits and
             *       ONE `order_cancelled` debit for one order, and the wallet kept 100.00 of a
             *       cancelled order's value. That is the "credit the merchant a second time"
             *       P4-F124's own docblock names, measured rather than inferred.
             *
             * SO THE QUESTION IS ASKED OF THE ORDER, NOT ONLY OF THE LEDGER ROW. The financial
             * row's state records whether a reversal RAN; the order records whether the goods came
             * back. They are different facts and only the second one answers "is the merchant
             * entitled to this money".
             *
             * IT IS HERE AND NOT IN A CALLER, AND THAT IS GAP-257'S OWN LESSON APPLIED. P4-F124 put
             * the sibling check in `syncFromOrder()`, one caller deep, and this method's OTHER
             * caller is the finance surface -- so the control was bypassable through the very door
             * that was nominated as the safe route. Both callers now inherit this one.
             *
             * NOTHING IS REFUSED AT THE DOOR, which is the other half of the ruling and the
             * opposite error that is already on record. `order_payment_status` still writes
             * `orders.payment_status`, still answers success, and still leaves the audit line
             * naming the actor and both values -- a genuine late payment on a settled order HAS to
             * stay recordable, because refusing it is the regression the settled-order echo fix
             * exists to close. What is withheld is the WALLET CREDIT, and the deliberate route to
             * that already exists and is a different door: `StoreFinanceController::addBalance()`,
             * gated on `Add Finance Balance`, validating an explicit `amount` and REQUIRING a
             * `description`. No capability is lost; a silent, unamounted, full-total duplicate of
             * it is.
             *
             * THE ROW IS LEFT ALONE RATHER THAN WRITTEN `paid`, deliberately. A financial row
             * reading `paid` whose money never entered the wallet would make
             * {@see self::markFinancialAsUnpaid()} and
             * `OrderEntitlementReversal::amountToReverse()` later DEBIT a credit that was never
             * made -- both fall back to `paid_amount`. The same shape as the guard above, for the
             * same reason.
             *
             * `$settledOrder` IS READ RAW AND SCOPED TO THE FINANCIAL ROW'S OWN STORE. Raw because
             * this runs inside the transaction and `Order` is `Cachable`, so an Eloquent read can
             * serve a row from before the write that brought us here; scoped because
             * `ServiceLayerRawQueryInventoryTest`'s rule is that a raw statement names its tenant
             * at the call site -- no global scope can see one, and `Order` is not in
             * `config/tenancy.php`'s `scoped_models` in any case.
             *
             * AN UNREADABLE ORDER DOES NOT REFUSE. `SettledOrderRule::isSettled(null, null)` is
             * false, so the credit falls back to the historical snapshot exactly as it always did.
             * Failing closed there would withhold a legitimate credit on the strength of missing
             * data; it is logged instead.
             *
             * AND THAT BRANCH IS DEFENSIVE RATHER THAN A WORKFLOW -- MEASURED, after the first
             * draft of its test claimed the opposite. "A financial row whose order was deleted"
             * cannot happen: `fk_order_financial_order` is `cascadeOnDelete()`, so deleting an
             * order takes the financial row with it and this method finds no row at all. The one
             * shape that reaches the branch is an order and a financial row naming DIFFERENT
             * stores, which nothing in the product writes. Both halves are asserted by
             * `SettledOrderCreditRuleTest`, so the claim cannot decay into the one that was wrong.
             */
            $settledOrder = DB::table('orders')
                ->where('id', $financial->order_id)
                ->where('store_id', $financial->store_id)
                /*
                 * `deliveryboy_id` JOINED THIS PROJECTION FOR THE OWNER'S `J270` RULING, 2026-12-03,
                 * AND ITS ABSENCE WOULD HAVE BEEN A SILENT MONEY DEFECT. The ruling makes a courier
                 * collection settle only when the collector is *"the courier actually assigned to
                 * the order"*, which `CodSettlementRule::collectorAuthorityRefusal()` reads off the
                 * order. The synthetic object below is the only order this guard has, so a missing
                 * column reads as "assigned to nobody" and every legitimate courier confirmation
                 * on the platform would have been refused with `REASON_COURIER_NOT_ASSIGNED` --
                 * measured as four red cases in `CodCollectionAndRemittanceSeparationTest`, which
                 * is a FAIL-CLOSED direction and therefore the kind of defect a suite that only
                 * asserts refusals would never have reported.
                 */
                ->first(['delivered_status', 'return_price', 'final_price', 'payment_type', 'deliveryboy_id']);

            if ($settledOrder === null) {
                \Log::warning('Crediting a financial record whose order row could not be read; the historical total was used.', [
                    'financial_id' => (int) $financial->id,
                    'order_id' => (int) $financial->order_id,
                    'store_id' => (int) $financial->store_id,
                ]);
            }

            if ($settledOrder !== null && SettledOrderRule::isSettled(
                $settledOrder->delivered_status,
                $settledOrder->return_price
            )) {
                \Log::warning('Refused to credit a settled order; its goods were cancelled or returned.', [
                    'financial_id' => (int) $financial->id,
                    'order_id' => (int) $financial->order_id,
                    'store_id' => (int) $financial->store_id,
                    'delivered_status' => $settledOrder->delivered_status,
                    'return_price' => $settledOrder->return_price,
                    'entitlement_state' => (string) $financial->payment_status,
                ]);

                return;
            }

            /*
             * `J57` -- A COD ORDER WITH NO AUTHORITATIVE CASH-COLLECTION EVIDENCE DOES NOT CREDIT.
             * =====================================================================================
             *
             * OWNER RULING, verbatim: **"COD payment settlement must not be represented as completed
             * without authoritative cash-collection evidence. ... Prevent inappropriate wallet credit
             * and stock restocking for goods still in transit."** The owner REFUSED the engineering
             * recommendation, which was to declare COD settlement unavailable and say so at the door.
             *
             * AND IT IS THE 2026-10-24 DECISION FINALLY APPLIED TO THE CREDIT, not a new policy.
             * That decision -- quoted verbatim in {@see \App\Services\CodCollectionService} -- says
             * *"Delivered must never, by itself, mark COD as Paid **or credit a merchant wallet**.
             * Require a separate verified cash collection event"*. Half of it shipped: the Delivered
             * trigger was withdrawn and `PaymentVerificationService::codMayBeSettled()` was written.
             * **The other half never reached any caller -- measured, `codMayBeSettled()` had ZERO
             * callers in `app/`** -- so a merchant holding `Manage Order` moved a `cod`/`Unpaid`
             * order to `Paid` in one request and the wallet rose for a parcel whose cash nobody had
             * recorded collecting (`GAP-400`, driven through the real panel route).
             *
             * IT IS HERE AND NOT IN A CALLER, WHICH IS `J20`'s OWN LESSON ONE GUARD UP. This method
             * has two callers -- `syncFromOrder()` and the finance surface that the sibling guard's
             * docblock nominates as the SAFE route for a deliberate correction -- so a check one
             * caller deep is bypassable through the very door recommended as deliberate. Both
             * callers inherit this one.
             *
             * THE ROW IS LEFT ALONE RATHER THAN WRITTEN `paid`, for the same reason the two guards
             * above leave it: a financial row reading `paid` whose money never entered the wallet
             * would make {@see self::markFinancialAsUnpaid()} and
             * `OrderEntitlementReversal::amountToReverse()` later DEBIT a credit that was never
             * made, because both fall back to `paid_amount`.
             *
             * NOTHING IS REFUSED AT THE DOOR WHILE THE MECHANISM IS UNAVAILABLE, and that split is
             * `J20` plus one fact: with `cod_collection_events` absent under decision D-15 a merchant
             * has NO route to record a collection, so refusing the column write would remove a
             * legitimate action and leave nothing in its place. `OWNER-DECISION-PACKAGE.md`'s `J57`
             * entry measured that trade and called it "a worse product than the hole".
             * {@see \App\Services\CodSettlementRule} carries both halves, and the staging is a
             * property of the rule rather than a flag somebody has to remember to flip.
             *
             * WHICH BALANCE AN EVIDENCED COLLECTION CREDITS IS **NOT** DECIDED HERE. It credits
             * `available_balance` exactly as before. Routing a courier's collection to
             * `pending_balance` instead is `DECISION-ID-REGISTER.md` section 04-D bullet 7, which
             * `CodCollectionAndRemittanceSeparationTest` already records as the owner's and not
             * engineering's because it changes which money every merchant may withdraw today. Open
             * as `J271`.
             *
             * AN UNREADABLE ORDER IS NOT ASKED, following the branch above: `$settledOrder` is null
             * only where an order and its financial row name different stores, which nothing in the
             * product writes, and failing closed on missing data would withhold a legitimate credit.
             * It is already logged there.
             *
             * THE ORDER IS NOT RE-READ THROUGH ELOQUENT. `Order` is `Cachable` and this runs inside
             * the transaction that brought us here, so a model read can serve the row from before
             * the write -- three measured false readings in this codebase. The raw row above already
             * carries everything the rule needs.
             */
            if ($settledOrder !== null) {
                $codRefusal = CodSettlementRule::refusalForCredit((object) [
                    'id' => (int) $financial->order_id,
                    'store_id' => $financial->store_id,
                    'payment_type' => $settledOrder->payment_type ?? null,
                    'payment_status' => null,
                    'final_price' => $settledOrder->final_price,
                    /*
                     * THE ASSIGNMENT, for `J270`. See the projection above for why this column is
                     * read and what its absence costs. Carried from the RAW row rather than from an
                     * Eloquent re-read, for the reason the paragraph above gives: `Order` is
                     * `Cachable` and this runs inside the transaction that brought us here.
                     */
                    'deliveryboy_id' => $settledOrder->deliveryboy_id ?? null,
                ]);

                if ($codRefusal !== null) {
                    \Log::warning('Refused to credit a cash-on-delivery order with no authoritative collection evidence.', [
                        'financial_id' => (int) $financial->id,
                        'order_id' => (int) $financial->order_id,
                        'store_id' => (int) $financial->store_id,
                        'payment_type' => $settledOrder->payment_type ?? null,
                        'reason' => $codRefusal,
                        'mechanism_available' => CodSettlementRule::mechanismIsAvailable(),
                    ]);

                    return;
                }
            }

            $wallet = StoreWallet::where(
                    'id',
                    $financial->wallet_id
                )
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * J20 -- "PAY WHAT IT IS NOW WORTH." The figure half of the same ruling.
             * =====================================================================================
             *
             * THE VARIABLE IS `$creditableAmount` AND WAS `$originalAmount`, which is not tidying: the
     * figure is no longer the original anything, and a name that says it is would be the next
     * reader's wrong premise.
     *
     * THIS WAS `$financial->customer_total` -- the order's ORIGINAL total, snapshotted by
             * `createForOrder()` and deliberately never moved ("السجل التاريخي يبقى بقيمته
             * الأصلية"). `orders.final_price` is what the order is worth NOW, and the two diverge
             * whenever anything has written the order down. MEASURED on GAP-257: a 90.00 line
             * returned out of a 100.00 order left `final_price` 10.00 and `return_price` 90.00 with
             * `customer_total` still 100.00 -- and the credit was 100.00, i.e. 90.00 for goods the
             * merchant had back.
             *
             * `customer_total` IS NOT REWRITTEN. The historical snapshot stays exactly as it was;
             * this changes what is PAID, not the record of what was ordered. `paid_amount` below
             * records the figure that actually entered the wallet, which is what both
             * `markFinancialAsUnpaid()` and `OrderEntitlementReversal::amountToReverse()` fall back
             * to -- so a reversal can never take back more than was credited.
             *
             * FLOORED AT ZERO, and that floor is defensive rather than reachable, which is worth
             * saying so it is not read as covering a live case. `GAP-261` records that a coupon
             * exceeding a returned total can drive `final_price` NEGATIVE -- but every route that
             * does so also writes `return_price`, which makes the order settled and refuses the
             * credit above before this line is reached. What the floor protects is the arithmetic:
             * a negative figure on a transaction whose `direction` is `credit` would DEBIT the
             * wallet while the ledger said money came in.
             *
             * THE CURRENCY IS UNCHANGED AND IS WHY THIS SUBSTITUTION IS SAFE AT ALL. Both columns
             * are denominated in the ORDER's currency -- `createForOrder()` takes `customer_total`
             * from `orders.final_price` and `currency_code` from the same order -- so the
             * conversion below is handed the same scale it always was.
             *
             * A NON-NUMERIC OR ABSENT `final_price` falls back to the snapshot, which is the
             * pre-ruling behaviour, rather than crediting zero.
             */
            $creditableAmount = $settledOrder !== null && is_numeric($settledOrder->final_price)
                ? max(0.0, (float) $settledOrder->final_price)
                : (float) $financial->customer_total;

            $financialCurrency =
                $financial->currency_code
                ?? 'USD';

            $walletCurrency =
                $wallet->currency_code
                ?? 'USD';

            /*
             * نحول المبلغ لعملة المحفظة الحالية فقط.
             */
            $walletAmount = app(
                StoreCurrencyConversionService::class
            )->convertAmount(
                $creditableAmount,
                $financialCurrency,
                $walletCurrency,
                (int) $financial->store_id
            );

            $before = (float) $wallet->available_balance;
            $after = $before + $walletAmount;

            $wallet->available_balance = $after;

            $wallet->total_income =
                (float) $wallet->total_income
                + $walletAmount;

            $wallet->save();

            /*
             * السجل التاريخي يبقى بقيمته الأصلية.
             *
             * J20: AND IT STILL DOES -- `customer_total` is not in this write list and never was.
             * What changed is `paid_amount`, which records what ACTUALLY entered the wallet rather
             * than what the order originally came to. The sentence above is about the snapshot, and
             * the snapshot is untouched.
             */
            DB::table('store_order_financials')
                ->where('id', $financial->id)
                ->update([
                    'payment_status' => 'paid',
                    'paid_amount' => $creditableAmount,
                    /*
                     * J20 RESIDUAL, NAMED HERE BECAUSE IT IS NOW REACHABLE WHERE IT WAS NOT. With
                     * the credit taken from the order's CURRENT worth, a row can read
                     * `customer_total` 100.00, `paid_amount` 60.00 and `remaining_amount` 0.00 --
                     * which is correct (nothing is outstanding; the order is worth less) but looks
                     * arithmetically odd. The zero is NOT changed, and the two readers of this
                     * column are unaffected: `Support\Metrics\UnpaidOrders` sums it only for rows
                     * whose status is `cod`, `pending` or `unpaid`, never `paid`, and the finance
                     * index merely prints it. Writing `customer_total - paid_amount` here instead
                     * would assert that the difference is still OWED, which is the opposite of
                     * what a marked-down order means.
                     */
                    'remaining_amount' => 0,
                    'paid_at' => now(),
                    'updated_at' => now(),
                ]);

            /*
             * الحركة تسجل القيمة التي دخلت
             * للمحفظة فعلًا وبعملة المحفظة.
             */
            StoreWalletTransaction::create([
                'store_id' => $financial->store_id,
                'wallet_id' => $wallet->id,

                'currency_code' => $walletCurrency,

                'type' => 'order_paid',
                'direction' => 'credit',

                'amount' => $walletAmount,

                'balance_before' => $before,
                'balance_after' => $after,

                'reference_type' => 'order',
                'reference_id' => $financial->order_id,

                'description' =>
                    'Order #' .
                    $financial->order_id .
                    ' payment received',

                'status' => 'completed',

                'created_by' => auth()->id(),
            ]);
        }, 3);
    }


    /**
     * إلغاء Paid وإرجاع المبلغ من المحفظة.
     */
    public function markFinancialAsUnpaid(
        int $financialId
    ): void {
        DB::transaction(function () use ($financialId) {

            $financial = DB::table(
                'store_order_financials'
            )
                ->where('id', $financialId)
                ->lockForUpdate()
                ->first();

            if (
                !$financial ||
                $financial->payment_status !== 'paid'
            ) {
                return;
            }

            $wallet = StoreWallet::where(
                    'id',
                    $financial->wallet_id
                )
                ->lockForUpdate()
                ->firstOrFail();

            /*
             * نجيب آخر حركة قبض فعلية لهذا الطلب.
             */
            $paidTransaction =
                StoreWalletTransaction::where(
                    'store_id',
                    $financial->store_id
                )
                ->where(
                    'reference_type',
                    'order'
                )
                ->where(
                    'reference_id',
                    $financial->order_id
                )
                ->where(
                    'type',
                    'order_paid'
                )
                ->where(
                    'status',
                    'completed'
                )
                ->latest('id')
                ->first();

            $walletCurrency =
                $wallet->currency_code
                ?? 'USD';

            /*
             * إذا لقينا حركة القبض الأصلية،
             * نبدأ من المبلغ الذي دخل للمحفظة.
             */
            if ($paidTransaction) {

                $paidTransactionCurrency =
                    $paidTransaction->currency_code
                    ?? $walletCurrency;

                $paidTransactionAmount =
                    (float) $paidTransaction->amount;

                /*
                 * إذا عملة المحفظة تغيرت بعد القبض،
                 * نحول القيمة إلى عملة المحفظة الحالية.
                 */
                $walletAmount = app(
                    StoreCurrencyConversionService::class
                )->convertAmount(
                    $paidTransactionAmount,
                    $paidTransactionCurrency,
                    $walletCurrency,
                    (int) $financial->store_id
                );

            } else {

                /*
                 * Fallback للسجلات القديمة التي
                 * ما عندها order_paid transaction.
                 */
                $financialCurrency =
                    $financial->currency_code
                    ?? 'USD';

                $originalPaidAmount =
                    (float) $financial->paid_amount;

                $walletAmount = app(
                    StoreCurrencyConversionService::class
                )->convertAmount(
                    $originalPaidAmount,
                    $financialCurrency,
                    $walletCurrency,
                    (int) $financial->store_id
                );
            }

            $before = (float) $wallet->available_balance;
            $after = $before - $walletAmount;

            $wallet->available_balance = $after;

            $wallet->total_income = max(
                0,
                (float) $wallet->total_income
                - $walletAmount
            );

            $wallet->save();

            /*
             * السجل الأصلي يرجع Unpaid.
             */
            DB::table('store_order_financials')
                ->where('id', $financial->id)
                ->update([
                    'payment_status' => 'unpaid',

                    'paid_amount' => 0,

                    'remaining_amount' =>
                        $financial->customer_total,

                    'paid_at' => null,

                    'updated_at' => now(),
                ]);

            /*
             * حركة عكس الدفع.
             */
            StoreWalletTransaction::create([
                'store_id' => $financial->store_id,
                'wallet_id' => $wallet->id,

                'currency_code' => $walletCurrency,

                'type' => 'order_payment_reversed',
                'direction' => 'debit',

                'amount' => $walletAmount,

                'balance_before' => $before,
                'balance_after' => $after,

                'reference_type' => 'order',
                'reference_id' => $financial->order_id,

                'description' =>
                    'Order #' .
                    $financial->order_id .
                    ' payment reversed',

                'status' => 'completed',

                'created_by' => auth()->id(),
            ]);
        }, 3);
    }


    /**
     * توحيد أسماء حالات الدفع.
     */
    /**
     * Free-text `orders.payment_status` -> the six states a financial record uses.
     *
     * EVERY ARM BELOW IS A VALUE THIS CODEBASE REALLY WRITES TO `orders.payment_status`, and the
     * list was measured rather than imagined. Enumerating the order-write sites gives exactly
     * five distinct spellings, case aside: Paid/paid, success, succeeded/Succeeded, Pending,
     * Unpaid. Values that look like they belong here and deliberately do NOT are on other
     * tables: Approved, Rejected and Failed are `plan_orders.payment_status` (the SaaS plan
     * rail -- BankTransferController and SSLCommerzPaymentController write PlanOrder, not
     * Order), and 'On Hold' / 'Pending payment' belong to the PartialPayments package's own
     * models. An order never carries any of them, so admitting them here would be guessing at
     * a vocabulary this column does not use.
     *
     * 'succeeded' WAS MISSING, AND IT IS THE MOST COMMON SPELLING OF ALL. Twenty order-write
     * sites use it -- Stripe, Mercado Pago, Skrill, Midtrans, PayTabs, PayTR, Paytm,
     * Flutterwave, CoinGate, NMI, SenangPay, PayU, Powertranz, PayNow and MyFatoorah among them
     * -- against four for 'success'. It fell through to `default => 'unpaid'`, so an order paid
     * through any of those gateways was recorded with payment_status 'unpaid', paid_amount 0,
     * remaining_amount equal to the full total and paid_at null, and the merchant's wallet was
     * never credited for it. That is the defect this arm fixes, and nothing else changes: the
     * other arms are untouched, so authorized, pending, failed, cancelled, partially paid and
     * refunded transactions classify exactly as they did before.
     *
     * THE DEFAULT STAYS 'unpaid' ON PURPOSE. It conflates "explicitly not paid" with "I do not
     * recognise this", and for a FINANCIAL record that is the right conservative answer: never
     * claim money arrived on the strength of a word nobody taught this method. (The Lynomia
     * commerce API needs the two told apart and keeps its own map for that reason; the two are
     * held in agreement by a test rather than by hope.)
     */
    private function normalizePaymentStatus(
        $status
    ): string {
        $status = strtolower(
            trim((string) $status)
        );

        return match ($status) {

            'paid',
            'success',
            'succeeded',
            'completed' => 'paid',

            'pending',
            'processing' => 'pending',

            'partial',
            'partially_paid' => 'partially_paid',

            'refund',
            'refunded' => 'refunded',

            'cancel',
            'cancelled',
            'canceled' => 'cancelled',

            default => 'unpaid',
        };
    }
}