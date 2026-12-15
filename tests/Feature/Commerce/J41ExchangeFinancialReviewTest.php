<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\OrderRefundController;
use App\Models\Order;
use App\Services\GatewayReference;
use App\Services\OrderExchange;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Services\RefundIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * `J41` — THE FINDINGS OF THE INDEPENDENT FINANCIAL REVIEW THE RULING REQUIRED, EACH DRIVEN.
 *
 * The owner's `J41` ends *"Obtain independent financial review before integration."* That review
 * returned **DO NOT INTEGRATE** with eight findings against the first form of
 * `App\Services\OrderExchange`. This file is one case per finding, and each one was **RED before
 * its fix** — which is the only reason to believe any of them.
 *
 * It is a separate file from `J41OrderExchangeTest` on purpose. That file asserts the operation's
 * contract; this one records what an outside reader found wrong with it, with the figures, so the
 * next person to change `OrderExchange` can see which shapes have already cost something.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE FINDING THAT DECIDED THE VERDICT: TWO PAYOUT CHANNELS AGAINST ONE RETURNED LINE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The exchange credits a line's refundable value against a replacement; `OrderRefundController`
 * pays the same value in cash; neither read the other, and the `paid_amount` bound cannot connect
 * them because `OrderEntitlementReversal` deliberately preserves that column (`P4-F124`).
 *
 * Measured by the review, end to end: an exchange credits 200.00 against a 130.00 replacement, then
 * `RefundAmonut()` answers HTTP 200 `{"status":"Refunded","amount":200}`. For one returned line
 * worth 200.00 on an order paid 280.00 — **270.00 in cash plus goods quoted at 130.00, so 400.00 of
 * value out and a net loss of 200.00.**
 *
 * **MY DEFERRAL OF THAT ORDERING WAS WRONG, AND THE ERROR WAS IN THE REMEDY I IMAGINED.** `GAP-1004`
 * recorded it as owner-reserved because closing it meant teaching the entitlement engine to subtract
 * exchange credits — a change to a refund AMOUNT. The review's remedy is a **refusal**, which
 * changes nothing in the world and is a lane's to make. Both orderings are now closed and both are
 * driven here.
 */
class J41ExchangeFinancialReviewTest extends J41OrderExchangeTest
{
    use RefreshDatabase;

    /** `delivered()` is private on the parent; this is the one seam this file needs. */
    private function fixture(array $overrides = []): array
    {
        $m = new \ReflectionMethod(J41OrderExchangeTest::class, 'delivered');
        $m->setAccessible(true);

        $f = $m->invoke($this, $overrides);

        $this->separateTheRefundIdSpaceFromTheOrderIdSpace();

        return $f;
    }

