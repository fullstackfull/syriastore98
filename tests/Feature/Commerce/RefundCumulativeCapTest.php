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
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-1103` — THE BOUND IS CUMULATIVE ACROSS AN ORDER'S REFUNDS, NOT PER REQUEST.
 * =================================================================================================
 *
 * THE OWNER'S RULINGS THIS FILE SERVES, VERBATIM.
 *
 *   `J39` (2026-11-30), last sentence: *"**Never refund more than the eligible amount actually
 *   paid.**"*
 *
 *   `J7`: *"A missing `final_price` is unknown, not zero and not an unlimited refund entitlement.
 *   **Do not automatically settle an amount that cannot be justified by authoritative payment
 *   evidence.**"*
 *
 *   `J1`: *"**Never deduct shipping twice.**"*
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * WHAT WAS WRONG: `boundedByWhatWasPaid()` BOUNDED **ONE REQUEST**, AND NOTHING BOUNDED THE ORDER
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * `refundEntitlementLimit()` read `order_refunds` nowhere. `awaitingSettlement()` lists rows and
 * decides nothing. So the whole-order ceiling was payable **once per refund row**, and three
 * figures were measured at the parent commit on the canonical 500 goods / 20 shipping / 20 tax
 * order, paid 540.00, both lines back through the line-return door:
 *
 *     TWO rows, 540.00 posted on each, shipping box UNTICKED
 *         #1  shipping 20.00  settled 540.00   delivery_price left at 20.00
 *         #2  shipping 20.00  settled 540.00   -- the shipping arm RE-EARNED
 *         total  1080.00 against 540.00 collected   (goods, shipping and tax each paid twice)
 *
 *     TWO rows, 500.00 posted on each
 *         520.00 + 520.00 = 1040.00 on 540.00 collected, and after #1 the ledger read
 *         `payment_status = refunded`, `paid_amount = 540.00` -- yet #2's bound was still 540.00
 *
 *     THREE rows on the no-counter fallback shape:  1500.00 on 540.00
 *
 * **TWO DISTINCT DEFECTS AT ONE DOOR, AND THEY MUST NOT BE COLLAPSED.** The first is the SHIPPING
 * arm re-earning the recorded charge, which the old anti-double-count device — the flag zeroing
 * `orders.delivery_price` — could only stop on a TICKED refund. `ShippingRefundPolicyTest::
 * test_the_shipping_cannot_be_refunded_a_second_time_on_the_same_order` proved it for the ticked
 * path and its message generalised to *"no later refund on this order can acquire a shipping
 * arm"*, which was false for the unticked path — the default, and the figure the screen posts by
 * default. The second is that NOTHING subtracted a prior settled payout from the bound, so every
 * component was payable again, shipping included.
 *
 * ONE FIX ANSWERS BOTH, AND IT IS IN THE ENGINE: {@see
 * \App\Services\RefundIntegrityService::refundEntitlementLimit()} now subtracts what this order's
 * already-SETTLED refunds paid from the bound before `boundedByWhatWasPaid()` applies it. It
 * depends on no client flag and on no column being zeroed.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * REACHABILITY, STATED RATHER THAN IMPLIED
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * No shipped door creates a second `order_refunds` row for one order:
 * `AccountProfileController::order_refund_request()` is the only creator and refuses on
 * `DB::table('order_refunds')->where('order_id', $order->id)->exists()`. So these are LATENT engine
 * properties today, not live payouts — and the premise case below asserts that single-writer
 * guard, so if it ever stops holding this file says so rather than passing. A money bound does not
 * belong in one `exists()` in another controller.
 */
class RefundCumulativeCapTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * PREMISE, AND THE DEPENDENCY THIS FILE EXISTS TO PIN: exactly one production writer of
     * `order_refunds`, and it refuses a second row per order.
     *
     * The widened `J49`(B) ceiling is payable per refund ROW. If a second row per order ever
     * becomes creatable, every figure below stops being latent — so the guard is asserted here
     * rather than described in prose that cannot fail.
     */
    public function test_premise_only_one_production_writer_creates_a_refund_row_and_it_refuses_a_second(): void
    {
        $writers = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app', \FilesystemIterator::SKIP_DOTS)
        ) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace(dirname(__DIR__, 3), '', $file->getPathname()), '/');
            $source = $this->sourceWithoutComments($relative);

            if (preg_match('/new\s+OrderRefund|OrderRefund::(create|forceCreate|insert)|table\(\s*[\'"]order_refunds[\'"]\s*\)->insert/', $source) === 1) {
                $writers[] = $relative;
            }
        }

        sort($writers);

        $this->assertSame(
            ['app/Http/Controllers/AccountProfileController.php'],
            $writers,
            'GAP-1103 depends on there being exactly ONE creator of order_refunds rows. An extra '
            . 'file here means a second refund row per order may now be creatable, which makes '
            . 'every latent figure in this file live. Found: ' . json_encode($writers)
        );

        $source = $this->sourceWithoutComments('app/Http/Controllers/AccountProfileController.php');

        $this->assertStringContainsString(
            "table('order_refunds')",
            $source,
            'and that writer must still ASK whether a refund already exists for the order'
        );
        $this->assertMatchesRegularExpression(
            '/order_refunds.*\n?.*where\([\'"]order_id[\'"].*\n?.*exists\(\)/',
            $source,
            'the single-writer premise is the `exists()` refusal in order_refund_request(). If the '
            . 'shape has changed, re-measure GAP-1103: the cumulative bound is the only remaining '
            . 'defence and this file must say so.'
        );
    }

    /**
     * THE SHIPPING ARM CANNOT RE-EARN THE RECORDED CHARGE ON A SECOND REFUND — INCLUDING WHEN THE
     * FIRST REFUND DID NOT TICK THE BOX.
     *
     * This is the half `ShippingRefundPolicyTest` could not see, because every case in that file
     * ticked the box on the first refund and the ticking is what zeroed the column.
     */
    public function test_a_second_refund_cannot_be_paid_the_shipping_again_after_an_unticked_first(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $first = $this->acceptedRefund($store, $order);

        $settledFirst = $this->settle($operator, $order->fresh(), $first, '540', false);

        $this->assertSame(540.0, (float) ($settledFirst['amount'] ?? 0),
            'PREMISE: the first refund pays the whole 540.00. Response: ' . json_encode($settledFirst));
        $this->assertSame(20.0, (float) DB::table('orders')->where('id', $order->id)->value('delivery_price'),
            'PREMISE, AND THE WHOLE POINT: an UNTICKED refund leaves orders.delivery_price '
            . 'standing, so the old anti-double-count device — the flag zeroing that column — '
            . 'never fired. If this reads 0.00 the fixture is not driving the shape GAP-1103 is '
            . 'about.');

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['limit'],
            'the whole 540.00 has been paid, so nothing remains payable on this order. 540.00 here '
            . 'is the second full payout GAP-1103 measured at 1080.00 of 540.00 collected.');
        $this->assertSame(540.0, (float) $entitlement['already_refunded'],
            'and the engine SAYS what it subtracted, so a reader can tell "nothing was returned" '
            . 'from "it has all been paid" — opposite facts behind one 0.00');
        $this->assertSame(
            RefundIntegrityService::BOUND_LESS_PRIOR_SETTLEMENTS,
            (string) $entitlement['bound'],
            'keyed on the REASON: a 0.00 bound is also what an unpaid order answers'
        );
        $this->assertSame(20.0, (float) $entitlement['shipping'],
            'THE COMPONENTS ARE REPORTED AS COMPUTED, exactly as boundedByWhatWasPaid() already '
            . 'does: the shipping arm still says the order recorded 20.00 of shipping. It is the '
            . 'BOUND that has taken the prior payout off, so a clamp cannot be mistaken for a '
            . 'different computation.'
        );
    }

    /** AND THE PAYOUT FOLLOWS: a second settlement on a fully refunded order pays nothing. */
    public function test_a_second_settlement_on_a_fully_refunded_order_pays_nothing(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $first = $this->acceptedRefund($store, $order);

        $this->assertSame(540.0, (float) ($this->settle($operator, $order->fresh(), $first, '540', false)['amount'] ?? 0),
            'PREMISE: the first refund pays the whole 540.00');

        $second = $this->acceptedRefund($store, $order);
        $response = $this->settleRaw($operator, $order->fresh(), $second, '540', false);

        $this->assertSame(422, $response->status(),
            'J39: nothing remains payable, so the second refund is REFUSED rather than settled for '
            . '0.00 — a 0.00 "Refunded" row is a settlement claim about money that did not move. '
            . 'Response: ' . $response->getContent());

        $this->assertSame(0.0, (float) DB::table('order_refunds')->where('id', $second)->value('refund_amount'),
            'and nothing was paid out');
        $this->assertSame('Accept', (string) DB::table('order_refunds')->where('id', $second)->value('refund_status'),
            'and the second request did not move to a settled state');

        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('order_id', $order->id)->sum('refund_amount'),
            'THE PROPERTY: the order\'s refunds total exactly what the customer paid, once. '
            . '1080.00 is the defect GAP-1103 records.'
        );
    }

    /**
     * THE CONTROL, and it is what stops every case above passing vacuously: a PARTIAL first refund
     * leaves the remainder payable.
     *
     * A bound that simply refused every second refund would satisfy the two cases above and be
     * wrong — `J1`'s *"Preserve statutory and customer refund rights"* and `J39`'s *"Preserve
     * partial-refund accounting, remaining refundable balance"*.
     */
    public function test_a_partial_first_refund_leaves_the_remainder_payable(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $first = $this->acceptedRefund($store, $order);

        $settledFirst = $this->settle($operator, $order->fresh(), $first, '100', false);

        $this->assertSame(104.0, (float) ($settledFirst['amount'] ?? 0),
            'PREMISE: 100.00 posted, and J39-a completes it with THIS PAYOUT\'S SHARE of the '
            . 'recorded tax -- 4.00 of 20.00 on a 500.00 taxable base, per J49-A. '
            . 'Response: ' . json_encode($settledFirst));

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        /* 420.00 -> 436.00 and 120.00 -> 104.00 [2026-12-03, J49-A]: the first payout now takes
           only its own 4.00 share of the tax instead of all 20.00, so MORE of what was paid
           remains refundable. The case's subject -- that the remainder is payable rather than
           denied -- is unchanged and is stated more strongly. */
        $this->assertSame(436.0, (float) $entitlement['limit'],
            'THE REMAINING BALANCE: 540.00 paid less the 104.00 already settled. A ceiling of '
            . '0.00 here would deny the customer the rest of their money, which is the opposite '
            . 'error and the one a blanket refusal would make.');
        $this->assertSame(104.0, (float) $entitlement['already_refunded']);

        $second = $this->acceptedRefund($store, $order);
        $settledSecond = $this->settle($operator, $order->fresh(), $second, '436', false);

        $this->assertSame(436.0, (float) ($settledSecond['amount'] ?? 0),
            'and the remainder is payable in full. Response: ' . json_encode($settledSecond));
        $this->assertSame(
            540.0,
            (float) DB::table('order_refunds')->where('order_id', $order->id)->sum('refund_amount'),
            'and the two together are exactly what was paid, once'
        );
    }

    /**
     * `GAP-1223` — AND THE SENTENCE THE MERCHANT READS NAMES THE BOUND THAT APPLIED.
     * =============================================================================================
     *
     * The capped-message `match` at the end of `RefundAmonut()` splits its `BASIS_AMOUNT_PAID` arm
     * on `bound === BOUND_PAID_AMOUNT`, with the OTHER side of that branch reading *"reduced to
     * the total recorded for this order"* — written for the historical shapes that have no ledger
     * row (`BOUND_ORDER_TOTAL` and its three siblings), where it is true.
     *
     * `GAP-1103` added a FIFTH source to that column. After a prior settled refund the bound's
     * source is `BOUND_LESS_PRIOR_SETTLEMENTS`, which is neither `BOUND_PAID_AMOUNT` nor an
     * order-total fallback, so the merchant got the order-total sentence — **false twice**: the
     * amount was reduced to what was paid LESS what has already gone back, and the order's
     * recorded total is not the bound at all.
     *
     * MEASURED at the parent commit on the canonical 500/20/20 order, paid 540.00, every line back
     * through the line-return door, a first refund of 100.00 posted (settled 120.00 with the tax
     * completed), then 540.00 posted on a second refund row:
     *
     *     limit 420.00   basis amount_actually_paid   bound bound_less_prior_settled_refunds
     *     capped true    settled 420.00
     *     message "The amount was reduced to the total recorded for this order, which is the most
     *              that can be refunded."      <- the recorded total is 540.00, and 420.00 is not it
     *
     * `GAP-316` is the standing rule that a refusal or a reduction names the cause the merchant can
     * act on. Here there is a remedy — the rest of the money has already been refunded, which they
     * can verify — and the sentence sent them to the order's total instead.
     */
    public function test_the_capped_sentence_names_the_prior_settlements_rather_than_the_order_total(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $first = $this->acceptedRefund($store, $order);

        $this->assertSame(104.0, (float) ($this->settle($operator, $order->fresh(), $first, '100', false)['amount'] ?? 0),
            'PREMISE: 100.00 posted, completed with this payout\'s 4.00 share of the recorded tax (J49-A)');

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BASIS_AMOUNT_PAID,
            (string) $entitlement['basis'],
            'PREMISE: the computed ceiling is above the reduced bound, so the clamp applies and '
            . 'this is the arm whose sentence is under test'
        );
        $this->assertSame(
            RefundIntegrityService::BOUND_LESS_PRIOR_SETTLEMENTS,
            (string) $entitlement['bound'],
            'PREMISE, AND THE WHOLE POINT: the bound\'s source is the cumulative one, which is '
            . 'neither BOUND_PAID_AMOUNT nor an order-total fallback'
        );
        /* 420.00 -> 436.00 [2026-12-03, J49-A]: the first payout takes its own 4.00 share of the
           tax, not all 20.00, so 436.00 of the 540.00 paid is still refundable. The MEASURED
           block above is the defect as it stood at the parent commit and is left as recorded. */
        $this->assertSame(436.0, (float) $entitlement['limit'], 'PREMISE: 540.00 paid less 104.00 settled');

        $second = $this->acceptedRefund($store, $order);
        $settled = $this->settle($operator, Order::find($order->id), $second, '540', false);

        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'PREMISE: the cap must have bitten, or there is no sentence to check. Response: '
            . json_encode($settled));

        $message = (string) ($settled['message'] ?? '');

        $this->assertStringContainsString(
            'less the refunds already settled against it',
            $message,
            'GAP-1223: the sentence must name the prior settlements, which is both the real bound '
            . 'and the one fact the merchant can check. Message: ' . $message
        );
        $this->assertStringNotContainsString(
            'reduced to the total recorded for this order',
            $message,
            'and must NOT name the order\'s recorded total: it is 540.00, the bound is 420.00, and '
            . 'the two are not the same figure for a different reason each time'
        );
    }

    /**
     * `GAP-1223` — THE CONTROL: the arm this one was split off from still says what it said.
     *
     * A FIRST refund that clamps on `paid_amount` — no prior settlement — must keep the
     * `BOUND_PAID_AMOUNT` sentence. Without this, an arm that answered the new sentence for every
     * clamp would satisfy the case above and be wrong for the ordinary one.
     */
    public function test_a_first_clamp_on_what_was_paid_keeps_its_own_capped_sentence(): void
    {
        [$operator, $store] = $this->tenant();

        /* Paid 300.00 of a 540.00 order, so the whole-order ceiling clamps on the ledger. */
        $order = $this->canonicalOrder($store);
        DB::table('store_order_financials')->where('order_id', $order->id)
            ->update(['paid_amount' => 300, 'payment_status' => 'partially_paid']);

        $refundId = $this->acceptedRefund($store, $order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BOUND_PAID_AMOUNT,
            (string) $entitlement['bound'],
            'PREMISE: no prior settlement, so the bound is the ledger figure itself'
        );

        $settled = $this->settle($operator, $order->fresh(), $refundId, '540', false);

        $this->assertTrue((bool) ($settled['capped'] ?? false),
            'PREMISE: the cap bit at 300.00. Response: ' . json_encode($settled));
        $this->assertStringContainsString(
            'what this order records as paid',
            (string) ($settled['message'] ?? ''),
            'THE CONTROL: the J39-b sentence is untouched. Response: ' . json_encode($settled)
        );
    }

    /**
     * AN UNSETTLED REFUND IS NOT SUBTRACTED, which is the other direction the subtraction could be
     * wrong in.
     *
     * `Accept` means a merchant agreed and NO MONEY MOVED — `CompletedRefunds`'s docblock calls
     * that "the sharpest exclusion in the document". Subtracting one would deny a customer a refund
     * that has not been paid.
     */
    public function test_an_approved_but_unsettled_refund_is_not_subtracted(): void
    {
        [, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $this->returnEveryLine($order);

        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'refund_status' => 'Accept', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'x', 'product_refund_id' => json_encode([]),
            'product_refund_price' => 500, 'refund_amount' => 540, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['already_refunded'],
            'an Accept row carries an amount and has paid nothing. Subtracting it would withhold '
            . 'the customer\'s own refund on the strength of a row that says the opposite.');
        $this->assertSame(540.0, (float) $entitlement['limit'],
            'so the ceiling is untouched');
    }

    /**
     * `GAP-1224` — THE SCREEN GOT NO SENTENCE FOR THE NIL CAUSE `GAP-1103` INTRODUCED.
     * =============================================================================================
     *
     * `RefundAmonut()` got a correct new refusal for `BASIS_ALREADY_REFUNDED` — *"This order has
     * already been refunded in full…"*. `OrderRefundController::show()` builds `$refundEntitlement`
     * with flags for only TWO of the three nil bases (`nothing_paid`, `no_recorded_amount`), so a
     * fully refunded order falls through the view's disclosure chain to one of the TAX arms and the
     * merchant reads a sentence about the tax beside a **0.00** ceiling.
     *
     * MEASURED at the parent commit on the canonical 540.00 order, every line back, one settled
     * refund of 540.00: `basis = already_refunded_in_full`, `limit = 0.00`, `tax = 20.00`,
     * `whole_order_returned = true`, `charge_shape = charge_does_not_decompose` — so the rendered
     * sentence was *"This order's goods, shipping and tax do not add up to the amount it records as
     * charged, so no tax is added automatically."* The sentence is about a decomposition nobody
     * asked about; the fact is that there is nothing left to refund.
     *
     * (Which of the tax arms fires depends on `charge_shape`, and `charge_shape` on this population
     * depends on the settled recompute `GAP-1106` records — so the exact wrong sentence is not
     * stable. That is the argument for asserting the RIGHT one is present rather than pinning which
     * wrong one appeared.)
     *
     * Driven over the REAL route: the merchant layout reads `Request::route()`, so a direct `show()`
     * call renders nothing and a screen assertion would pass on an exception.
     */
    public function test_the_screen_says_a_fully_refunded_order_has_nothing_left_rather_than_talking_about_tax(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $first = $this->acceptedRefund($store, $order);

        $this->assertSame(540.0, (float) ($this->settle($operator, $order->fresh(), $first, '540', false)['amount'] ?? 0),
            'PREMISE: the whole 540.00 has been settled');

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BASIS_ALREADY_REFUNDED,
            (string) $entitlement['basis'],
            'PREMISE: this is the basis the screen has no flag for'
        );
        $this->assertSame(0.0, (float) $entitlement['limit'], 'PREMISE: and the ceiling is nil');
        $this->assertGreaterThan(0.0, (float) $entitlement['tax'],
            'PREMISE: the order carries a recorded tax, which is what made a TAX sentence render '
            . 'beside the 0.00 — without it the chain would fall to the generic arm instead');

        $html = $this->screen($operator, $order);

        $this->assertStringContainsString(
            'already been refunded in full',
            $html,
            'GAP-1224: the screen must name the nil cause, which is the same one the server\'s own '
            . 'refusal names. GAP-316\'s rule applies to a disclosure as much as to a refusal.'
        );
        $this->assertStringNotContainsString(
            'no tax is added automatically',
            $html,
            'and must not discuss the tax of an order with nothing left to refund'
        );
        /* REWORDED 2026-12-03 [J49-A]: this is a MUST-NOT-CONTAIN, so leaving the old wording
           here would have been a control that can no longer fail -- the string it names does not
           exist anywhere in the product any more. The needle is the live sentence. */
        $this->assertStringNotContainsString(
            'the tax on the amount being refunded is added automatically',
            $html,
            'in either direction — the other tax arm is the same wrong answer'
        );

        /*
         * AND IN ARABIC, which is CLAUDE.md's standing rule for any UI change: this is a new Blade
         * branch, and a branch nothing renders in both directions is a branch nobody has read. The
         * STRING is pre-existing (it is the server's own refusal) so no translation was invented
         * here; what is asserted is that the new branch resolves it rather than falling back.
         *
         * THE LOCALE IS SET ON THE PRINCIPAL, NOT ON THE CONTAINER. `SetLocate` is appended to the
         * whole `web` group and reads `users.language`, so over the real route an
         * `app()->setLocale('ar')` from the test body is overwritten before the view renders —
         * measured, and it is why this leg first read as a missing translation.
         */
        DB::table('users')->where('id', $operator->id)->update(['language' => 'ar']);
        (new User)->flushCache();

        $arabic = $this->screen($operator, $order);

        $this->assertStringContainsString('تم بالفعل استرداد كامل مبلغ هذا الطلب', $arabic,
            'an Arabic merchant reads the same fact');
        $this->assertStringNotContainsString('already been refunded in full', $arabic,
            'with no English sentence beside it');
    }

    /**
     * `GAP-1224` — THE CONTROL: an order with a live ceiling still gets its tax sentence.
     *
     * A chain that answered the new sentence unconditionally would satisfy the case above and
     * remove the disclosure `J39-a` was written for.
     */
    public function test_the_screen_still_discloses_the_tax_on_an_order_that_can_still_be_refunded(): void
    {
        [$operator, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $this->acceptedRefund($store, $order);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(540.0, (float) $entitlement['limit'],
            'PREMISE: nothing has been settled, so the whole ceiling stands');

        $html = $this->screen($operator, $order);

        /* REWORDED 2026-12-03 [J49-A, `F5`/`F6`]: the hint said *"the tax recorded on the order
           is added"*, which over-states a partial payout now that the tax is a SHARE -- and the
           third independent financial review established the partial payout is the ORDINARY path,
           the posted figure coming from the shopper's own stored `product_sub_total`. The control
           this case is making is unchanged: the disclosure is present for an order that can still
           be paid, and absent once it cannot. */
        $this->assertStringContainsString(
            'the tax on the amount being refunded is added automatically',
            $html,
            'THE CONTROL: J39-a\'s own disclosure is untouched for an order that can still be paid'
        );
        $this->assertStringNotContainsString(
            'already been refunded in full',
            $html,
            'and the new sentence does not appear where it is false'
        );
    }

    /**
     * ANOTHER STORE'S REFUND ROWS DO NOT REDUCE THIS ORDER'S CEILING.
     *
     * `OrderRefund` IS one of the eleven models `config/tenancy.php` really scopes, and this read
     * drops that scope deliberately (`withoutGlobalScopes()`) because `null_tenant => 'open'` means
     * the scope contributes nothing for a principal that resolves no tenant. So the predicate
     * written here is the only tenant control on the query, and it is asserted rather than assumed.
     */
    public function test_the_subtraction_is_scoped_to_the_orders_own_store(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $order = $this->canonicalOrder($storeA);
        $this->returnEveryLine($order);

        /* A settled refund of store B's, planted against store A's order id. */
        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'refund_status' => 'Refunded', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'x', 'product_refund_id' => json_encode([]),
            'product_refund_price' => 500, 'refund_amount' => 540, 'store_id' => $storeB->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entitlement = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $entitlement['already_refunded'],
            'a foreign tenant\'s row must not reduce this store\'s ceiling: that is a cross-tenant '
            . 'write-down of one merchant\'s money by another');
        $this->assertSame(540.0, (float) $entitlement['limit']);
    }

    /**
     * `GAP-1225` — THE SUBTRACTION MUST NOT OVERWRITE THE *"NOTHING WAS PAID"* CAUSE.
     * =============================================================================================
     *
     * `boundedByWhatWasPaid()`'s FIRST arm tests `$boundSource === BOUND_NOTHING_PAID` — the
     * fail-closed half of `J39`-b, whose refusal tells the merchant to record the payment.
     * `lessWhatIsAlreadyRefunded()` runs BEFORE it and rewrites the source to
     * `BOUND_LESS_PRIOR_SETTLEMENTS` whenever a settled refund row exists, so the nil-payment cause
     * was replaced by *"this order has already been refunded in full"*.
     *
     * NO MONEY IS AT STAKE — both arms answer a 0.00 ceiling and both refuse — so this is `GAP-316`
     * and nothing more: the two refusals name different remedies, and the one the merchant can act
     * on (record the payment) was the one that disappeared. The subtraction also changes no figure
     * on this path: `max(0.0, 0.00 − anything)` is 0.00.
     *
     * REACHABILITY, STATED RATHER THAN CLAIMED: this needs a settled refund row on an order whose
     * ledger records nothing collected, which no shipped chain produces in that order (the
     * cumulative bound would have refused the settlement). It is a data-consistency shape, and the
     * conservative answer is to leave the more fundamental fact standing.
     *
     * THE FIXTURE FLUSHES THE MODEL CACHE ON PURPOSE, AND THAT IS ITS OWN SMALL FINDING.
     * `lessWhatIsAlreadyRefunded()` sums through `OrderRefund`, which is `Cachable`. MEASURED: with
     * the aggregate warmed by an earlier Eloquent read of 0, a raw `DB::table('order_refunds')
     * ->insert()` leaves the Eloquent sum at **0** while the table reads **100.00** — so a test
     * that warms the cache and then plants a row raw measures the cache, not the predicate. The
     * flush is what makes the premise below true.
     */
    public function test_a_prior_settlement_does_not_replace_the_nothing_was_paid_cause(): void
    {
        [, $store] = $this->tenant();
        $order = $this->canonicalOrder($store);
        $this->returnEveryLine($order);

        /* The `J39`-b shape: the ledger has a row and it records nothing collected. */
        DB::table('orders')->where('id', $order->id)->update(['payment_status' => 'Unpaid']);
        DB::table('store_order_financials')->where('order_id', $order->id)
            ->update(['paid_amount' => 0, 'payment_status' => 'unpaid']);
        (new Order)->flushCache();

        $before = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(
            RefundIntegrityService::BASIS_NOTHING_PAID,
            (string) $before['basis'],
            'PREMISE: with no prior refund this order answers the nil-payment cause'
        );

        DB::table('order_refunds')->insert([
            'order_id' => $order->id, 'refund_status' => 'Refunded', 'refund_reason' => 'Other',
            'custom_refund_reason' => 'x', 'product_refund_id' => json_encode([]),
            'product_refund_price' => 500, 'refund_amount' => 100, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\OrderRefund)->flushCache();

        $this->assertSame(
            100.0,
            (float) DB::table('order_refunds')->where('order_id', $order->id)
                ->where('refund_status', 'Refunded')->sum('refund_amount'),
            'PREMISE: the row really is there, read raw'
        );

        $after = app(RefundIntegrityService::class)->refundEntitlementLimit(
            DB::table('orders')->where('id', $order->id)->first()
        );

        $this->assertSame(0.0, (float) $after['limit'],
            'PREMISE: both answers refuse, so no money depends on which cause is named');
        $this->assertSame(
            RefundIntegrityService::BASIS_NOTHING_PAID,
            (string) $after['basis'],
            'GAP-1225: the nil-payment cause survives. `already_refunded_in_full` here tells a '
            . 'merchant the money has gone back when the ledger says none ever arrived, and '
            . 'withholds the one remedy they have.'
        );
        $this->assertSame(
            RefundIntegrityService::BOUND_NOTHING_PAID,
            (string) $after['bound'],
            'and the bound still names the ledger row rather than a subtraction that changed '
            . 'nothing: max(0.00 - 100.00, 0.00) is the same 0.00'
        );
        $this->assertSame(100.0, (float) $after['already_refunded'],
            'while the prior settlement is still REPORTED, so a reader loses no information — the '
            . 'same posture boundedByWhatWasPaid() takes for the components it does not rewrite'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        [, $store] = $this->makeTenant();
        $operator = $this->makePlatformAdmin([
            'current_store' => $store->id,
            'plan_id' => $this->planWithShipping()->id,
        ]);

        DB::table('order_refund_settings')->insert([
            'name' => 'shiping_deduct', 'is_active' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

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

        return [$operator, $store];
    }

    private function planWithShipping(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Shipping plan ' . $this->uniqueFixtureRef(),
            'price' => 0, 'duration' => 'Lifetime',
            'themes' => json_encode(['stylique']), 'storage_limit' => '1000',
            'shipping_method' => 'on', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    private function canonicalOrder(Store $store): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id, 'is_guest' => 0, 'delivered_status' => 1,
            /*
             * `J57` -- AN EXPLICIT PREPAID `payment_type`. THIS WAS `'cod'`, AND IT WAS `cod` ONLY
             * BECAUSE `makeOrder()` DEFAULTS TO IT.
             *
             * A cash-on-delivery order whose collection nobody has recorded now credits no wallet
             * and writes an UNPAID financial record at creation -- `CodSettlementRule::
             * refusalForCredit()`, read in `OrderFinancialService::createForOrder()`, which is the
             * owner's `J57` ruling applied to the creation door. Since `J39-b` the refund bound is
             * `store_order_financials.paid_amount`, so on a `cod` fixture every ceiling in this
             * file would read the shipping figure alone and every case would measure the COD gate
             * rather than its own subject.
             *
             * NAMING THE TYPE IS A STRENGTHENING, not an accommodation: these cases are about what
             * a PAID order may have refunded, and the fixture now says so instead of relying on a
             * default that means something else.
             *
             * `'pos'` AND NOT A GATEWAY TYPE, AND A FIRST ATTEMPT WITH `'stripe'` WAS RED -- which
             * is the measurement that chose this value. `cod` is in
             * `RefundIntegrityService::OFFLINE_PAYMENT_TYPES`, so a refund of one SETTLES with no
             * gateway call ("Refunded"), and a gateway type answers "Accept" with the money not
             * yet returned. `'pos'` is in BOTH that list and
             * `PaymentVerificationService::OFFLINE_PAYMENT_TYPES` -- a counter sale is cash handed
             * back at the counter -- so it preserves every behaviour this file measures and changes
             * only the one thing that must change: it is not cash on delivery. Its own docblock in
             * `CodAssertedPaidAtCreationTest` records it as the already-approved vocabulary for a
             * settled off-gateway sale, so nothing is invented here either.
             */
            'payment_type' => 'pos', 'payment_status' => 'Paid',
            'product_price' => 500, 'delivery_price' => 20, 'tax_price' => 20,
            'coupon_price' => 0, 'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    private function returnEveryLine(Order $order): void
    {
        foreach ([501, 502] as $productId) {
            if ((int) ($this->lineFor($order, $productId)['return'] ?? 0) === 1) {
                continue;
            }

            $this->assertSame('success', Order::product_return([
                'product_id' => $productId, 'variant_id' => 0, 'order_id' => $order->id,
            ])['status'], 'PREMISE: the line-return door must accept both lines');
        }
    }

    /** @return array<string, mixed> */
    private function lineFor(Order $order, int $productId): array
    {
        $lines = (array) json_decode(
            (string) DB::table('orders')->where('id', $order->id)->value('product_json'), true
        );

        foreach ($lines as $line) {
            if (is_array($line) && (int) ($line['product_id'] ?? 0) === $productId) {
                return $line;
            }
        }

        return [];
    }

    private function acceptedRefund(Store $store, Order $order): int
    {
        $this->returnEveryLine($order);

        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => 'Accept',
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'x',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => 'P', 'quantity' => 3],
                ['product_refund_id' => 502, 'return_price' => 'P', 'quantity' => 2],
            ]),
            'product_refund_price' => 500,
            'refund_amount' => 0,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function settle(User $as, Order $order, int $refundId, string $amount, bool $tickShipping): array
    {
        $response = $this->settleRaw($as, $order, $refundId, $amount, $tickShipping);

        $this->assertSame(200, $response->status(),
            'PREMISE: the settlement door must have been reached. Response: ' . $response->getContent());

        return (array) json_decode((string) $response->getContent(), true);
    }

    /** The merchant's refund screen over its real route, which is the only way the layout renders. */
    private function screen(User $as, Order $order): string
    {
        $response = $this->actingAs($as->fresh(), 'web')
            ->get('/refund-request/' . \Illuminate\Support\Facades\Crypt::encrypt($order->id));

        $this->assertSame(200, $response->status(),
            'PREMISE: the refund screen must render. `show()` catches every throwable and '
            . 'redirects with "Something Went wrong.", so a broken fixture reads as an absent '
            . 'sentence in both directions.');

        $html = (string) $response->getContent();

        /* The block's own marker rather than one of its labels: every label is translated, so an
           English premise would fail on the Arabic leg for a reason that has nothing to do with
           what is being measured. */
        $this->assertStringContainsString('data-ss-refund-breakdown', $html,
            'PREMISE: and the entitlement block must be on it, so a missing sentence is a decision '
            . 'the chain made rather than a block that did not render at all.');

        return $html;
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
}
