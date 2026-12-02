<?php

namespace Tests\Feature\Marketing;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-006` — THE TWO REVERSAL DOORS THE `J37` REMEDIATION LEFT OPEN, BOTH MONEY OUT FOR MONEY NOT IN.
 * =================================================================================================
 *
 * Found by an independent review of the `J37` referral remediation, which closed the reversal gap
 * for three columns and missed a fourth, and moved the EARN onto a column whose reverse transition
 * nothing handled. Both are the defect class that remediation was remediating, and no test in that
 * diff covered either.
 *
 * -------------------------------------------------------------------------------------------------
 * FINDING 1 — THE LINE-LEVEL RETURN REVERSES NOTHING, AND IT IS THE RETURN THAT MOVES THE MONEY
 * -------------------------------------------------------------------------------------------------
 *
 * There were exactly three reversal call sites in `app/`, and every one of them keys on a column
 * `Order::product_return()` does not write:
 *
 *   `OrderObserver::reverseReferralRewardIfSettled()`   `wasChanged('delivered_status')`
 *   `OrderObserver::reverseOnAnApprovedReturn()`        `wasChanged('return_status')` AND value 2
 *   `OrderRefundObserver::updated()`                    `wasChanged('refund_status')` AND `Refunded`
 *
 * `Order::performProductReturn()`'s final write is a transaction over `product_json`,
 * `return_price`, `final_price` and `save()`. Measured here with the tokeniser rather than quoted
 * ({@see test_the_premise_the_line_level_return_writes_neither_status_column}): `return_status`
 * occurs **zero** times in that method and `delivered_status` is only READ, as the `!= 1`
 * precondition. So none of the three triggers fired, and the full commission — computed from the
 * PRE-RETURN `final_price` recorded in `affiliate_transactions` — stayed on the referrer's balance
 * while the goods went back on the shelf and the order's value fell to as little as zero.
 *
 * THE ASYMMETRY WAS EXPLICIT IN THE REMEDIATION'S OWN TEXT. `ReferralRewards::grant()`'s guard
 * comment says of `SettledOrderRule` that it *"covers both readings of 'returned' for free:
 * `delivered_status` in {2, 3} AND `return_price > 0`, the LINE-level return that leaves
 * `delivered_status` at 1 and is the one that moves the money."* The GRANT covered both readings;
 * the REVERSAL covered one.
 *
 * REACHABLE BY THE OWNING SHOPPER, with the Sanctum token self-registration mints:
 * `POST api/{slug}/product-return` -> `Api\ApiController::product_return()`, whose `GAP-277`
 * docblock records that the shopper's own return journey is deliberately left open there. The same
 * route is reached by a `Manage Order` holder and by the operator. Driven over HTTP below.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE TRAP IN THE OBVIOUS KEY, WHICH THE REMEDIATION HAD ALREADY NAMED IN THE OTHER DIRECTION
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderController::order_return_request()` writes `return_price = final_price` **on approve AND on
 * reject**, both in ONE save together with `return_status` — measured, not quoted
 * ({@see test_the_premise_the_merchant_approval_moves_both_columns_in_one_save}). So a limb keyed on
 * `wasChanged('return_price')` alone resurrects exactly the defect `reverseOnAnApprovedReturn()`
 * exists to avoid: a commission taken back for a return the merchant REFUSED, while the shopper
 * keeps the goods and the merchant keeps the money.
 *
 * THE LIMB THEREFORE REFUSES A SAVE THAT ALSO MOVED `return_status`, which hands the whole
 * approve/reject decision to the limb that already owns it, and it keys on the TRANSITION INTO a
 * return (the original was not positive, the new value is) rather than on any movement of the
 * column. The second half matters because a REFUSED return leaves a positive `return_price` with
 * the commission correctly intact and nothing reversed, so a later save that moved the column again
 * on such a row would debit the referrer for a return the merchant declined — and `reverse()`'s own
 * idempotence cannot mask that, because no reversal has happened yet.
 * {@see test_a_later_rewrite_of_the_return_price_does_not_reverse_a_refused_return}.
 *
 * A THIRD WRITER OF THE COLUMN EXISTS AND ITS REACH IS STATED NARROWLY. A census of `return_price`
 * across `app/` with comments stripped finds `order_return_request()`, `performProductReturn()` and
 * `StoreCurrencyConversionService`, which rewrites `$order->return_price` for every order of a
 * store on a currency change with no `return_status` in the save. **Measured: it cannot reach the
 * hazard today** — its query selects `payment_type = 'cod'` AND `delivered_status = 0`, and a line
 * return requires `delivered_status == 1`, so every order it touches carries 0.00 and converting
 * zero changes nothing. Named as the shape a future writer will have, not claimed as live.
 *
 * -------------------------------------------------------------------------------------------------
 * FINDING 2 — THE GRANT HANGS ON THE TRANSITION INTO SETTLED; NOTHING REVERSED THE TRANSITION OUT
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderFinancialService` has BOTH arms — `markFinancialAsPaid()` and `markFinancialAsUnpaid()` —
 * so the MERCHANT's own wallet credit is walked back when an order stops being paid. The referral
 * path had only the first shape: `OrderObserver::updated()` granted after
 * `wasChanged('payment_status')` and nothing reversed. `grant()`'s `$already` predicate means a
 * re-`Paid` cannot re-grant, so the asymmetry was one-way: **granted once, never taken back.**
 *
 * REACHABLE BY A `Manage Order` HOLDER OR THE OPERATOR on `POST order-payment-status`
 * (`UpdateOrderPaymentStatusRequest::PAYMENT_STATUSES` is `['Paid','Unpaid']`): mark a COD order
 * Paid, the commission is credited; the cash turns out never to have been collected, set it back to
 * Unpaid, `markFinancialAsUnpaid()` walks the merchant's credit back and the referrer keeps the
 * money. Same on the admin API twin `Api\DashboardController::updateStatus()`. The abusive reading
 * is the same two requests with a referrer account the actor controls — registration is open,
 * `customers.email` is unique per store only, and the self-referral check compares the buyer row's
 * own `affiliate_code`, which is row identity rather than person identity.
 *
 * NOT reachable by the assigned courier: `Api\DashboardController::statusChange()` writes
 * `delivered_status` only, and `updateStatus()` requires `$actor instanceof User` plus
 * `Gate::allows('updateStatus', $order)`. The review raised and withdrew that case on measurement
 * and it is not re-raised here.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT FINDING 2's FIX DECIDES, SAID OUT LOUD RATHER THAN LEFT TO BE REDISCOVERED — `J382`
 * -------------------------------------------------------------------------------------------------
 *
 * A `Paid -> Unpaid -> Paid` sequence now reverses and does **not** re-grant, because
 * `$already` keys on the `affiliate_transactions` row and `MKT-005`'s log deliberately keeps a
 * reversed row. So a merchant who corrects a mis-click costs the referrer their commission
 * permanently. That is a monetary policy the recovered plan does not give — it names the MECHANISM
 * and leaves every value open, and `J37` says *"Do not invent monetary reward policies."*
 *
 * THE OTHER READING WAS BUILT AND REFUSED, AND THE REASON IS THE WHOLE POINT. Keying `$already` on
 * *"a grant exists that has not been reversed"* keeps `Paid -> Unpaid -> Paid` paying and looks
 * strictly better — and it opens a NEW money-out door one case along: `SettledOrderRule` reads
 * `delivered_status` and `return_price`, and a REFUNDED order moves NEITHER
 * (`OrderRefundController`'s settlement writes `product_price` and `final_price`), so a refunded
 * order later marked Paid would re-grant a commission on money that had gone back. Creating the
 * defect this file exists to close, in the fix for it, is not a trade worth making. The
 * conservative direction is taken, the question is lodged as `J382` with this measurement, and
 * {@see test_settling_unsettling_and_re_settling_reverses_once_and_does_not_re_grant} pins it so
 * the choice is visible rather than implied.
 */
final class ReferralReversalCoversTheLineReturnAndTheUnsettledPaymentTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const PERCENTAGE = 10;

    /** The order total, so the commission is 25.00 — the figure every sibling referral file uses. */
    private const ORDER_TOTAL = 250.0;

    /** The one returnable line's own `final_price`, smaller than the total so a return is partial. */
    private const LINE_TOTAL = 90.0;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        /*
         * `XSS::handle()`'s updater gate sends a `super admin` to `LaravelUpdater::welcome` under
         * `RefreshDatabase`, and the panel door below is driven as the operator over HTTP.
         */
        $this->satisfyUpdaterGate();
    }

    /*
     * =============================================================================================
     * THE PREMISES — without these the cases below pass against doors they never reached
     * =============================================================================================
     */

    /**
     * THE LINE-LEVEL RETURN WRITES NEITHER STATUS COLUMN, WHICH IS THE WHOLE OF FINDING 1.
     *
     * Asserted over the method's own source with comments dropped BY TOKEN TYPE, because this
     * file's prose names both columns repeatedly and a text search cannot tell prose from code —
     * CLAUDE.md records eight instances of exactly that, and `Order::performProductReturn()` is
     * itself one of the most heavily commented methods in the repository.
     *
     * `delivered_status` is asserted as READ-ONLY rather than absent: the method opens with
     * `if ($Order->delivered_status != 1)`, which is a precondition and not a write.
     */
    public function test_the_premise_the_line_level_return_writes_neither_status_column(): void
    {
        $body = $this->bodyOf('app/Models/Order.php', 'performProductReturn');

        $this->assertStringContainsString(
            'return_price = SetNumber',
            $body,
            'PREMISE FAILED: `performProductReturn()` no longer writes `return_price`, so the limb '
            . 'this file pins is keyed on a column the method has left. Re-measure what it writes '
            . 'before re-pointing the observer.'
        );

        $this->assertSame(
            0,
            substr_count($body, 'return_status'),
            'the line-level return now mentions `return_status`. If it ASSIGNS it, the merchant '
            . 'approval hook reaches this route after all and the `return_price` limb is '
            . 'redundant; if it only reads it, say which and narrow this assertion. Either way '
            . 'somebody has to look, because the reversal is wired on the assumption that it does '
            . 'not.'
        );

        $this->assertStringContainsString(
            '$Order->delivered_status != 1',
            $body,
            'PREMISE FAILED: the delivered precondition is gone, so this method is no longer the '
            . 'post-delivery line return this file is about.'
        );

        $this->assertSame(
            0,
            preg_match('/->delivered_status\s*=[^=]/', $body),
            'the line-level return now ASSIGNS `delivered_status`, so '
            . '`reverseReferralRewardIfSettled()` may already reach it and the new limb should be '
            . 're-measured rather than kept.'
        );
    }

    /**
     * THE MERCHANT APPROVAL MOVES `return_price` AND `return_status` IN ONE SAVE — ON REJECT TOO.
     *
     * This is the premise that makes the new limb's `return_status` refusal load-bearing rather
     * than decorative: if the two columns moved in SEPARATE saves, the reject would reach the
     * `return_price` limb on the save that carried only the money column, and keying on
     * `return_status` would not protect it.
     *
     * MEASURED FROM THE EVENT, not from the source: an `eloquent.updated` listener records
     * `getChanges()` for every save the real handler performs.
     */
    public function test_the_premise_the_merchant_approval_moves_both_columns_in_one_save(): void
    {
        [, , , $row] = $this->aRewardedOrder();

        $saves = $this->recordOrderSaves(function () use ($row): void {
            $this->callReturnRequest($row->id, 3);
        });

        $this->assertCount(
            1,
            $saves,
            'PREMISE FAILED: the merchant return approval performed ' . count($saves) . ' order '
            . 'saves rather than one, so "both columns in one save" is no longer the shape the '
            . '`return_status` refusal depends on. If `return_price` now moves on a save of its '
            . 'own, the reject reaches the new limb and it must be keyed differently.'
        );

        $moved = array_keys($saves[0]);

        foreach (['return_price', 'return_status'] as $column) {
            $this->assertContains(
                $column,
                $moved,
                'PREMISE FAILED: the REJECT arm no longer moves `' . $column . '`. Columns this '
                . 'save moved: ' . implode(', ', $moved) . '. The `return_status` refusal in the '
                . 'new limb depends on both moving together.'
            );
        }
    }

    /**
     * THE ORIGINAL `payment_status` IS STILL THE OLD VALUE INSIDE THE `updated` OBSERVER.
     *
     * HOW THIS WAS DETERMINED, AND WHY IT IS ASSERTED RATHER THAN REASONED.
     * `OrderRefundController::recordRefundAction()`'s docblock warns that
     * `$refund->getOriginal('refund_status')` is *the NEW value by the time this runs*, because
     * `Model::save()` calls `finishSave()` and that calls `syncOriginal()`. That is true for a
     * caller which reads the model AFTER `save()` has returned. An `updated` observer is not such a
     * caller: `performUpdate()` fires the event BEFORE `finishSave()`, so the original is still the
     * pre-write value there. Two readings, opposite answers, and the difference decides whether
     * Finding 2's limb can see a transition at all — so it is measured on the real event.
     *
     * AND `getRawOriginal()` IS THE ONE THE FIX USES, which is a second, independent reason:
     * `getOriginal()` runs `(new static)->setRawAttributes($this->original)` and resolves the value
     * through the cast and accessor pipeline, while `getRawOriginal()` is `Arr::get` over the
     * original bag. `OrderObserver` already reads `getAttributes()` rather than `$order->column`
     * for exactly this reason — its own `created()` docblock records a `LogicException` thrown from
     * inside a catch block when Eloquent's accessor fell through to the RELATIONSHIP resolver for a
     * name that was not a loaded column. The raw bag has no such fallback. Both are asserted here
     * so a framework change that moves `syncOriginal()` earlier says so instead of silently turning
     * Finding 2's limb off.
     */
    public function test_the_premise_the_observer_reads_the_pre_save_payment_status(): void
    {
        [, , , $row] = $this->aRewardedOrder();

        $seen = [];

        Event::listen('eloquent.updated: ' . Order::class, function (Order $order) use (&$seen): void {
            $seen[] = [
                'raw_original' => $order->getRawOriginal('payment_status'),
                'original' => $order->getOriginal('payment_status'),
                'attribute' => $order->getAttributes()['payment_status'] ?? null,
                'was_changed' => $order->wasChanged('payment_status'),
            ];
        });

        $order = Order::query()->findOrFail($row->id);
        $order->payment_status = 'Unpaid';
        $order->save();

        $this->assertCount(1, $seen, 'PREMISE FAILED: the updated event did not fire once.');

        $this->assertSame('Paid', $seen[0]['raw_original'],
            'PREMISE FAILED: `getRawOriginal()` no longer answers the PRE-SAVE value inside an '
            . '`updated` observer, so Finding 2\'s limb cannot see a transition out of settled at '
            . 'all and the fix is silently dead. `syncOriginal()` has moved ahead of '
            . '`fireModelEvent(\'updated\')`; re-measure before trusting any original here.');

        $this->assertSame('Paid', $seen[0]['original'],
            'PREMISE FAILED: `getOriginal()` and `getRawOriginal()` now disagree inside the '
            . 'observer. The fix uses the raw bag deliberately, but a disagreement means one of '
            . 'them is reading through a cast or an accessor that did not exist when this was '
            . 'measured, and the reason for the choice should be re-read.');

        $this->assertSame('Unpaid', $seen[0]['attribute']);
        $this->assertTrue($seen[0]['was_changed']);
    }

    /*
     * =============================================================================================
     * FINDING 1 — THE LINE-LEVEL RETURN, ON THE DOOR THE SHOPPER ACTUALLY REACHES
     * =============================================================================================
     */

    /**
     * A LINE-LEVEL RETURN THROUGH THE STOREFRONT DOOR REVERSES THE COMMISSION.
     *
     * Driven over HTTP as the OWNING SHOPPER with the token self-registration mints, which is the
     * cheapest reachable form of the defect: no permission, no privilege, one POST.
     */
    public function test_a_line_level_return_through_the_storefront_door_reverses_the_commission(): void
    {
        [$store, $referrer, $buyer, $row, $product] = $this->aRewardedOrder();

        $response = $this->productReturn($store, $row->id, $product->id, $buyer);

        $response->assertStatus(200);

        $this->assertSame(
            1,
            (int) $response->json('status'),
            'PREMISE FAILED: the return door refused this request ("'
            . (string) $response->json('message') . '"), so "the commission was taken back" would '
            . 'be satisfied by a request that never reached `Order::product_return()`.'
        );

        $this->assertGreaterThan(
            0.0,
            (float) DB::table('orders')->where('id', $row->id)->value('return_price'),
            'PREMISE FAILED: the return wrote no `return_price`, so the column the new limb keys '
            . 'on never moved and this case cannot distinguish the fix from its absence.'
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'goods went back on the shelf, the order value fell, and the referrer kept a '
            . 'commission sized on the PRE-RETURN total. `MKT-006` is «عكس المكافآت عند الإلغاء '
            . 'والاسترداد» and this is a return that was not reversed: '
            . '`Order::performProductReturn()` writes `product_json`, `return_price` and '
            . '`final_price`, and all three reversal triggers key on `delivered_status`, '
            . '`return_status` or `refund_status`.'
        );

        $reversal = AuditLog::query()
            ->where('action', ReferralRewards::REVERSED)
            ->where('subject_id', $row->id)
            ->first();

        $this->assertNotNull($reversal, 'and the reversal left no record');

        $this->assertSame(
            'returned',
            (string) (((array) $reversal->new_values)['reason'] ?? ''),
            'the trail does not say what settled the order, so a reader cannot tell this reversal '
            . 'from a cancellation'
        );

        $this->assertSame(
            25.0,
            (float) (((array) $reversal->new_values)['recovered'] ?? 0),
            'the whole commission was not recovered'
        );
    }

    /**
     * RETURNING TWO LINES OF ONE ORDER REVERSES ONCE.
     *
     * The trail count and not only the balance: the clamp holds the balance at zero whatever
     * happens, so a missing idempotence guard would be invisible to a balance assertion on a
     * referrer who has earned exactly one commission.
     */
    public function test_returning_two_lines_of_one_order_reverses_once(): void
    {
        [$store, $referrer, $buyer, $row, $product, $second] = $this->aRewardedOrder(twoLines: true);

        $this->productReturn($store, $row->id, $product->id, $buyer)->assertStatus(200);
        $this->productReturn($store, $row->id, $second->id, $buyer)->assertStatus(200);

        $this->assertSame(0.0, $this->balanceOf($referrer));

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::REVERSED)
                ->where('subject_id', $row->id)
                ->count(),
            'the commission was taken back twice. On a referrer who had earned more than this one '
            . 'commission the second debit is real money, and the clamp at zero is why a balance '
            . 'assertion alone cannot see it.'
        );
    }

    /**
     * A REJECTED RETURN REQUEST STILL REVERSES NOTHING — the trap, driven on the real handler.
     *
     * `order_return_request()` writes `return_price = final_price` on the REJECT arm as well, in
     * the same save as `return_status = 3`. Without the `return_status` refusal in the new limb
     * this is a commission taken back for a return the merchant declined, while the shopper keeps
     * the goods and the merchant keeps the money — which is the defect
     * `reverseOnAnApprovedReturn()` was written to avoid, reintroduced one column along.
     */
    public function test_a_rejected_return_request_still_reverses_nothing(): void
    {
        [, $referrer, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, 3);

        $this->assertGreaterThan(
            0.0,
            (float) DB::table('orders')->where('id', $row->id)->value('return_price'),
            'PREMISE FAILED: a REJECTED return no longer writes `return_price`, so this case no '
            . 'longer drives the trap it exists for and the `return_status` refusal in the new '
            . 'limb is untested.'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a REFUSED return took the commission back. The merchant declined it, so the goods and '
            . 'the money both stayed where they were — and `return_price` is written on the '
            . 'rejection arm too, which is exactly why that column alone cannot be the key.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists()
        );
    }

    /**
     * A LATER REWRITE OF `return_price` DOES NOT REVERSE A RETURN THE MERCHANT **REFUSED**.
     *
     * THIS CASE IS THE REJECT TRAP AT ONE REMOVE, AND ITS FIRST FORM WAS VACUOUS — which is worth
     * recording because the first form looked like the obvious test and the mutation that should
     * have killed it SURVIVED. It took an order that had already been returned AND already
     * reversed, moved `return_price` again, and asserted the reversal count did not grow: a
     * property `reverse()`'s own `REVERSED`-trail idempotence satisfies whether or not the
     * transition guard exists. The guard was untested by the case written for it.
     *
     * THE STATE THAT SEPARATES THEM IS A POSITIVE `return_price` WITH NO REVERSAL BEHIND IT, and
     * `OrderController::order_return_request()`'s REJECT arm produces exactly that: it writes
     * `return_price = final_price` and `return_status = 3` without reducing `final_price`, and the
     * commission correctly stays. Any LATER save that moves the column again on such a row then
     * debits the referrer for a return the merchant DECLINED — the shopper has no goods, the
     * merchant has the money — and `reverse()`'s own idempotence cannot mask it, because no
     * reversal has happened yet.
     *
     * The later move is driven on the model directly, and what it stands in for is said rather than
     * implied: the third writer of this column, `StoreCurrencyConversionService`, has exactly this
     * shape (it rewrites `return_price` with no `return_status` in the save) and **cannot reach
     * this state today**, because its query takes only `payment_type = 'cod'` orders at
     * `delivered_status = 0` and a return needs `delivered_status == 1`. So this case pins the
     * observer's KEYING against the shape, not that writer's reachability — the honest claim, and
     * the one the guard is actually for.
     */
    public function test_a_later_rewrite_of_the_return_price_does_not_reverse_a_refused_return(): void
    {
        [, $referrer, , $row] = $this->aRewardedOrder();

        $this->callReturnRequest($row->id, 3);

        $refused = (float) DB::table('orders')->where('id', $row->id)->value('return_price');

        $this->assertGreaterThan(
            0.0,
            $refused,
            'PREMISE FAILED: the REJECT arm no longer leaves a positive `return_price`, so this '
            . 'case cannot build "a return the merchant refused" and measures nothing.'
        );

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'PREMISE FAILED: the rejection itself reversed the commission, which is the sibling '
            . 'case\'s defect rather than this one\'s.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists(),
            'PREMISE FAILED: a reversal has already happened, so `reverse()`\'s own idempotence '
            . 'would satisfy the assertion below whatever the observer does.'
        );

        /* The shape a store currency change produces: `return_price` moves, `return_status` does not. */
        $order = Order::query()->findOrFail($row->id);
        $order->return_price = $refused * 5;
        $order->save();

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a later rewrite of `return_price` — the shape `StoreCurrencyConversionService` '
            . 'produces for every order of a store — took the commission back for a return the '
            . 'merchant had REFUSED. "The column moved" is not "a return happened": the limb must '
            . 'key on the TRANSITION into a return, because a row that was already a return (or '
            . 'already a refused one) is not becoming one now.'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists(),
            'and no reversal was recorded'
        );
    }

    /*
     * =============================================================================================
     * FINDING 2 — THE TRANSITION OUT OF SETTLED, ON THE PANEL DOOR
     * =============================================================================================
     */

    /**
     * UNSETTLING A PAID ORDER THROUGH THE PANEL DOOR REVERSES THE COMMISSION.
     *
     * Both requests go through `POST order-payment-status`, the route a merchant's own order screen
     * posts to, so the grant and the reversal are both driven by the product rather than by a model
     * save this file performs.
     */
    public function test_unsettling_a_paid_order_through_the_panel_door_reverses_the_commission(): void
    {
        [$store, $referrer, , $row] = $this->anUnpaidOrderWithAReferral();

        $this->loginPlatformOperator($store);

        $this->postPaymentStatus($row->id, 'Paid')->assertStatus(200);

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'PREMISE FAILED: settling the order through the real door credited no commission, so '
            . 'every "it was taken back" assertion below is satisfied by a balance that was always '
            . 'zero.'
        );

        $this->postPaymentStatus($row->id, 'Unpaid')->assertStatus(200);

        $this->assertSame(
            'Unpaid',
            (string) DB::table('orders')->where('id', $row->id)->value('payment_status'),
            'PREMISE FAILED: the second request did not un-settle the order, so this case measures '
            . 'nothing.'
        );

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the order stopped being paid and the referrer kept the commission. '
            . '`OrderFinancialService` has BOTH arms — `markFinancialAsPaid()` and '
            . '`markFinancialAsUnpaid()` — so the MERCHANT\'s wallet credit is walked back here; '
            . 'the referral path had only the first shape, so it was granted once and never taken '
            . 'back. The abusive reading is these same two requests with a referrer account the '
            . 'actor controls.'
        );

        $reversal = AuditLog::query()
            ->where('action', ReferralRewards::REVERSED)
            ->where('subject_id', $row->id)
            ->first();

        $this->assertNotNull($reversal, 'and the reversal left no record');

        $this->assertSame(
            'unpaid',
            (string) (((array) $reversal->new_values)['reason'] ?? ''),
            'the trail does not say the order stopped being paid, so a reader cannot tell this '
            . 'reversal from a cancellation or a return'
        );
    }

    /**
     * AN ORDER THAT STAYS SETTLED REVERSES NOTHING, even when `payment_status` moves.
     *
     * `SETTLED_PAYMENT_STATUSES` holds four spellings, so `Paid -> Completed` is a real transition
     * of the column between two settled readings. A limb keyed on "the column moved" rather than on
     * "it left the settled set" would take the commission back here, from a referrer whose referral
     * completed perfectly.
     */
    public function test_moving_between_two_settled_spellings_reverses_nothing_and_does_not_re_grant(): void
    {
        [, $referrer, , $row] = $this->anUnpaidOrderWithAReferral();

        foreach (['Paid', 'Completed', 'Paid'] as $status) {
            $order = Order::query()->findOrFail($row->id);
            $order->payment_status = $status;
            $order->save();
        }

        $this->assertSame(
            25.0,
            $this->balanceOf($referrer),
            'a move between two SETTLED spellings of `payment_status` took the commission back. '
            . 'The money never left, so nothing may be reversed.'
        );

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $row->id)->count(),
            'and the grant is still idempotent: the `$already` predicate must refuse the second '
            . 'and third settled transitions'
        );

        $this->assertFalse(
            AuditLog::query()->where('action', ReferralRewards::REVERSED)->exists()
        );
    }

    /**
     * SETTLING, UNSETTLING AND RE-SETTLING REVERSES ONCE AND DOES NOT RE-GRANT — `J382`.
     *
     * This is the sequence `ReferralCheckoutPaymentPredicateTest::
     * test_settling_the_order_twice_credits_the_commission_once` already drove, where it asserted
     * the balance stayed 25.00 — correct for its own purpose (grant idempotence) and a photograph
     * of this gap. The contract it pins now is: the reversal happens once, the log row stays (it is
     * `MKT-005`'s «سجل حركات» and a log that erases its own entries cannot answer what happened),
     * and the re-settlement does not pay again.
     *
     * THE CLASS DOCBLOCK CARRIES WHY RE-GRANTING WAS REFUSED, which is the half a reader needs:
     * keying `$already` on an un-reversed grant would re-pay here AND would re-pay on a REFUNDED
     * order marked Paid, because `SettledOrderRule` reads neither column a refund moves.
     */
    public function test_settling_unsettling_and_re_settling_reverses_once_and_does_not_re_grant(): void
    {
        [, $referrer, , $row] = $this->anUnpaidOrderWithAReferral();

        foreach (['Paid', 'Unpaid', 'Paid'] as $status) {
            $order = Order::query()->findOrFail($row->id);
            $order->payment_status = $status;
            $order->save();
        }

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'a re-settlement paid the commission a second time, or the un-settlement never took '
            . 'the first one back'
        );

        $this->assertSame(
            1,
            (int) DB::table('affiliate_transactions')->where('order_id', $row->id)->count(),
            '`MKT-005` requires a transaction log and the reversal must not delete its own entry'
        );

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::REVERSED)
                ->where('subject_id', $row->id)
                ->count(),
            'the commission was taken back twice'
        );

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::GRANTED)
                ->where('subject_id', $row->id)
                ->count(),
            'and it was granted twice'
        );
    }

    /**
     * A CANCELLATION THAT ALSO UNSETTLES THE PAYMENT REVERSES ONCE, AS A CANCELLATION.
     *
     * One save can move both columns, and with the new limb there are now FIVE reversal triggers
     * for one order. The trail is the record, so the FIRST reason has to be the one that is
     * written — reporting a cancelled order as merely unpaid would mislabel the event in the only
     * place `J310` can be answered from.
     */
    public function test_a_cancellation_that_also_unsettles_the_payment_reverses_once_as_a_cancellation(): void
    {
        [, $referrer, , $row] = $this->anUnpaidOrderWithAReferral();

        $order = Order::query()->findOrFail($row->id);
        $order->payment_status = 'Paid';
        $order->save();

        $this->assertSame(25.0, $this->balanceOf($referrer), 'premise: nothing was granted');

        $order = Order::query()->findOrFail($row->id);
        $order->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED;
        $order->payment_status = 'Unpaid';
        $order->save();

        $this->assertSame(0.0, $this->balanceOf($referrer));

        $rows = AuditLog::query()
            ->where('action', ReferralRewards::REVERSED)
            ->where('subject_id', $row->id)
            ->get();

        $this->assertCount(
            1,
            $rows,
            'five triggers now exist for one order and this save moved two of their columns, so '
            . 'the commission was debited more than once'
        );

        $this->assertSame(
            'cancelled',
            (string) (((array) $rows[0]->new_values)['reason'] ?? ''),
            'the trail reports the wrong reason: the order was CANCELLED, and the unpaid limb '
            . 'overwrote that reading'
        );
    }

    /*
     * =============================================================================================
     * FINDING 3 — THE REVERSAL'S OWN WRITES
     * =============================================================================================
     */

    /**
     * THE DEBIT AND THE `REVERSED` TRAIL ARE ONE TRANSACTION.
     *
     * `reverse()` ran `credit(-$recovered)` and then `trail(REVERSED, …)` with no boundary, while
     * `grant()` wraps insert + credit + trail in one and argues the case explicitly (*"ALL THREE
     * WRITES OR NONE… the IDEMPOTENCE PREDICATE IS KEYED ON THE FIRST OF THEM"*). The reversal's
     * predicate is the `REVERSED` row, written LAST — so a throw inside `trail()`, which
     * `reverseFor()` swallows and `report()`s, left the debit applied with no `REVERSED` row and
     * the next trigger debited again. With the two new limbs there are five triggers for one order.
     *
     * NO LIKELY THROW WAS NAMED, so this is a shape assertion rather than a reproduction: the
     * boundary is read from the method's own source, with comments dropped by token type because
     * the paragraph above names the call it is looking for.
     *
     * IT ASKS ABOUT ONE BOUNDARY'S CONTENTS, NOT ABOUT THE METHOD'S TEXT, and its first form did
     * the latter and was satisfiable by the wrong boundary. `reverse()` has TWO `DB::transaction(`
     * calls — the debit's, and the missing-referrer branch's two trail rows — so
     * `assertStringContainsString('DB::transaction(', $body)` passed with the debit's boundary
     * deleted, and the mutation that deletes it SURVIVED. That is the same defect this file's
     * instrument-repair section fixes in `ReferralReversalReachesTheRefundRoutesTest`, arriving in
     * the test written in the same change: a whole-body search cannot say WHICH occurrence it
     * found. The closure bodies are now cut out by brace matching and the question is asked of
     * each one.
     */
    public function test_the_reversal_debit_and_its_trail_are_inside_one_transaction(): void
    {
        $body = $this->bodyOf('app/Support/Referrals/ReferralRewards.php', 'reverse');

        $boundaries = $this->transactionBodiesIn($body);

        $this->assertNotSame(
            [],
            $boundaries,
            'the reversal still debits a balance and then records it with no transaction boundary, '
            . 'while the grant one method up wraps its three writes in one and says why. The '
            . 'reversal\'s idempotence predicate is the `REVERSED` trail row and it is written '
            . 'LAST, so a throw between the two leaves the debit applied with no record that it '
            . 'happened — and the next of five triggers debits again.'
        );

        $holdingBoth = array_values(array_filter(
            $boundaries,
            static fn (string $inside): bool =>
                str_contains($inside, 'self::credit((int) $referrer->id, -$recovered)')
                && str_contains($inside, 'self::trail(self::REVERSED')
        ));

        $this->assertCount(
            1,
            $holdingBoth,
            sprintf(
                'no ONE transaction boundary in `reverse()` holds both the debit and the '
                . '`REVERSED` trail row. %d boundaries were read, and a boundary around either '
                . 'write alone reads as fixed and protects nothing: the debit must not be able to '
                . 'outlive the only record that says it happened.',
                count($boundaries)
            )
        );

        $this->assertStringContainsString(
            'self::trail(self::SHORTFALL',
            $holdingBoth[0],
            'the shortfall row is outside the boundary. It is the sole evidence behind the owner '
            . 'question `J310`, so a debit whose shortfall row was lost would under-state the '
            . 'policy gap by the whole clamped amount.'
        );
    }

    /**
     * AND IT NESTS CORRECTLY INSIDE A CALLER'S OWN TRANSACTION.
     *
     * `Order::product_return()` wraps its whole workflow in `DB::transaction()` and the refund path
     * runs this observer inside `RefundAmonut()`'s own, so the new boundary is always a SAVEPOINT in
     * production rather than a top-level transaction. If nesting were broken the reversal would
     * either fail or commit the caller's work early, and the line-return case above would not
     * survive it — this asserts the nesting directly so the reason is visible.
     */
    public function test_the_reversal_commits_inside_a_callers_own_transaction(): void
    {
        [, $referrer, , $row] = $this->aRewardedOrder();

        /* `RefreshDatabase` already holds one, so the level is relative rather than absolute. */
        $outer = (int) DB::transactionLevel();

        DB::transaction(function () use ($row, $outer): void {
            $this->assertSame(
                $outer + 1,
                (int) DB::transactionLevel(),
                'PREMISE FAILED: this case is not measuring a nested boundary.'
            );

            $order = Order::query()->findOrFail($row->id);
            $order->delivered_status = \App\Support\Orders\FulfilmentStateMachine::STATE_CANCELLED;
            $order->save();
        });

        $this->assertSame(
            0.0,
            $this->balanceOf($referrer),
            'the reversal inside a caller\'s transaction did not commit with it'
        );

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', ReferralRewards::REVERSED)
                ->where('subject_id', $row->id)
                ->count()
        );
    }

    /*
     * =============================================================================================
     * FIXTURE
     * =============================================================================================
     */

    /**
     * A DELIVERED, PAID, OWNED ORDER WITH ONE OR TWO RETURNABLE LINES AND A COMMISSION EARNED.
     *
     * @return array{0: Store, 1: Customer, 2: Customer, 3: object, 4: Product, 5: ?Product}
     */
    private function aRewardedOrder(bool $twoLines = false): array
    {
        [$store, $referrer, $buyer, $merchant] = $this->aStoreWithAReferralProgramme();

        $first = $this->productIn($store, $merchant);
        $second = $twoLines ? $this->productIn($store, $merchant) : null;

        $lines = [[
            'product_id' => $first->id, 'variant_id' => 0, 'qty' => 1,
            'final_price' => self::LINE_TOTAL, 'return' => 0,
        ]];

        if ($second !== null) {
            $lines[] = [
                'product_id' => $second->id, 'variant_id' => 0, 'qty' => 1,
                'final_price' => 40.0, 'return' => 0,
            ];
        }

        $order = $this->makeOrder($store, [
            'customer_id' => $buyer->id,
            'is_guest' => 0,
            /* Not `cod`: `CodSettlementRule::refusalForAssertedSettlement()` would refuse the
               panel door's `Paid` for want of a collection event, and this file is not about that
               ruling. `'pos'` is in both offline lists. */
            'payment_type' => 'pos',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'return_status' => 0,
            'return_price' => 0,
            'product_price' => self::ORDER_TOTAL,
            'final_price' => self::ORDER_TOTAL,
            'product_json' => json_encode($lines),
        ]);

        $row = DB::table('orders')->where('id', $order->id)->first();

        $this->assertSame(
            25.0,
            ReferralRewards::grantFor($row, $buyer),
            'PREMISE FAILED: no commission was granted, so every "it was taken back" assertion is '
            . 'satisfied by a balance that was always zero.'
        );

        return [$store, $referrer, $buyer, $row, $first, $second];
    }

    /**
     * THE SAME TENANT WITH AN ORDER THAT HAS NOT BEEN SETTLED YET, so the GRANT can be driven
     * through the product's own door rather than by calling the writer.
     *
     * @return array{0: Store, 1: Customer, 2: Customer, 3: object}
     */
    private function anUnpaidOrderWithAReferral(): array
    {
        [$store, $referrer, $buyer, $merchant] = $this->aStoreWithAReferralProgramme();

        $order = $this->makeOrder($store, [
            'customer_id' => $buyer->id,
            'is_guest' => 0,
            'payment_type' => 'pos',
            'payment_status' => 'Unpaid',
            'delivered_status' => 1,
            'return_status' => 0,
            'return_price' => 0,
            'product_price' => self::ORDER_TOTAL,
            'final_price' => self::ORDER_TOTAL,
            'product_json' => json_encode([[
                'product_id' => $this->productIn($store, $merchant)->id,
                'variant_id' => 0, 'qty' => 1, 'final_price' => self::LINE_TOTAL, 'return' => 0,
            ]]),
        ]);

        return [$store, $referrer, $buyer, DB::table('orders')->where('id', $order->id)->first()];
    }

    /** @return array{0: Store, 1: Customer, 2: Customer, 3: User} */
    private function aStoreWithAReferralProgramme(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /*
         * Several handlers read the platform admin through `Cache::remember('admin_details', ...)`
         * and `module_is_active()` memoises the store owner under `user_by_store_<id>`, so without
         * both forgets a gate on either door reads the pre-fixture rows.
         */
        Cache::forget('admin_details');
        Cache::forget('user_by_store_' . $store->created_by);

        /*
         * THE MODULE ROW IS AN ELOQUENT WRITE, AND THAT IS THE LOAD-BEARING DETAIL.
         * `ReferralCheckoutPaymentPredicateTest`'s fixture used
         * `DB::table('add_on_managers')->updateOrInsert()` and the whole file read GREEN AGAINST
         * THE UNFIXED CODE: `AddOnManager` is `Cachable`, so `Module::find()`'s own query served
         * the pre-write (null) answer and `Cache::rememberForever` then froze a Module whose
         * `addon` is null. Neither door this file drives gates on `module_is_active`, so the row
         * is here for honesty about the product's state rather than for reachability — and it is
         * written the safe way regardless, because the next reader will copy this fixture.
         */
        \App\Models\AddOnManager::updateOrCreate(
            ['module' => 'ProductAffiliate'],
            ['name' => 'ProductAffiliate', 'package_name' => 'product-affiliate', 'is_enable' => 1]
        );
        Cache::forget('ProductAffiliate');

        DB::table('affiliate_settings')->insert([
            'percentage' => self::PERCENTAGE, 'minimum_threshold_amount' => 0, 'is_enable' => 1,
            'store_id' => $store->id, 'created_by' => $merchant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $referrer = $this->shopper($store->id, ['affiliate_code' => 111111]);
        $buyer = $this->shopper($store->id, [
            'affiliate_code' => 222222,
            'used_affiliate_code' => 111111,
        ]);

        return [$store, $referrer, $buyer, $merchant];
    }

    /** `forceCreate` because these columns are outside `$fillable`; Eloquent because `Customer` is `Cachable`. */
    private function shopper(int $storeId, array $attributes = []): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate(array_merge([
            'first_name' => 'J37', 'last_name' => 'Shopper',
            'email' => 'j37r-' . uniqid('', true) . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $storeId, 'status' => 1, 'register_type' => 'email',
            'commission_amount' => 0,
        ], $attributes));
    }

    private function productIn(Store $store, User $owner): Product
    {
        return Product::withoutEvents(fn () => Product::forceCreate([
            'name' => 'j37r-' . uniqid(), 'slug' => 'j37r-' . uniqid(),
            'price' => self::LINE_TOTAL, 'sale_price' => self::LINE_TOTAL,
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'status' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $owner->id,
        ]));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     *  THE DOORS
     * ---------------------------------------------------------------------------------------------
     */

    /** `POST api/{slug}/product-return` with the OWNING shopper's own Sanctum token. */
    private function productReturn(Store $store, $orderId, $productId, Customer $buyer)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $buyer->createToken('j37-reversal')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/product-return', [
            'order_id' => $orderId,
            'product_id' => $productId,
            'variant_id' => 0,
        ]);
    }

    /** `POST order-payment-status` — the merchant order screen's own route. */
    private function postPaymentStatus($orderId, string $status)
    {
        return $this->post(route('order.payment.status'), [
            'order_id' => $orderId,
            'payment_status' => $status,
        ]);
    }

    /** `OrderController::order_return_request()` — the merchant's approve/reject handler. */
    private function callReturnRequest($orderId, int $status)
    {
        $request = \Illuminate\Http\Request::create('/order-return-request', 'POST', [
            'id' => $orderId,
            'status' => $status,
        ]);
        $request->setLaravelSession(app('session.store'));

        $this->loginPlatformOperatorForStore();

        return (new \App\Http\Controllers\OrderController())->order_return_request($request);
    }

    /**
     * `'super admin'` so `OrderPolicy::allow()` passes through its `isPlatformAdmin` limb, which is
     * seed-independent: the `Manage Order` permission row the `isAbleTo` limb needs comes from
     * `Utility::addNewData()` and that seeder is not run here.
     */
    private function loginPlatformOperator(Store $store): User
    {
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        Cache::forget('admin_details');

        $this->actingAs($operator);

        $this->assertSame(
            (int) $store->id,
            (int) getCurrentStore(),
            'PREMISE FAILED: the operator does not resolve to the store under test, so the '
            . 'handler refuses for a tenancy reason and every assertion here reads a refusal.'
        );

        return $operator;
    }

    /** The same operator for a direct handler call, where no store comparison is needed. */
    private function loginPlatformOperatorForStore(): void
    {
        if (\Illuminate\Support\Facades\Auth::check()) {
            return;
        }

        \Illuminate\Support\Facades\Auth::login($this->makePlatformAdmin());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     *  READS AND SCANNERS
     * ---------------------------------------------------------------------------------------------
     */

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('commission_amount');
    }

    /** Every `getChanges()` an `Order` save reports while `$act` runs. */
    private function recordOrderSaves(callable $act): array
    {
        $saves = [];

        Event::listen('eloquent.updated: ' . Order::class, function (Order $order) use (&$saves): void {
            $saves[] = $order->getChanges();
        });

        $act();

        return $saves;
    }

    /**
     * The `{...}` body of every `DB::transaction(` closure in a method body, cut by brace matching.
     *
     * A STRING SEARCH OVER THE WHOLE METHOD CANNOT SAY WHICH BOUNDARY IT FOUND, which is the
     * repair {@see self::test_the_reversal_debit_and_its_trail_are_inside_one_transaction} records.
     * This walks from each call's own `{` so each answer is one boundary's contents, and the
     * closing brace it stops on is the matching one rather than the first it meets.
     *
     * @return list<string>
     */
    private function transactionBodiesIn(string $body): array
    {
        $found = [];
        $offset = 0;

        while (($at = strpos($body, 'DB::transaction(', $offset)) !== false) {
            $offset = $at + 1;
            $open = strpos($body, '{', $at);

            if ($open === false) {
                continue;
            }

            $depth = 0;

            for ($i = $open, $n = strlen($body); $i < $n; $i++) {
                if ($body[$i] === '{') {
                    $depth++;
                } elseif ($body[$i] === '}') {
                    $depth--;

                    if ($depth === 0) {
                        $found[] = substr($body, $open, $i - $open + 1);

                        break;
                    }
                }
            }
        }

        return $found;
    }

    /** One method's body, comments dropped by token type, via the shared brace-matching scanner. */
    private function bodyOf(string $relativePath, string $method): string
    {
        foreach ($this->methodsIn($relativePath) as $found) {
            if ($found['name'] === $method) {
                return $found['body'];
            }
        }

        $this->fail(sprintf(
            'PREMISE FAILED: %s::%s() was not found, so this census measures nothing.',
            $relativePath,
            $method
        ));
    }
}