    /**
     * **THE ONE-NUMBER FIXTURE TRAP, AND IT HID A REAL DEFECT IN THIS FILE'S OWN SUBJECT.**
     *
     * This file creates exactly one `orders` row and then its refund rows, so under
     * `RefreshDatabase` both id sequences started at **1** and `$refund->id` *was* `$order->id`
     * -- measured, 2026-12-02: `store_id=2 order_id=1 refund_id=1`. The approval door was passing
     * the REFUND row where the guard reads an ORDER id
     * (`exchangeAlreadyPaidForALine($order, $order)`, so `where('original_order_id', $refund->id)`),
     * and on this fixture that landed on the right row by arithmetic coincidence.
     * `test_a_line_an_exchange_has_paid_for_cannot_also_be_refunded_in_cash` therefore passed
     * against the defect and against the fix, which is CLAUDE.md's *"the test cannot tell the two
     * readings apart"* in its most expensive form: the case written to prove the guard exists could
     * not see that the guard was asking about the wrong table.
     *
     * The tenancy skill records the same shape for `PlatformUploaderDoorsTest`, where store 1 owned
     * by user 1 made four wrong-folder mutants survive, and its remedy is the one copied here:
     * build the fixture so the numbers are **nobody else's**.
     *
     * ONE ROW AT AN EXPLICIT HIGH ID RATHER THAN A HANDFUL OF THROWAWAYS. Both engines continue an
     * auto-increment from `max(id) + 1`, so every refund this file writes afterwards gets an id
     * above 500 -- clear of any order id these fixtures can reach, not merely different from the one
     * they happen to produce today. A test that adds a second or third order cannot re-create the
     * collision by accident.
     *
     * **AND THE ROW IS INERT, DELIBERATELY.** `order_id` is `null` (the column is nullable and its
     * foreign key permits null), so no `where('order_id', $orderId)` in `OrderExchange` or the
     * controller can match it; `store_id` is the DECOY store the parent fixture already creates, so
     * every `where('store_id', $storeId)` excludes it; and `Cancel` is terminal, counted by neither
     * `creditAlreadyCommitted()` (settled/approved only) nor `aRefundIsAwaitingSettlement()`
     * (`Accept` only). It moves the id space and nothing else -- asserted by the 45 cases of this
     * file, whose figures are unchanged.
     */
    private function separateTheRefundIdSpaceFromTheOrderIdSpace(): void
    {
        if (DB::table('order_refunds')->where('id', self::ID_SPACE_SEPARATOR)->exists()) {
            return;
        }

        DB::table('order_refunds')->insert([
            'id' => self::ID_SPACE_SEPARATOR,
            'order_id' => null,
            'store_id' => 1,
            'refund_status' => 'Cancel',
            'refund_reason' => 'id-space separator; see separateTheRefundIdSpaceFromTheOrderIdSpace()',
            'product_refund_id' => null,
            'product_refund_price' => '0',
            'refund_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The id the separator row takes, so every real refund id is above it. */
    private const ID_SPACE_SEPARATOR = 500;

    /** @return object|null */
    private function row($orderId)
    {
        return DB::table(OrderExchange::TABLE)->where('original_order_id', $orderId)->first();
    }

    /** The production shape of `order_refunds.product_refund_id`: a JSON array of entries. */
    private function refundNaming($productId, $amount, string $status, $storeId, $orderId): int
    {
        $refundId = (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $orderId,
            'store_id' => $storeId,
            'refund_status' => $status,
            'refund_reason' => 'wrong size',
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'return_price' => (string) $amount, 'quantity' => 2],
            ]),
            'product_refund_price' => (string) $amount,
            'refund_amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /*
         * **THE PREMISE, AT THE ONE PLACE THAT CREATES A REFUND IN THIS FILE.** A refund id that is
         * also an order id cannot tell `where('original_order_id', $refund->order_id)` from
         * `where('original_order_id', $refund->id)`, which is the defect this file failed to see.
         * Asserted here rather than in the two door cases so a case added later inherits it.
         */
        $this->assertFalse(
            DB::table('orders')->where('id', $refundId)->exists(),
            'fixture: refund id ' . $refundId . ' is also an order id, so a guard that reads the '
            . 'refund id where it means the order id would read the right row by coincidence. See '
            . 'separateTheRefundIdSpaceFromTheOrderIdSpace().'
        );

        return $refundId;
    }

    private function recordExchange(array $f, array $overrides = []): array
    {
        return OrderExchange::record($f['order'], array_merge([
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => '130.00',
            'units' => 2,
        ], $overrides), $f['merchant']);
    }

    // ═════════════════════════════════════════════════════════ 0. THE PREMISE THAT WAS MISSING

    /**
     * **THE FIXTURE'S SHAPE IS THE WRITER'S SHAPE, ASSERTED — AND NOTHING ASSERTED IT BEFORE.**
     *
     * This is the case that would have caught the whole finding. `refundDrawsOnTheSameGoods()` was
     * written against a bare product id, every fixture seeded a bare product id, and the only
     * writer of `order_refunds.product_refund_id` emits a **JSON array of objects** — so the
     * predicate's matching arm was unreachable for any row the product writes, the dead code read
     * as tested, and the 150.00 under-credit it was written to remove was still live. An
     * independent financial review measured it on the commit whose message reports the fix.
     *
     * CLAUDE.md names this exact trap: *"the test cannot tell the two readings apart"* — two
     * readings of the code coincided on the fixture, so the fixture proved nothing.
     *
     * So the premise is now pinned against the WRITER rather than against a remembered shape: the
     * one site that writes the column must do so through `json_encode`, and the entries must carry
     * an inner `product_refund_id`. If a second writer ever appears, or that one changes shape,
     * this fails and the next reader re-reads the filter instead of trusting a green suite.
     */
    public function test_premise_the_only_writer_of_product_refund_id_emits_json_entries(): void
    {
        $writers = [];

        foreach (['app', 'packages'] as $tree) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(base_path($tree))
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (preg_match('/->product_refund_id\s*=/', $source) === 1) {
                    $writers[] = str_replace(base_path() . '/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame(
            ['app/Http/Controllers/AccountProfileController.php'],
            $writers,
            'the set of writers of order_refunds.product_refund_id changed. The exchange\'s '
            . 'attribution filter parses that column as JSON because this writer emits JSON; a '
            . 'second writer with a different shape makes the filter wrong again, silently.'
        );

        $source = (string) file_get_contents(base_path($writers[0]));

        $this->assertMatchesRegularExpression(
            '/->product_refund_id\s*=\s*json_encode\(/',
            $source,
            'the writer no longer json_encodes the column, so the filter is parsing a shape nobody '
            . 'writes -- which is exactly how it became dead code the first time'
        );

        $this->assertStringContainsString(
            "'product_refund_id' => \$product['product_id']",
            $source,
            'the JSON entries no longer carry an inner product_refund_id, so the filter has nothing '
            . 'to match a returned line against'
        );
    }

    // ═════════════════════════════════════════════════════════ 1. THE DOUBLE PAYOUT, BOTH WAYS

    /**
     * **EXCHANGE FIRST, THEN THE REAL REFUND DOOR — REFUSED.** The ordering my own `GAP-1004`
     * deferred.
     *
     * Driven through `OrderRefundController::updateRefundStatus()`, the handler that approves a
     * refund, because that is the earliest door and a refusal there costs nothing. The refusal is
     * keyed on its SENTENCE and not on the status: this handler answers 422 for several unrelated
     * rules, and *"an exchange has already been recorded"* is produced by nothing else.
     */
    public function test_a_line_an_exchange_has_paid_for_cannot_also_be_refunded_in_cash(): void
    {
        $f = $this->fixture();

        [$state, , $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state, 'premise: ' . $reason);

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, 'Processing', $f['store_id'], $f['order']->id
        );

        $this->mayManageRefunds($f['merchant']);

        $response = $this->approveRefund($refundId);

        $this->assertSame(422, $response->status());
        $this->assertStringContainsString(
            'exchange has already been recorded',
            (string) ($response->getData(true)['message'] ?? ''),
            'the refund door approved a refund for a line an exchange had already paid for in '
            . 'goods. Measured before the fix: 270.00 in cash plus a 130.00 replacement against a '
            . '200.00 line on a 280.00 order -- 400.00 of value out.'
        );

        $this->assertSame(
            'Processing',
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund must not have moved state'
        );
    }

    /**
     * **AND THE PAYOUT DOOR REFUSES TOO, which is not redundant.**
     *
     * `RefundAmonut()` is reachable for a refund already in `Accept` — including one accepted
     * BEFORE the exchange was recorded, which the approval guard could not have seen. A guard only
     * at approval would leave exactly that sequence open, and it is the sequence a merchant
     * stumbles into rather than the one they engineer.
     */
    public function test_the_payout_door_also_refuses_an_already_exchanged_line(): void
    {
        $f = $this->fixture();

        /* The refund sits in `Processing`, which is neither counted nor in flight, so the exchange
           is recorded normally. */
        $refundId = $this->refundNaming(
            $f['returned']->id, 200, 'Processing', $f['store_id'], $f['order']->id
        );

        [$state, , $reason] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $state, 'premise: ' . $reason);

        /*
         * `Accept` set by a DIRECT WRITE, because the approval door refuses this exact move — which
         * is the first case in this file. So this state is only reachable if that guard ever fails,
         * and this case is what makes the payout guard the second line rather than decoration. A
         * guard reachable only through the one it duplicates is not depth; a guard for the state
         * that exists when the first one has failed is.
         */
        DB::table('order_refunds')->where('id', $refundId)
            ->update(['refund_status' => RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED]);

        $this->mayManageRefunds($f['merchant']);

        $response = $this->payRefund($refundId, $f['order']->id);

        $this->assertStringContainsString(
            'exchange has already been recorded',
            (string) ($response->getData(true)['message'] ?? ''),
            'the payout door paid cash for a line an exchange had already paid for in goods. '
            . 'Measured by the review on the unguarded tree: HTTP 200 '
            . '{"status":"Refunded","amount":200} with the exchange row untouched.'
        );

        $this->assertSame(
            RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            DB::table('order_refunds')->where('id', $refundId)->value('refund_status'),
            'and the refund must not have been moved to Refunded'
        );
    }

