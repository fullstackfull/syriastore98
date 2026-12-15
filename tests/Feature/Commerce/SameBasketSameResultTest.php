<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `J18` — ONE BASKET, ONE FINANCIAL RESULT, ACROSS EVERY CHECKOUT AND PAYMENT PATH THAT CAN BE
 * REACHED IN THIS CONTAINER.
 * =================================================================================================
 *
 * Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §2 `J18`, quoted:
 *
 *   > *"The same basket must produce the same financial result across every supported checkout and
 *   > payment path."*
 *   > *"**NO PARALLEL PRICING ENGINE.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE EXISTS BESIDE THE PER-PATH TESTS, AND WHY IT IS THE ONE THAT WOULD HAVE CAUGHT THE
 * MISS
 * -------------------------------------------------------------------------------------------------
 * `TaxBandDoubleApplicationMeasurementTest`, `GatewayPayableSingleTaxApplicationTest` and
 * `PosTillSingleTaxApplicationTest` each pin ONE path against a FIGURE — 245.00, 220.00. A figure is
 * a fine pin and it is not the `J18` property: four paths can each match their own expected figure
 * while disagreeing with each other, which is exactly what happened between the two commits of this
 * lane's own work (the ledger recorded 245.00 while the card was charged 265.00 — `GAP-1397`).
 *
 * **SO THE ASSERTIONS HERE COMPARE THE PATHS WITH EACH OTHER, NOT WITH A CONSTANT**, and the
 * constant is asserted exactly once, as a premise, so the file cannot pass by every path being
 * equally wrong.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PATHS, AND WHAT MAKES EACH ONE A DIFFERENT DERIVATION RATHER THAN A REPEAT
 * -------------------------------------------------------------------------------------------------
 *   web COD           `POST {slug}/process-order` -> `PaymentService::getProductStatus()`, which
 *                     takes `total_sub_price` from the cart payload.
 *   web relay         the same door, `payment_type=whatsapp` -> `PaymentController::whatsapp()`,
 *                     which derives its total BEFORE any jurisdiction is known and is the one
 *                     writer that dispatches `AddAdditionalFields` AFTER `$order->save()`.
 *   online gateway    the same door, `payment_type=payfast` -> `prepareFinalRequestData()`'s
 *                     `cartlist_final_price`, read by ~20 arms of `PaymentService` as the amount to
 *                     charge. **Not an order writer at all**, which is how it was missed.
 *   storefront API    `POST api/{slug}/place-order` -> `ApiController::place_order()`, a wholly
 *                     separate writer with its own shipping and tax resolution.
 *
 * `PosTillSingleTaxApplicationTest` holds the fifth path. It is NOT compared here, and that is a
 * stated exclusion rather than an omission: a till sale has no carriage and no shipping jurisdiction
 * — `SingleTaxApplication::counterLineComponents()` records why — so the comparable figure is the
 * goods component, which that file asserts at 220.00 against this file's 220.00 of goods.
 *
 * EACH PATH GETS ITS OWN FRESHLY SEEDED, IDENTICAL BASKET, because a checkout consumes the cart
 * rows and takes an idempotency claim. The baskets are built by the same helper from the same two
 * numbers, so "identical" is a property of the code rather than of four copied literals.
 */
class SameBasketSameResultTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** The owner's ruled figure for this fixture, asserted ONCE as a premise — see the docblock. */
    private const RULED_TOTAL = 245.00;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
    }

    /**
     * Put the basket back exactly as `seedTaxedCheckout()` built it and clear the claims, so the
     * next path prices the same goods.
     */
    private function reseedBasket(): void
    {
        DB::table('carts')->where('store_id', $this->ssStore->id)->delete();

        Cart::forceCreate([
            'customer_id' => $this->ssShopper->id, 'product_id' => $this->ssProduct->id,
            'variant_id' => 0, 'qty' => $this->ssQty, 'price' => $this->ssUnit,
            'store_id' => $this->ssStore->id,
        ]);
        (new Cart)->flushCache();

        /* The storefront intake claim and the gateway claims are cache entries keyed on the basket
           and the payment type; a second checkout of the same basket is otherwise refused as a
           duplicate submission, which would look like a pricing disagreement. */
        Cache::flush();

        $this->assertSame($this->ssQty,
            (int) DB::table('carts')->where('store_id', $this->ssStore->id)->sum('qty'),
            'premise: the basket was put back to its seeded quantity');
    }

    private function latestOrder(): ?object
    {
        return DB::table('orders')->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();
    }

    /**
     * The charge the RELAY checkout recorded.
     *
     * **IT HAS ITS OWN DOOR AND THAT IS NOT A DETAIL.** `POST /{slug}/whatsapp` is what the
     * storefront's relay button posts; `POST /{slug}/process-order` with `payment_type=whatsapp`
     * reaches a DIFFERENT handler, `PaymentService::processWhatsapp()`, which renders
     * `payment/whatsapp.blade.php` and raises *Undefined array key "wts_number"* — HTTP 500 — for
     * any store with no WhatsApp number configured. Measured 2026-12-03 with
     * `withoutExceptionHandling()`; PRE-EXISTING and nothing to do with this correction (`GAP-1399`,
     * record only). The first version of this file drove that door and read the 500 as a pricing
     * failure.
     *
     * `is_whatsapp_enabled` is the gate on the real door: without it the handler refuses before the
     * writer runs, and `ApiResponser::error()` answers HTTP **200** exactly like success, so the
     * refusal is keyed on its REASON rather than on a status.
     */
    private function relayCharge(): float
    {
        $this->reseedBasket();

        DB::table('settings')->insert([
            'name' => 'is_whatsapp_enabled', 'value' => 'on', 'created_by' => $this->ssMerchant->id,
            'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();

        $this->primeTaxedCheckout();

        $response = $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/whatsapp', [
            'slug' => $this->ssStore->slug, 'store_id' => $this->ssStore->id,
            'customer_id' => $this->ssShopper->id, 'payment_type' => 'whatsapp',
            'method_id' => $this->ssMethod->id, 'billing_address_id' => $this->ssAddress->id,
            'billing_info' => $this->taxedBillingInfo(),
        ]);

        $this->assertNotSame(404, $response->status(), 'premise: the relay route exists');
        $this->assertStringNotContainsString('not available for this store', (string) $response->getContent(),
            'premise: the relay channel is enabled, or the handler refused before the writer ran '
            . 'and this figure is from no order at all');

        $row = $this->latestOrder();
        $this->assertNotNull($row, 'the relay wrote no order. Body: '
            . substr((string) $response->getContent(), 0, 300));
        $this->assertSame('whatsapp', (string) $row->payment_type,
            'premise: the row read back is the RELAY\'s, not a leftover from another path');

        return round((float) $row->final_price, 2);
    }

    /** The charge a web `process-order` path recorded, read RAW — `Order` is `Cachable`. */
    private function webCharge(string $paymentType): float
    {
        $this->reseedBasket();
        $this->primeTaxedCheckout();

        $response = $this->postTaxedCheckout($paymentType);

        $this->assertNotSame(404, $response->status(), 'premise: process-order exists');
        $this->assertNotSame(500, $response->status(),
            $paymentType . ' crashed: ' . substr((string) $response->getContent(), 0, 300));

        $row = $this->latestOrder();
        $this->assertNotNull($row, $paymentType . ' wrote no order, so it states no charge');

        return round((float) $row->final_price, 2);
    }

    /** The amount the payfast form asks the card for — no outbound request; see the gateway test. */
    private function gatewayCharge(): float
    {
        $this->reseedBasket();
        $this->primeTaxedCheckout();

        $body = (string) $this->postTaxedCheckout('payfast')->getContent();

        $this->assertStringContainsString('merchant_id', $body,
            'premise: the gateway form was reached, so there is an amount to compare. Body: '
            . substr($body, 0, 300));

        $this->assertTrue(
            (bool) preg_match('/name=\\\\?"amount\\\\?"[^>]*?value=\\\\?\'([^\']*?)\\\\?\'/', $body, $m),
            'premise: the gateway form states an amount. Body: ' . substr($body, 0, 300)
        );

        return round((float) stripslashes($m[1]), 2);
    }

    /** The charge `ApiController::place_order()` recorded for the same basket. */
    private function storefrontApiCharge(): float
    {
        $this->reseedBasket();

        $token = $this->ssShopper->createToken('j18-api')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->ssStore->slug . '/place-order', [
                'customer_id' => $this->ssShopper->id, 'payment_type' => 'cod',
                'method_id' => $this->ssMethod->id, 'billing_address_id' => $this->ssAddress->id,
                'billing_info' => $this->taxedBillingInfo(),
            ]);

        $this->assertNotSame(404, $response->status(), 'premise: the place-order route exists');
        $this->assertNotSame(401, $response->status(),
            'premise: the customer token authenticated, or this measures the middleware');
        $this->assertSame(200, $response->status(),
            'the storefront API writer refused or crashed: '
            . substr((string) $response->getContent(), 0, 300));

        $row = $this->latestOrder();
        $this->assertNotNull($row, 'the API writer wrote no order');

        return round((float) $row->final_price, 2);
    }

    /**
     * THE PREMISE, AND THE ONLY PLACE A CONSTANT APPEARS: the web COD path charges the owner's
     * ruled figure. Without this, every comparison below could be satisfied by four paths agreeing
     * on a wrong number.
     */
    public function test_premise_the_reference_path_charges_the_owner_ruled_total(): void
    {
        $this->assertSame(self::RULED_TOTAL, $this->webCharge('cod'),
            'owner ruling §1 Q1: *"The exclusive-tax fixture must charge 245.00, not 267.00."* If '
            . 'this fails, the comparisons in this file prove only that the paths agree.');
    }

    /**
     * THE `J18` PROPERTY ITSELF: every reachable path, one basket, one number — compared with each
     * other rather than with a constant.
     *
     * The four are driven in one case on purpose. Split across four cases, each would re-seed its
     * own store and the comparison would be between four FIXTURES as much as between four code
     * paths; here it is literally the same store, the same product and the same band.
     */
    public function test_every_reachable_checkout_and_payment_path_charges_the_same_basket_the_same(): void
    {
        $charges = [
            'web cod (PaymentService::getProductStatus)' => $this->webCharge('cod'),
            'web relay (PaymentController::whatsapp)' => $this->relayCharge(),
            'online gateway (prepareFinalRequestData -> PaymentService)' => $this->gatewayCharge(),
            'storefront api (ApiController::place_order)' => $this->storefrontApiCharge(),
        ];

        $distinct = array_values(array_unique($charges));

        $this->assertCount(1, $distinct, sprintf(
            'THE SAME BASKET PRODUCES %d DIFFERENT FINANCIAL RESULTS, which is what `J18` forbids '
            . 'in as many words. Measured: %s',
            count($distinct),
            json_encode($charges)
        ));

        /* AND IT IS THE RIGHT NUMBER. Asserted after the agreement, so a failure above reports the
           disagreement — the more informative message — rather than one path's figure. */
        $this->assertSame(self::RULED_TOTAL, $distinct[0],
            'the paths agree on a figure that is not the owner\'s ruled 245.00: '
            . json_encode($charges));
    }

    /**
     * AND THE COMPONENTS AGREE TOO, not only the total — because two writers can charge the same
     * amount while recording different merchandise and tax, and `orders.tax_price` is the VAT
     * record. All three order writers are compared: the web COD writer, the storefront API writer
     * and the relay.
     *
     * THE RELAY IS EXCLUDED FROM THE TAX COMPARISON AND THAT IS A DISCLOSED GAP, NOT A PASS:
     * `PaymentController::whatsapp()` derives its total before any jurisdiction is known, so it
     * records the un-filtered band (22.00) while the two jurisdiction-aware writers record the
     * applicable 20.00. The totals agree — which is what the shopper pays and what `J18` names —
     * and the recorded tax does not. It is asserted here as a KNOWN divergence so that closing it
     * is a deliberate act with a failing test behind it, rather than something nobody notices.
     */
    public function test_the_recorded_components_agree_across_all_three_order_writers(): void
    {
        $this->webCharge('cod');
        $cod = $this->latestOrder();

        $this->storefrontApiCharge();
        $api = $this->latestOrder();

        $this->assertNotNull($cod, 'premise: the COD row exists');
        $this->assertNotNull($api, 'premise: the API row exists');

        foreach (['product_price', 'tax_price', 'delivery_price', 'coupon_price'] as $component) {
            $this->assertSame(
                round((float) $cod->{$component}, 2),
                round((float) $api->{$component}, 2),
                sprintf(
                    'the web and API writers record different `%s` for one basket: web %s, api %s',
                    $component, $cod->{$component}, $api->{$component}
                )
            );
        }

        $this->assertSame(200.00, round((float) $cod->product_price, 2),
            'owner ruling §1 Q2: `product_price` is the net merchandise before separately recorded '
            . 'tax');
        $this->assertSame(20.00, round((float) $cod->tax_price, 2),
            'and `tax_price` is the APPLICABLE tax for this shopper\'s jurisdiction');

        /* AND THE THIRD WRITER. See this case's docblock: the relay was EXPECTED to diverge and
           does not, which is why it is asserted rather than excused. */
        $this->relayCharge();
        $relay = $this->latestOrder();
        $this->assertNotNull($relay, 'premise: the relay row exists');
        $this->assertSame('whatsapp', (string) $relay->payment_type, 'premise: it is the relay row');

        foreach (['product_price', 'tax_price', 'delivery_price', 'coupon_price'] as $component) {
            $this->assertSame(
                round((float) $cod->{$component}, 2),
                round((float) $relay->{$component}, 2),
                sprintf(
                    'the relay and the web COD writer record different `%s` for one basket: '
                        . 'cod %s, relay %s',
                    $component, $cod->{$component}, $relay->{$component}
                )
            );
        }
    }

    /**
     * NO PATH CAN BE ASKED FOR A NEGATIVE AMOUNT — `J18`: *"The payable amount cannot become
     * negative."*
     *
     * Driven with a coupon larger than the basket, which is the only input a shopper can supply that
     * reaches a negative payable; the till's own clamp is pinned separately in
     * `PosTillSingleTaxApplicationTest`.
     */
    public function test_no_path_can_be_asked_for_a_negative_amount(): void
    {
        \App\Models\Coupon::forceCreate([
            'coupon_name' => 'J18BIG', 'coupon_code' => 'J18BIG',
            'coupon_type' => 'flat', 'discount_amount' => 100000,
            'coupon_limit' => 1000, 'coupon_limit_user' => 1000,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $this->ssStore->id,
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->reseedBasket();
        $this->primeTaxedCheckout();
        $this->postTaxedCheckout('cod', ['coupon_code' => 'J18BIG']);

        $row = $this->latestOrder();

        if ($row !== null) {
            $this->assertGreaterThanOrEqual(0.0, round((float) $row->final_price, 2),
                'a coupon larger than the basket wrote a NEGATIVE charge');
            $this->assertGreaterThanOrEqual(0.0, round((float) $row->product_price, 2),
                'and a negative merchandise value, which no consumer of this column expects');
        }

        $this->reseedBasket();
        $this->primeTaxedCheckout();

        $body = (string) $this->postTaxedCheckout('payfast', ['coupon_code' => 'J18BIG'])->getContent();

        if (preg_match('/name=\\\\?"amount\\\\?"[^>]*?value=\\\\?\'([^\']*?)\\\\?\'/', $body, $m)) {
            $this->assertGreaterThanOrEqual(0.0, round((float) stripslashes($m[1]), 2),
                'THE GATEWAY WAS ASKED FOR A NEGATIVE AMOUNT. Read: ' . stripslashes($m[1]));
        } else {
            /* A refusal is an acceptable answer to an over-large coupon; silence is not, so the
               case states which happened rather than passing on the absence of a figure. */
            $this->assertStringNotContainsString('amount', $body,
                'the gateway form was built but no amount could be read from it, so this case '
                . 'proved nothing: ' . substr($body, 0, 300));
        }
    }

    /**
     * `P04-P8-02`'S ACCEPTANCE CLAUSE, FOR THE TWO WRITERS THE ROW SCOPE-LIMITED AWAY.
     *
     * The clause is verbatim: *"Acceptance: totals reconcile against `OrderTotalReconciler` with
     * shipping and tax present."* `Gap143ShippingTaxOrderTotalsTest` answers it for the shared web
     * cod/bank-transfer writer, and the row records its own bound — *"Reconciled for the shared web
     * cod/bank-transfer writer only; the ~20 gateway-return writers and the two API writers belong
     * to `P04-P8-03`"*. The case above proves the three writers record the SAME components, which
     * is a different and weaker statement: three rows can agree with each other and none of them
     * add up. This runs the reconciler on each row.
     *
     * ADDED HERE RATHER THAN IN A FILE OF ITS OWN, deliberately. The alternative was a new test
     * class, which would have meant a second copy of this file's three-writer fixture — and
     * CLAUDE.md's standing lesson is that a second copy of a thing is the hazard, measured twice on
     * figures and once on a brace-walking scanner where the copy was wrong AND passing. One case
     * against the verified fixture is the smaller risk.
     *
     * THE RECONCILER IS ASKED, NOT RE-IMPLEMENTED. A hand-written `product + tax + delivery -
     * coupon === final` here would be a second definition of the identity the shipped service
     * owns, and the one that matters is the shipped one: `PaymentVerificationService`,
     * `OrderTaxResolver` and `PaymentService` all call it, so a change to its rule must move this
     * assertion too rather than leaving a private copy agreeing with nothing.
     *
     * READ RAW, through `latestOrder()`'s `DB::table()`: `Order` is `Cachable`, so an Eloquent read
     * can serve a mutated in-memory instance and an "it reconciles" assertion would then be about
     * the object this process built rather than about the row the shopper is charged from.
     */
    public function test_every_writers_stored_row_reconciles_with_shipping_and_tax_present(): void
    {
        $reconciler = new \App\Services\OrderTotalReconciler();

        $this->webCharge('cod');
        $rows = ['web cod' => $this->latestOrder()];

        $this->storefrontApiCharge();
        $rows['storefront API place-order'] = $this->latestOrder();

        $this->relayCharge();
        $rows['the whatsapp relay'] = $this->latestOrder();

        foreach ($rows as $who => $row) {
            $this->assertNotNull($row, "premise: {$who} wrote an order row");

            /* THE PREMISE THAT MAKES THE RECONCILIATION THE ACCEPTANCE CLAUSE: shipping AND tax
               must both be PRESENT on the row. A reconciliation with either at 0.00 is a weaker
               statement than the clause asks for, and it is the shape that would pass if a
               jurisdiction or a shipping method silently stopped resolving. */
            $this->assertGreaterThan(
                0.0,
                (float) $row->delivery_price,
                "{$who} recorded no carriage, so reconciling it does not answer the clause"
            );
            $this->assertGreaterThan(
                0.0,
                (float) $row->tax_price,
                "{$who} recorded no tax, so reconciling it does not answer the clause"
            );

            $verdict = $reconciler->reconcile([
                'product_price' => $row->product_price,
                'tax_price' => $row->tax_price,
                'delivery_price' => $row->delivery_price,
                'coupon_price' => $row->coupon_price,
            ], $row->final_price);

            $this->assertTrue(
                $verdict['matches'],
                sprintf(
                    "%s STORED A ROW THAT DOES NOT ADD UP: product %s + tax %s + delivery %s - "
                    . 'coupon %s against a charged %s. Owner ruling 2026-12-03 §1 Q2 requires every '
                    . 'newly calculated order to reconcile, and `P04-P8-02`\'s acceptance clause is '
                    . 'this reconciliation with shipping and tax present.',
                    $who, $row->product_price, $row->tax_price, $row->delivery_price,
                    $row->coupon_price, $row->final_price
                )
            );
        }
    }
}
