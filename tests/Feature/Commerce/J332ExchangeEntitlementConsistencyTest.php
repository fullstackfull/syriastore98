<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Services\OrderExchange;
use App\Services\RefundIntegrityService;
use App\Services\RefundPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;

/**
 * `J332` — THE REFUND DOOR AND THE EXCHANGE DOOR SETTLE THE SAME OBLIGATION, SO THEY MUST USE THE
 * SAME APPROVED ENTITLEMENT CALCULATION.
 * =================================================================================================
 *
 * The owner's `J332` of 2026-12-03, **option B approved**, verbatim:
 *
 *   *"Preserve the owner's previous ruling requiring consistent shipping-refund policy across
 *   equivalent refund and exchange entitlements. Use the merchant's actual approved and disclosed
 *   shipping-refund policy, subject to applicable customer rights. Keep these components separate:
 *   Original merchandise credit. Original shipping refund entitlement. Replacement merchandise
 *   price. Replacement shipping charge. Do not automatically grant or withhold the original delivery
 *   charge merely because the operation is called an exchange. Do not count the original delivery
 *   charge twice. Implement both doors using the same approved entitlement calculation. Where a
 *   merchant's existing shipping preference is ambiguous, require the previously authorized `J371`
 *   confirmation. No retrospective financial adjustments. Independent financial review required."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT WAS MEASURED BEFORE THE FIX, ON THIS FILE'S OWN FIXTURE — 20.00 PER EXCHANGE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The canonical `J41` order is goods 200.00 + 50.00, delivery **20.00**, tax 10.00, `final_price`
 * 280.00, `paid_amount` 280.00. Drive EVERY line back through the line-return door on a store that
 * offers a shipping refund, and the two doors answer:
 *
 *     refund door   `refundEntitlementLimit()`   limit 280.00   goods 250.00  shipping 20.00  tax 10.00
 *     exchange door line A then line B           credits 200.00 + 50.00 = 250.00
 *
 * so the **20.00 delivery charge the refund door grants is granted by the exchange door nowhere**,
 * for an identical obligation — the whole order came back, and the merchant's disclosed policy says
 * the shipping is refundable. The divergence is structural rather than accidental:
 * `OrderExchange::lineOnlyView()` hands the engine a view in which only ONE line is flagged, so the
 * engine correctly reads a PARTIAL return and correctly withholds the shipping; nothing then asks
 * the whole-order question the refund door asks.
 *
 * **AND THE OPPOSITE DIRECTION WAS REACHABLE ON THE OTHER RETURN DOOR, which is why the ruling says
 * "do not automatically grant OR withhold".** When every line came back through the
 * refund-REQUEST door its `qty` is 0, so the narrowed view satisfies the engine's
 * `everyLineEmpty` test and reads as a WHOLE-ORDER return — the per-line credit then picked up the
 * delivery charge **once per exchange**, i.e. twice on a two-line order. Measured at the parent
 * commit: the line-value ceiling clamped it away (200.00 and 50.00 stored), so the double was
 * latent rather than paid — but it was being prevented by a bound whose own docblock calls itself
 * defence in depth, on a figure that should never have contained the delivery charge at all.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * HOW THE FIX IS SHAPED, SO THAT A READER DOES NOT LOOK FOR A SECOND ENGINE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `RefundIntegrityService::refundEntitlementLimit()` remains the ONLY entitlement calculation, and
 * the exchange's original-shipping component IS that method's own `shipping` figure for the WHOLE
 * order — the same arm, the same policy read, the same whole-order predicate the refund door uses.
 * `OrderExchange` computes no shipping arithmetic of its own; it decides only WHICH exchange on an
 * order carries the component, so the delivery charge is granted **once** or not at all.
 *
 * Every case below was RED before the fix.
 */