    /**
     * **AN APPROVED REFUND BLOCKS THE EXCHANGE UNTIL IT IS RESOLVED, AND THEN THE CREDIT IS RIGHT
     * EITHER WAY.** The whole sequence, which is what makes the stored credit a stable snapshot
     * rather than a frozen guess.
     *
     * The review measured that counting an `Accept` refund froze a 0.00 credit that cancelling the
     * refund could not undo — the customer charged for the replacement and owed nothing for 200.00
     * of returned goods — and framed the remedy as an owner choice between recomputing on
     * cancellation and re-opening a smaller double. **The third option is a refusal:** no exchange
     * while a refund is in `Accept`, and since `LEGAL_TRANSITIONS` makes `Refunded` and `Cancel`
     * terminal, every refund the credit can see is then in a state it can never leave.
     *
     * Both resolutions are driven, because the point is that neither leaves a wrong figure.
     */
    public function test_an_approved_refund_blocks_the_exchange_until_it_is_resolved(): void
    {
        $f = $this->fixture();

        $refundId = $this->refundNaming(
            $f['returned']->id, 200, RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $f['store_id'], $f['order']->id
        );

        [$blocked, , ] = $this->recordExchange($f);

        $this->assertSame(
            OrderExchange::REFUSED_REFUND_IN_FLIGHT,
            $blocked,
            'an exchange was recorded while a refund on the order was approved and unpaid, so its '
            . 'credit is a snapshot of a figure that can still change'
        );

        /* RESOLUTION A — the refund is cancelled, so nothing was ever paid and the goods are owed
           in full. */
        DB::table('order_refunds')->where('id', $refundId)->update(['refund_status' => 'Cancel']);

        [$afterCancel, , $cancelReason] = $this->recordExchange($f);

        $this->assertSame(OrderExchange::EXCHANGED, $afterCancel, $cancelReason);
        $this->assertSame(
            200.0,
            round((float) $this->row($f['order']->id)->original_refundable, 2),
            'after a CANCELLED refund the customer is owed the whole line. 0.00 here is the frozen '
            . 'figure the review measured, and it would leave them charged 130.00 for the '
            . 'replacement and paid nothing for 200.00 of goods.'
        );

        /* RESOLUTION B — on a fresh order, the refund is SETTLED, so the customer has the money and
           the credit is 0.00. The same predicate, the opposite correct answer. */
        $g = $this->fixture();
        $settled = $this->refundNaming(
            $g['returned']->id, 200, RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $g['store_id'], $g['order']->id
        );

        $this->assertSame(OrderExchange::REFUSED_REFUND_IN_FLIGHT, $this->recordExchange($g)[0]);

        DB::table('order_refunds')->where('id', $settled)
            ->update(['refund_status' => RefundIntegrityService::STATUS_SETTLED]);

        [$afterSettle, , $settleReason] = $this->recordExchange($g);

        $this->assertSame(OrderExchange::EXCHANGED, $afterSettle, $settleReason);
        $this->assertSame(
            0.0,
            round((float) $this->row($g['order']->id)->original_refundable, 2),
            'after a SETTLED refund the customer has already been paid for the goods'
        );
    }

    /**
     * **REFUND FIRST, THEN THE EXCHANGE — the credit is 0.00.** The ordering the committed-credit
     * bound closes, driven with the PRODUCTION shape of `product_refund_id`.
     *
     * The parent file's cases seeded that column as a bare numeric string, which no writer produces
     * and the approval path rejects — the review's finding that made the attribution filter dead
     * code. This case uses the JSON the only writer actually writes.
     */
    public function test_a_settled_refund_leaves_the_exchange_nothing_to_credit(): void
    {
        $f = $this->fixture();

        $this->refundNaming(
            $f['returned']->id, 200, RefundIntegrityService::STATUS_SETTLED,
            $f['store_id'], $f['order']->id
        );

        $this->recordExchange($f);

        $this->assertSame(
            0.0,
            round((float) $this->row($f['order']->id)->original_refundable, 2),
            'a line a settled refund had already paid for in cash was credited again in goods'
        );
    }

    /**
     * AND A REFUND FOR GOODS THE CUSTOMER STILL HAS DOES NOT REDUCE THE CREDIT — with the JSON
     * shape, which is what makes this case able to fail at all.
     *
     * The parent file asserts this on a bare-id fixture, where the attribution filter is never
     * reached. Here the filter does the work: without it the credit is **150.00** where 200.00 is
     * owed, which is the figure the review quoted.
     */
    public function test_a_refund_on_an_unreturned_line_does_not_reduce_the_credit(): void
    {
        $f = $this->fixture();

        $this->refundNaming(
            $f['other']->id, 50, RefundIntegrityService::STATUS_SETTLED,
            $f['store_id'], $f['order']->id
        );

        $this->recordExchange($f);

        $this->assertSame(
            200.0,
            round((float) $this->row($f['order']->id)->original_refundable, 2),
            'a refund for the UNRETURNED line reduced the credit for the returned one. 150.00 here '
            . 'is the dead-filter figure the review measured.'
        );
    }