class J332ExchangeEntitlementConsistencyTest extends J41OrderExchangeTest
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** `delivered()` is private on the parent; this is the one seam this file needs. */
    private function fixture(array $overrides = []): array
    {
        $m = new \ReflectionMethod(J41OrderExchangeTest::class, 'delivered');
        $m->setAccessible(true);

        return $m->invoke($this, $overrides);
    }

    /**
     * The merchant's DISCLOSED shipping-refund policy, written the way their own Refund tab writes
     * it — one `order_refund_settings` row per posted name.
     *
     * `$confirmed` is the `J371` marker and is written separately, because the ruling's own
     * sentence is *"where a merchant's existing shipping preference is ambiguous, require the
     * previously authorized `J371` confirmation"*: a stored value and a CONFIRMED stored value are
     * two different facts, and before `GAP-1114` the switch's label was backwards in both
     * languages, so a row written before that correction may not mean what the merchant intended.
     */
    private function disclose(array $f, int $active, bool $confirmed = true): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => RefundPolicy::SHIPPING_DEDUCT,
            'is_active' => $active,
            'store_id' => $f['store_id'],
            'user_id' => $f['merchant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($confirmed) {
            $this->confirmTheShippingPolicy($f);
        }
    }

    private function confirmTheShippingPolicy(array $f): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => RefundPolicy::SHIPPING_POLICY_CONFIRMED,
            'is_active' => 1,
            'store_id' => $f['store_id'],
            'user_id' => $f['merchant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Drive EVERY line of the fixture back through the line-return door, so the obligation the two
     * doors are settling is the same one: the whole order has come back.
     *
     * Written raw and then flushed, because `Order` is `Cachable` and an Eloquent read would
     * otherwise serve the instance from before the write — CLAUDE.md's measured false reading.
     */
    private function everyLineReturned(array $f): Order
    {
        $lines = json_decode((string) $f['order']->product_json, true);

        foreach ($lines as $i => $line) {
            $lines[$i]['return'] = 1;
        }

        Order::withoutGlobalScopes()->whereKey($f['order']->id)
            ->update(['product_json' => json_encode($lines)]);
        (new Order())->flushCache();

        return Order::withoutGlobalScopes()->find($f['order']->id);
    }

    /** @return array{0:string, 1:?object, 2:string} */
    private function exchange(array $f, Order $order, string $which, $quoted, array $extra = []): array
    {
        return OrderExchange::record($order, array_merge([
            'product_id' => $f[$which]->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'replacement_price' => $quoted,
            'units' => $which === 'returned' ? 2 : 1,
        ], $extra), $f['merchant']);
    }

    /** @return list<object> */
    private function rows($orderId): array
    {
        return DB::table(OrderExchange::TABLE)
            ->where('original_order_id', $orderId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function refundDoor(Order $order): array
    {
        return app(RefundIntegrityService::class)
            ->refundEntitlementLimit($order, __CLASS__ . '::refundDoor');
    }

    // =============================================================================================
    //  THE DIVERGENCE ITSELF
    // =============================================================================================

    /**
     * THE 20.00. One obligation, two doors, and they must now agree about the delivery charge.
     *
     * The assertion is against the REFUND DOOR'S OWN FIGURE computed in the test rather than
     * against a literal, because the point of the ruling is that the two doors agree — and then
     * against the literal 20.00 as well, because an assertion only ever compared with the engine
     * would pass if both were wrong in the same way.
     */
    public function test_the_exchange_door_grants_the_original_shipping_the_refund_door_grants(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);
        $order = $this->everyLineReturned($f);

        $refund = $this->refundDoor($order);

        $this->assertSame(20.0, round((float) $refund['shipping'], 2), 'premise: the refund door '
            . 'grants the recorded delivery charge on a whole-order return for a store whose '
            . 'disclosed policy offers it');

        [$stateA] = $this->exchange($f, $order, 'returned', '130.00');
        [$stateB] = $this->exchange($f, $order, 'other', '40.00');

        $this->assertSame(OrderExchange::EXCHANGED, $stateA);
        $this->assertSame(OrderExchange::EXCHANGED, $stateB);

        $rows = $this->rows($f['order']->id);
        $this->assertCount(2, $rows);

        $shipping = 0.0;
        $merchandise = 0.0;

        foreach ($rows as $row) {
            $shipping += (float) $row->original_shipping_refundable;
            $merchandise += (float) $row->original_refundable;
        }

        $this->assertSame(
            round((float) $refund['shipping'], 2),
            round($shipping, 2),
            'the exchange door granted a different original shipping entitlement from the refund '
            . 'door for the same obligation. 0.00 here is the figure measured at the parent '
            . 'commit: the per-line view reads as a partial return, so nothing ever asked the '
            . 'whole-order question the refund door asks.'
        );

        $this->assertSame(20.0, round($shipping, 2), 'and the figure is the order\'s own '
            . 'delivery_price, not a share of anything');

        $this->assertSame(
            round((float) $refund['goods'], 2),
            round($merchandise, 2),
            'the merchandise credit must still be the returned goods and nothing else'
        );
    }

    /**
     * **THE DOUBLE-COUNT, ON THE SHAPE THAT WOULD CATCH IT: TWO LINES AND A CARRIAGE CHARGE.**
     *
     * Exactly one of an order's exchanges may carry the original delivery charge, and the sum
     * across them is the one figure the refund door would have paid. Driven on the refund-REQUEST
     * door's shape — every `qty` at 0 with the value banked — because that is the shape in which
     * the narrowed per-line view reads as a WHOLE-ORDER return, so an implementation that took the
     * shipping from the per-line entitlement would grant it on BOTH rows.
     */
    public function test_the_original_delivery_charge_is_never_counted_twice(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);

        Order::withoutGlobalScopes()->whereKey($f['order']->id)->update([
            'product_json' => json_encode([
                [
                    'product_id' => $f['returned']->id, 'variant_id' => 0, 'qty' => 0,
                    'final_price' => 0, 'refunded_qty' => 2, 'refunded_value' => 200,
                    'name' => 'Returned scarf',
                ],
                [
                    'product_id' => $f['other']->id, 'variant_id' => 0, 'qty' => 0,
                    'final_price' => 0, 'refunded_qty' => 1, 'refunded_value' => 50,
                    'name' => 'Untouched hat',
                ],
            ]),
        ]);
        (new Order())->flushCache();

        $order = Order::withoutGlobalScopes()->find($f['order']->id);
        $refund = $this->refundDoor($order);

        $this->assertSame(20.0, round((float) $refund['shipping'], 2), 'premise: the whole order '
            . 'came back through the request door too, so the refund door grants the carriage');

        $this->exchange($f, $order, 'returned', '130.00');
        $this->exchange($f, $order, 'other', '40.00');

        $rows = $this->rows($f['order']->id);
        $this->assertCount(2, $rows);

        $granted = array_values(array_filter(
            $rows,
            static fn ($row) => round((float) $row->original_shipping_refundable, 2) > 0.0
        ));

        $this->assertCount(
            1,
            $granted,
            'the original delivery charge was granted on ' . count($granted) . ' of this order\'s '
            . 'exchanges. It is one charge and it may be credited once.'
        );

        $this->assertSame(
            20.0,
            round((float) $granted[0]->original_shipping_refundable, 2),
            'and once means the whole recorded charge, not a share of it'
        );

        $withheld = array_values(array_filter(
            $rows,
            static fn ($row) => round((float) $row->original_shipping_refundable, 2) <= 0.0
        ));

        $this->assertSame(
            OrderExchange::SHIPPING_ALREADY_GRANTED,
            $withheld[0]->original_shipping_source,
            'and the row that did not carry it must say WHY, or a reader cannot tell "this order '
            . 'has no shipping entitlement" from "another exchange already took it"'
        );
    }

    /**
     * **THE MERCHANT'S ACTUAL DISCLOSED POLICY, AT BOTH DOORS.** A store whose disclosed terms are
     * that shipping is deducted refunds none of it through either door — and the exchange row says
     * which of the engine's own reasons applied.
     */
    public function test_a_store_that_deducts_shipping_grants_it_at_neither_door(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 0);
        $order = $this->everyLineReturned($f);

        $refund = $this->refundDoor($order);

        $this->assertSame(0.0, round((float) $refund['shipping'], 2));
        $this->assertSame(RefundIntegrityService::SHIPPING_WITHHELD_POLICY, $refund['shipping_source']);

        $this->exchange($f, $order, 'returned', '130.00');

        $row = $this->rows($f['order']->id)[0];

        $this->assertSame(
            0.0,
            round((float) $row->original_shipping_refundable, 2),
            'the exchange door granted a delivery charge the merchant\'s disclosed policy does not '
            . 'refund. J332 preserves J1.'
        );
        $this->assertSame(
            RefundIntegrityService::SHIPPING_WITHHELD_POLICY,
            $row->original_shipping_source,
            'and the stored reason is the ENGINE\'s own, so the two doors cannot come to hold two '
            . 'opinions about one merchant\'s disclosed terms'
        );
        $this->assertSame(
            200.0,
            round((float) $row->original_refundable, 2),
            'and the goods are untouched by the shipping policy'
        );
    }

    /**
     * **"DO NOT AUTOMATICALLY GRANT ... MERELY BECAUSE THE OPERATION IS CALLED AN EXCHANGE."** A
     * PARTIALLY returned order has no original shipping entitlement at either door, whatever the
     * merchant's policy says, because the refund door scopes the arm to the whole order coming
     * back. This is the fixture's own default shape — line B was never returned.
     */
    public function test_a_partially_returned_order_grants_no_original_shipping_at_either_door(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);

        $refund = $this->refundDoor($f['order']);

        $this->assertFalse($refund['whole_order_returned'], 'premise: the fixture keeps one line');
        $this->assertSame(0.0, round((float) $refund['shipping'], 2));

        $this->exchange($f, $f['order'], 'returned', '130.00');

        $row = $this->rows($f['order']->id)[0];

        $this->assertSame(0.0, round((float) $row->original_shipping_refundable, 2));
        $this->assertSame(
            RefundIntegrityService::SHIPPING_WITHHELD_PARTIAL_RETURN,
            $row->original_shipping_source
        );
    }

    // =============================================================================================
    //  THE FOUR COMPONENTS, KEPT SEPARATE
    // =============================================================================================

    /**
     * The ruling names four and forbids merging them: **original merchandise credit, original
     * shipping refund entitlement, replacement merchandise price, replacement shipping charge.**
     * Each is its own stored value, and the difference is their netting rather than a figure a
     * caller has to reconstruct.
     */
    public function test_the_four_components_are_recorded_separately_and_net_to_the_difference(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);
        $order = $this->everyLineReturned($f);

        [$state] = $this->exchange($f, $order, 'returned', '130.00', [
            'replacement_shipping_charge' => '15.00',
        ]);

        $this->assertSame(OrderExchange::EXCHANGED, $state);

        $row = $this->rows($f['order']->id)[0];

        $this->assertSame(200.0, round((float) $row->original_refundable, 2),
            'component 1: the original merchandise credit');
        $this->assertSame(20.0, round((float) $row->original_shipping_refundable, 2),
            'component 2: the original shipping refund entitlement');
        $this->assertSame(130.0, round((float) $row->replacement_price, 2),
            'component 3: the replacement merchandise price');
        $this->assertSame(15.0, round((float) $row->replacement_shipping_charge, 2),
            'component 4: the replacement shipping charge');

        $this->assertSame(
            round((130.0 + 15.0) - (200.0 + 20.0), 2),
            round((float) $row->difference, 2),
            'the difference must net all four components. A difference computed from two of them '
            . 'is the figure a merchant collects or refunds, so a missing component is money.'
        );
        $this->assertSame(OrderExchange::DIRECTION_REFUND, $row->direction);
    }

    /**
     * The replacement shipping charge is **quoted, never inferred** — the same posture the
     * replacement price has had since `J41`. Absent means 0.00, which is what an exchange with no
     * carriage charge is; a value that is not a plain non-negative decimal is a REFUSAL rather than
     * a silent zero, because a merchant who typed something unusable has not quoted nothing.
     */
    public function test_the_replacement_shipping_charge_is_quoted_and_never_inferred(): void
    {
        $f = $this->fixture();

        [$state] = $this->exchange($f, $f['order'], 'returned', '130.00');
        $this->assertSame(OrderExchange::EXCHANGED, $state);
        $this->assertSame(
            0.0,
            round((float) $this->rows($f['order']->id)[0]->replacement_shipping_charge, 2),
            'an exchange that quotes no carriage charge carries none'
        );

        $g = $this->fixture();

        [$refused, $row] = $this->exchange($g, $g['order'], 'returned', '130.00', [
            'replacement_shipping_charge' => '9abc',
        ]);

        $this->assertSame(OrderExchange::REFUSED_NO_QUOTED_SHIPPING, $refused);
        $this->assertNull($row);
        $this->assertCount(0, $this->rows($g['order']->id), 'and nothing is recorded');
    }

    // =============================================================================================
    //  `J371` — AN AMBIGUOUS PREFERENCE IS NOT GUESSED AT
    // =============================================================================================

    /**
     * **`J371`, 2026-12-03:** *"Require merchants to confirm their actual shipping-refund policy
     * once. Correct the misleading labels in Arabic and English. Do not assume old stored settings
     * necessarily represent the merchant's intention. Preserve historical refunds; do not
     * retroactively alter completed settlements."*
     *
     * The label was backwards in both languages until `GAP-1114`, so a stored value written before
     * that correction may be the opposite of what the merchant meant — and a store that has never
     * opened the Refund tab has disclosed nothing at all. Both are AMBIGUOUS, and the entitlement
     * says so rather than deciding for the merchant.
     *
     * **IT MOVES NO MONEY, DELIBERATELY.** `RefundPolicy::allows()` is unchanged, so the ceiling is
     * exactly what shipped: an explicit 1 grants, everything else withholds. Narrowing a live
     * ceiling because a confirmation is outstanding would be the retrospective financial change the
     * ruling forbids in terms. What the confirmation decides is whether the merchant is ASKED.
     */
    public function test_an_unconfirmed_shipping_preference_is_reported_as_awaiting_the_j371_confirmation(): void
    {
        $f = $this->fixture();
        $order = $this->everyLineReturned($f);

        $neverConfigured = $this->refundDoor($order);

        $this->assertSame(
            RefundPolicy::DISCLOSURE_AWAITING_CONFIRMATION,
            $neverConfigured['shipping_policy_disclosure'],
            'a store that has never saved the Refund tab has disclosed nothing, and silence is not '
            . 'a disclosure'
        );
        $this->assertFalse($neverConfigured['shipping_offered']);
        $this->assertSame(0.0, round((float) $neverConfigured['shipping'], 2),
            'and the money is unchanged: absent is still off');

        /* A STORED VALUE WITH NO CONFIRMATION IS STILL AMBIGUOUS -- the label was backwards. */
        $g = $this->fixture();
        $this->disclose($g, 1, false);
        $storedOnly = $this->refundDoor($this->everyLineReturned($g));

        $this->assertSame(
            RefundPolicy::DISCLOSURE_AWAITING_CONFIRMATION,
            $storedOnly['shipping_policy_disclosure'],
            'J371: do not assume old stored settings necessarily represent the merchant\'s intention'
        );
        $this->assertSame(20.0, round((float) $storedOnly['shipping'], 2),
            'and the ceiling the merchant already had is PRESERVED while the confirmation is '
            . 'outstanding -- narrowing it would be the retrospective change J371 forbids');

        /* AND ONCE CONFIRMED, THE QUESTION IS SETTLED AND IS NOT ASKED AGAIN. */
        $this->confirmTheShippingPolicy($g);

        $this->assertSame(
            RefundPolicy::DISCLOSURE_CONFIRMED,
            $this->refundDoor($this->everyLineReturned($g))['shipping_policy_disclosure'],
            '"confirm once" means once'
        );
    }

    /** The exchange row carries the same answer, so the merchant's exchange screen can ask too. */
    public function test_an_exchange_records_whether_the_shipping_policy_is_confirmed(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1, false);
        $order = $this->everyLineReturned($f);

        $this->exchange($f, $order, 'returned', '130.00');

        $this->assertSame(
            0,
            (int) $this->rows($f['order']->id)[0]->shipping_policy_confirmed,
            'the row must record that the figure rests on an unconfirmed preference'
        );

        $g = $this->fixture();
        $this->disclose($g, 1);
        $this->exchange($g, $this->everyLineReturned($g), 'returned', '130.00');

        $this->assertSame(1, (int) $this->rows($g['order']->id)[0]->shipping_policy_confirmed);
    }

    // =============================================================================================
    //  NO RETROSPECTIVE FINANCIAL ADJUSTMENT
    // =============================================================================================

    /**
     * **"NO RETROSPECTIVE FINANCIAL ADJUSTMENTS."** An exchange already recorded is evidence, not
     * an input to be recomputed. A second exchange on the same order — which reads the first row to
     * bound itself and to decide who carries the delivery charge — must leave every column of it
     * exactly as it was.
     *
     * The whole row is compared raw, before and after, so a column this change's author never
     * thought about is covered too — the shape `J41OrderExchangeTest::rawOrder()` uses for the
     * order itself.
     */
    public function test_an_exchange_already_recorded_is_never_recomputed(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);
        $order = $this->everyLineReturned($f);

        $this->exchange($f, $order, 'returned', '130.00');

        $before = (array) $this->rows($f['order']->id)[0];

        $this->exchange($f, $order, 'other', '40.00');

        $rows = $this->rows($f['order']->id);
        $this->assertCount(2, $rows);

        $after = (array) $rows[0];
        unset($before['updated_at'], $after['updated_at']);

        $this->assertSame(
            $before,
            $after,
            'the first exchange was rewritten by the second. An exchange is an auditable financial '
            . 'record: a later operation may read it and may never adjust it.'
        );
    }

    /**
     * A row written **before** this change — no shipping component, a difference netted from two
     * figures — keeps its stored figures, and the order's remaining entitlement still accounts for
     * what it committed. The legacy credit is counted, not recomputed.
     */
    public function test_a_legacy_row_is_honoured_rather_than_recomputed(): void
    {
        $f = $this->fixture();
        $this->disclose($f, 1);
        $order = $this->everyLineReturned($f);

        /* The parent commit's shape: the whole credit in one column, nothing in the others. */
        DB::table(OrderExchange::TABLE)->insert([
            'store_id' => $f['store_id'],
            'original_order_id' => $f['order']->id,
            'product_id' => $f['returned']->id,
            'variant_id' => 0,
            'replacement_product_id' => $f['replacement']->id,
            'replacement_variant_id' => 0,
            'units' => 2,
            'original_refundable' => 220.00,
            'replacement_price' => 130.00,
            'difference' => -90.00,
            'currency_code' => 'USD',
            'direction' => OrderExchange::DIRECTION_REFUND,
            'settlement_state' => OrderExchange::SETTLEMENT_REFUND_PENDING_RAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $legacyBefore = (array) $this->rows($f['order']->id)[0];

        [$state] = $this->exchange($f, $order, 'other', '40.00');
        $this->assertSame(OrderExchange::EXCHANGED, $state);

        $rows = $this->rows($f['order']->id);
        $legacyAfter = (array) $rows[0];
        unset($legacyBefore['updated_at'], $legacyAfter['updated_at']);

        $this->assertSame($legacyBefore, $legacyAfter, 'the legacy row was recomputed');

        /*
         * AND THE LEGACY CREDIT IS COUNTED AGAINST THE ORDER'S OWN ENTITLEMENT. 280.00 arrived,
         * 220.00 is already committed, so 60.00 is left for the second exchange's merchandise
         * (50.00) and its shipping — which cannot be 20.00 AND stay inside the remainder here,
         * because the legacy row's 220.00 already contained whatever it contained. The sum of the
         * two doors' components may never exceed the order's whole-order entitlement.
         */
        $whole = $this->refundDoor($order);
        $committed = 0.0;

        foreach ($rows as $row) {
            $committed += (float) $row->original_refundable
                + (float) $row->original_shipping_refundable;
        }

        $this->assertLessThanOrEqual(
            round((float) $whole['limit'], 2) + 0.005,
            round($committed, 2),
            'the exchanges on one order together credited more than the order\'s own entitlement, '
            . 'which is how the delivery charge gets paid twice through the back door'
        );
    }

    // =============================================================================================
    //  ONE ENTITLEMENT CALCULATION
    // =============================================================================================

    /**
     * **THERE IS STILL EXACTLY ONE ENTITLEMENT CALCULATION, and this case is the one that would
     * catch a second one being grown here.** `OrderExchange` must take its original-shipping figure
     * from `refundEntitlementLimit()` and must not read the order's `delivery_price` itself: a
     * second read of that column is a second answer to *"what shipping may this customer have
     * back"*, which is exactly the divergence `J332` exists to close.
     */
    public function test_the_exchange_service_derives_no_shipping_figure_of_its_own(): void
    {
        $source = $this->sourceWithoutComments('app/Services/OrderExchange.php');

        $this->assertStringNotContainsString(
            'delivery_price',
            $source,
            'OrderExchange now reads the order\'s delivery charge itself. The entitlement engine '
            . 'owns that arm -- the policy read, the whole-order predicate and the paid bound are '
            . 'all on it -- so a second read here is a second answer to one question.'
        );

        $this->assertStringNotContainsString(
            'tax_price',
            $source,
            'and the same for the recorded tax'
        );
    }
}