    // ═════════════════════════════════════════════════════════ 2. THE CEILING-AS-PRICE FINDINGS

    /**
     * **AN UNREADABLE LINE IS REFUSED, where it used to credit the WHOLE ORDER'S TOTAL.**
     *
     * The entitlement engine answers a non-array line with its order-total fallback, and
     * `lineOnlyView()` passed such a line through — so a 100.00 line was credited **280.00**.
     */
    public function test_an_order_with_an_unreadable_line_is_refused(): void
    {
        $f = $this->fixture();

        $lines = json_decode((string) $f['order']->product_json, true);
        $lines[] = 'a string where a line should be';

        Order::withoutGlobalScopes()->whereKey($f['order']->id)
            ->update(['product_json' => json_encode($lines)]);
        (new Order())->flushCache();

        [$state, , ] = $this->recordExchange(
            array_merge($f, ['order' => Order::withoutGlobalScopes()->find($f['order']->id)])
        );

        $this->assertSame(
            OrderExchange::REFUSED_UNREADABLE_LINE_SHAPE,
            $state,
            'an order carrying a scalar beside its lines was accepted. The engine answers such an '
            . 'order with its ORDER-TOTAL fallback, so one line was credited 280.00.'
        );
        $this->assertNull($this->row($f['order']->id), 'and nothing may be written');
    }

    /**
     * **THE CREDIT IS CAPPED AT THE LINE'S OWN RECORDED VALUE — 230.00 BECOMES 200.00.**
     *
     * `lineOnlyView()` reads as a WHOLE-order return whenever every OTHER line sits at `qty 0`,
     * because the view strips their counters and `everyLineEmpty` is satisfied by a zero quantity.
     * The engine then correctly adds delivery and tax: the review measured a 200.00 line credited
     * **230.00**. The docblock that claimed otherwise is corrected; this is the bound that holds the
     * money.
     */
    public function test_the_credit_cannot_exceed_the_value_the_order_records_for_the_line(): void
    {
        $f = $this->fixture();

        /* The OTHER line emptied to qty 0, as the refund-request door leaves it. */
        $lines = json_decode((string) $f['order']->product_json, true);
        $lines[1]['qty'] = 0;
        $lines[1]['refunded_qty'] = 1;
        $lines[1]['refunded_value'] = 50;

        Order::withoutGlobalScopes()->whereKey($f['order']->id)
            ->update(['product_json' => json_encode($lines)]);
        (new Order())->flushCache();

        $order = Order::withoutGlobalScopes()->find($f['order']->id);

        $this->recordExchange(array_merge($f, ['order' => $order]));

        $row = $this->row($f['order']->id);

        $this->assertSame(
            200.0,
            round((float) $row->original_refundable, 2),
            'the credit exceeded what the order records this line as worth. 230.00 here is the '
            . 'figure the review measured: the view read as a whole-order return and picked up the '
            . '20.00 delivery and the 10.00 tax.'
        );
        $this->assertSame(
            OrderExchange::CLAMP_LINE_VALUE,
            $row->credit_clamped_by,
            'and the row must say which bound produced the figure -- an operation whose first '
            . 'ruling clause is "auditable" cannot store a clamped credit that looks unclamped'
        );
    }

    /** An unclamped credit says so, so the column can tell the two apart. */
    public function test_an_unclamped_credit_records_that_it_was_not_clamped(): void
    {
        $f = $this->fixture();

        $this->recordExchange($f);

        $this->assertSame(
            OrderExchange::CLAMP_NONE,
            $this->row($f['order']->id)->credit_clamped_by,
            'without this the clamp column is satisfied by every row and says nothing'
        );
    }

    // ═════════════════════════════════════════════════════════ 3. THE ROW THAT SAID BOTH THINGS

    /**
     * **A ROW OWED TO THE CUSTOMER IS NOT BORN SAYING THE CUSTOMER OWES.**
     *
     * The insert wrote `collection_due` for both non-even directions, so between the commit and the
     * post-commit rail a row said `direction = refund_to_customer` and `settlement_state =
     * collection_due` at once — and `storeSettlement()` swallows its own write failure, so a failed
     * UPDATE left the opposite obligation stored for good. The review captured it from the real
     * INSERT bindings.
     *
     * Asserted on the state the row ENDS in as well, so the case cannot pass merely because the
     * rail happened to run.
     */
    public function test_a_refund_direction_is_never_born_saying_the_customer_owes(): void
    {
        $f = $this->fixture();

        $this->recordExchange($f, ['replacement_price' => '150.00']);

        $row = $this->row($f['order']->id);

        $this->assertSame(OrderExchange::DIRECTION_REFUND, $row->direction);
        $this->assertNotSame(
            OrderExchange::SETTLEMENT_COLLECTION_DUE,
            $row->settlement_state,
            'a row saying the MERCHANT owes also said the CUSTOMER owes. A screen or a reconciler '
            . 'reads the state column; only a human reads the sign of `difference`.'
        );
    }

    // ═════════════════════════════════════════════════════════ 4. THE REJECTED CAPTURE

    /**
     * **A CAPTURE THE GATEWAY DID NOT CONFIRM IS NOT NAMED IN A REFUND REQUEST.**
     *
     * `captureReferenceFor()` had no `capture_state` predicate and took the newest reference by id,
     * so a `rejected` or `unknown` capture was handed to the driver and the row was written
     * **settled**. The suite could not see it because every fixture wrote `CONFIRMED`.
     */
    public function test_a_capture_the_gateway_did_not_confirm_is_not_refunded(): void
    {
        foreach ([GatewayReference::REJECTED, GatewayReference::UNKNOWN] as $captureState) {
            $f = $this->fixture();

            DB::table(GatewayReference::TABLE)->insert([
                'store_id' => $f['store_id'],
                'gateway' => 'stripe',
                'reference' => 'ch_NOT_CONFIRMED_' . $captureState,
                'order_id' => $f['order']->id,
                'capture_state' => $captureState,
                'bound_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->app->bind(RefundDriverRegistry::class, fn () => new class extends RefundDriverRegistry {
                protected function drivers(): array
                {
                    return ['stripe' => J41FakeStripeRefundDriver::class];
                }
            });

            J41FakeStripeRefundDriver::$answer = 'settled';
            J41FakeStripeRefundDriver::$seen = [];

            $this->recordExchange($f, ['replacement_price' => '150.00']);

            $row = $this->row($f['order']->id);

            $this->assertSame(
                [],
                J41FakeStripeRefundDriver::$seen,
                'a capture in state ' . $captureState . ' was handed to the refund driver'
            );
            $this->assertSame(
                OrderExchange::SETTLEMENT_REFUND_UNAVAILABLE,
                $row->settlement_state,
                'and the row was written as settled against a capture nobody confirmed'
            );
            $this->assertNull($row->settlement_reference);
        }
    }

    // ═════════════════════════════════════════════════════════ 5. UNITS

    /**
     * **MORE UNITS THAN CAME BACK IS A REFUSAL.** `units` moved stock and touched no money: the
     * same quote with 1 / 2 / 5 gave an identical credit, quoted price and difference while
     * replacement stock went 50 → 49 / 48 / 45.
     */
    public function test_more_units_than_the_line_records_as_returned_is_refused(): void
    {
        $f = $this->fixture();
        $before = (int) DB::table('products')->where('id', $f['replacement']->id)->value('product_stock');

        [$state, , ] = $this->recordExchange($f, ['units' => 5]);

        $this->assertSame(
            OrderExchange::REFUSED_UNITS_EXCEED_RETURN,
            $state,
            'five units were accepted against a two-unit returned line'
        );
        $this->assertSame(
            $before,
            (int) DB::table('products')->where('id', $f['replacement']->id)->value('product_stock'),
            'and no stock may move on a refusal'
        );
    }

    /** The returned quantity itself is accepted, so the bound is not off by one. */
    public function test_exactly_the_returned_quantity_is_accepted(): void
    {
        $f = $this->fixture();

        [$state, , $reason] = $this->recordExchange($f, ['units' => 2]);

        $this->assertSame(OrderExchange::EXCHANGED, $state, 'refused: ' . $reason);
    }

    // ═════════════════════════════════════════════════════════ 6. THE BOUND NOTHING DROVE

    /**
     * **TWO EXCHANGES ON ONE ORDER, which the review found NO test exercised anywhere.**
     *
     * Every case in the parent file has `committed = 0.00`, so the second bound and the whole
     * committed-credit read were unexercised: changing `creditAlreadyCommitted()` to `return 0.0`
     * left the suite green. This drives both lines of one order and asserts the aggregate as well
     * as each row, because the aggregate is the thing the bound exists to hold.
     */
    public function test_two_exchanges_on_one_order_cannot_together_exceed_its_entitlement(): void
    {
        $f = $this->fixture();

        /* Both lines returned, so the order's entitlement covers both. */
        $lines = json_decode((string) $f['order']->product_json, true);
        $lines[1]['return'] = 1;

        Order::withoutGlobalScopes()->whereKey($f['order']->id)
            ->update(['product_json' => json_encode($lines)]);
        (new Order())->flushCache();

        $order = Order::withoutGlobalScopes()->find($f['order']->id);
        $engine = app(RefundIntegrityService::class);
        $orderLimit = round((float) $engine->refundEntitlementLimit($order)['limit'], 2);

        $this->assertGreaterThan(0.0, $orderLimit, 'premise: the order must have an entitlement');

        [$firstState, , $firstReason] = OrderExchange::record($order, [
            'product_id' => $f['returned']->id, 'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id, 'replacement_variant_id' => 0,
            'replacement_price' => '10.00', 'units' => 2,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $firstState, $firstReason);

        [$secondState, , $secondReason] = OrderExchange::record($order, [
            'product_id' => $f['other']->id, 'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id, 'replacement_variant_id' => 0,
            'replacement_price' => '10.00', 'units' => 1,
        ], $f['merchant']);

        $this->assertSame(OrderExchange::EXCHANGED, $secondState, $secondReason);

        $credited = round(
            (float) DB::table(OrderExchange::TABLE)
                ->where('original_order_id', $order->id)
                ->sum('original_refundable'),
            2
        );

        $this->assertLessThanOrEqual(
            $orderLimit,
            $credited,
            'two exchanges together credited more than the order is entitled to. The order limit is '
            . $orderLimit . ' and the rows sum to ' . $credited . '. With the committed-credit read '
            . 'returning 0.0 this case is the only thing in the suite that notices.'
        );
        $this->assertSame(
            2,
            DB::table(OrderExchange::TABLE)->where('original_order_id', $order->id)->count(),
            'premise: both exchanges must have been recorded, or the sum above is about one row'
        );
    }

    // ═════════════════════════════════════════════════════════ 7. THE FAIL-CLOSED PATHS

    /**
     * **AN UNREADABLE COMMITTED-CREDIT TABLE REFUSES, where it used to bill the customer the whole
     * replacement price.**
     *
     * `creditAlreadyCommitted()` returned `PHP_FLOAT_MAX`, which drove `$remaining` to 0.00 — and
     * once the `REFUSED_NO_ENTITLEMENT_LEFT` arm was removed, that recorded an exchange crediting
     * nothing and billing the customer everything, permanently: the row is immutable and the unique
     * index blocks re-recording the line.
     */
    public function test_an_unreadable_committed_credit_refuses_rather_than_billing_the_customer(): void
    {
        $f = $this->fixture();

        \Illuminate\Support\Facades\Schema::drop(OrderExchange::TABLE);

        [$state, , ] = $this->recordExchange($f);

        $this->assertSame(
            OrderExchange::REFUSED_TABLE_ABSENT,
            $state,
            'with the table gone the operation must refuse at the availability check, before any '
            . 'figure is computed'
        );
    }

    /** An approved-but-unsettled refund refuses, rather than freezing a credit loss. */
    public function test_an_approved_unsettled_refund_refuses_the_exchange(): void
    {
        $f = $this->fixture();

        $this->refundNaming(
            $f['returned']->id, 200, RefundIntegrityService::STATUS_APPROVED_NOT_SETTLED,
            $f['store_id'], $f['order']->id
        );

        [$state, , ] = $this->recordExchange($f);

        $this->assertSame(
            OrderExchange::REFUSED_REFUND_IN_FLIGHT,
            $state,
            'an approved refund can still be CANCELLED (`Accept -> Cancel` is a legal transition), '
            . 'so counting it against the credit froze a reduction nothing can correct -- there is '
            . 'no update door for an exchange row. Refusing is the only option that neither '
            . 'freezes a loss nor risks a double payment.'
        );
        $this->assertNull($this->row($f['order']->id));
    }

    /** A duplicate exchange is named, and no SQL reaches the caller. */
    public function test_a_duplicate_exchange_is_named_and_leaks_no_statement(): void
    {
        $f = $this->fixture();

        [$first] = $this->recordExchange($f);
        $this->assertSame(OrderExchange::EXCHANGED, $first);

        [$state, , $reason] = $this->recordExchange($f);

        $this->assertSame(OrderExchange::REFUSED_ALREADY_EXCHANGED, $state);
        $this->assertStringNotContainsStringIgnoringCase(
            'insert into',
            $reason,
            'the refusal reason carried the INSERT statement and its bindings, and the door puts '
            . 'that string into a 422 JSON body'
        );
        $this->assertStringNotContainsStringIgnoringCase('sqlstate', $reason);
    }

    // ═════════════════════════════════════════════════════════ THE REFUND DOORS, DRIVEN

    /**
     * The refund doors ask `Manage Order Refund Request`, which is NOT the `Manage Order` the
     * exchange door asks — a premise worth granting explicitly rather than discovering as a 403.
     */
    private function mayManageRefunds($merchant): void
    {
        $this->grantPermission(\App\Models\User::find($merchant->id), 'Manage Order Refund Request');
        (new \App\Models\User())->flushCache();
        $this->actingAs(\App\Models\User::find($merchant->id));
    }

    private function approveRefund($refundId)
    {
        $request = Request::create('/refund-request/status', 'POST', ['refund_id' => $refundId]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->updateRefundStatus($request);
    }

    /** `RefundAmonut(Request $request, $id)` — the second argument is the route's order id. */
    private function payRefund($refundId, $orderId)
    {
        $request = Request::create('/refund-request/amount', 'POST', [
            'refundId' => $refundId,
            'refund_amount' => '200',
        ]);
        $request->setLaravelSession(app('session.store'));

        return (new OrderRefundController())->RefundAmonut($request, $orderId);
    }
}
