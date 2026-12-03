<?php

namespace Tests\Feature\Commerce;

use App\Support\Commerce\OrderPriceComponents;
use App\Support\Commerce\SingleTaxApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-143` (a) — THE FOUR CLAIMS THE CORRECTION'S OWN DOCBLOCKS CITE THIS FILE FOR.
 * =================================================================================================
 *
 * WHY IT EXISTS, STATED PLAINLY BECAUSE IT IS THIS PROJECT'S OWN RECORDED HAZARD. Four docblocks in
 * `app/` named `SingleTaxApplicationLandedChargeTest` as the thing that asserts a claim, and the
 * file **did not exist**. A citation of a test that is not there is worse than no citation: it
 * tells the next reader the claim is pinned, so nobody looks, and `CLAUDE.md` records the same
 * shape costing a real false reading ("a pinned *known divergence* that does not exist"). The four
 * citations are discharged here, each as its own case, and
 * `SingleTaxApplicationCitationsResolveTest` asserts that every such citation under `app/` names a
 * method that really is in this class — so the forward reference cannot come back.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR CLAIMS, QUOTED FROM THE SOURCE THAT MAKES THEM
 * -------------------------------------------------------------------------------------------------
 *   1. `SingleTaxApplication`, invariant 3 — *"SHIPPING IS NEVER IN THE BASE … asserts that a
 *      carriage change moves `delivery_price` and leaves `tax_price` alone."* This is the owner's
 *      Q4 constraint *"Shipping must not become newly taxable through this repair"* as a
 *      measurement rather than a promise.
 *
 *   2. `SingleTaxApplication`, `$preCorrectionAddition` — *"reads it to assert that the excess
 *      really was removed rather than merely relabelled."* The discriminator is the **total**: a
 *      relabelling moves the excess between columns and leaves `final_price` at 267.00, so only an
 *      assertion on the landed charge can tell the two apart. A test that checked `tax_price` had
 *      become 20.00 would pass against a relabelling.
 *
 *   3. `OrderPriceComponents::productPriceFor()` — *"the two figures are IDENTICAL whenever the
 *      embedded band is 0 … and whenever no discount is recorded. The divergence is confined to
 *      baskets carrying BOTH a configured tax band AND a coupon. `SingleTaxApplicationLandedChargeTest`
 *      asserts both halves."* Both halves means both directions: identical where the bound says
 *      identical, and divergent — by a stated amount — where it says divergent. Asserting only the
 *      first half would be satisfied by a `product_price` that never absorbs anything.
 *
 *   4. `ApiController::cart_list()` — *"the identity `net_product_price + total_tax_price +
 *      shipping == total_sub_price` is asserted by `SingleTaxApplicationLandedChargeTest`."*
 *
 * A FIFTH CASE IS HERE THAT NO DOCBLOCK ASKED FOR, and it is the one that found something. The
 * gateway payable this lane added (`GAP-1397`) reads `$cartlist['total_sub_price']` and ADDS the
 * carriage — which is only correct because `processOrder()` forces `shipping_final_price` to 0
 * (the P01-SEC-14 guard) three statements before the cart read, so that key carries merchandise
 * alone on that path. `cart_list()` itself computes `total_sub_price = merchandise + shipping`, so
 * if that guard were ever removed the gateway would charge the carriage TWICE. The premise is
 * invisible in the arithmetic, so it is pinned by measuring that the gateway amount moves by the
 * carriage delta ONCE.
 */
class SingleTaxApplicationLandedChargeTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /** The reference fixture of owner ruling §1 Q1: 2 x 100.00 of goods, a 10% band, 25.00 carriage. */
    private const UNIT = 100.00;

    private const QTY = 2;

    private const RATE = 10.0;

    private const SHIP = 25.0;

    /** The exclusive pair, which is what makes `ProductPrice()` embed the band. */
    private const EXCLUSIVE = ['price_type' => 'exclusive', 'shop_price' => 'exclusive'];

    /** @return object|null the row the writer under test just inserted */
    private function latestOrder()
    {
        return DB::table('orders')->where('store_id', $this->ssStore->id)->orderByDesc('id')->first();
    }

    /** Drives the shipped web checkout end to end and hands back the stored row. */
    private function checkout(float $ship)
    {
        $this->seedTaxedCheckout(self::UNIT, self::QTY, self::RATE, $ship, self::EXCLUSIVE);
        $this->primeTaxedCheckout();

        $response = $this->postTaxedCheckout('cod');
        $this->assertNotSame(404, $response->status(), 'premise: the checkout route exists');

        /* THE LANDED PATH, NOT THE STATUS. A successful web checkout answers 302 to
           `order-complete`; so does a refusal, to somewhere else, and `CLAUDE.md` records a 302
           from a missing row and a 302 from a gate reading identically. */
        $this->assertStringContainsString('order-complete', (string) $response->headers->get('Location'),
            'the web checkout did not land on the completion page, so nothing below measures a '
            . 'charge. Status ' . $response->status() . ', Location '
            . $response->headers->get('Location'));

        $row = $this->latestOrder();
        $this->assertNotNull($row, 'premise: the checkout wrote an order row');

        return $row;
    }

    /**
     * CLAIM 1 — `SingleTaxApplication` invariant 3, and owner ruling §1 Q4's *"Shipping must not
     * become newly taxable through this repair."*
     *
     * TWO CARRIAGES, ONE BASKET. If the repair had put carriage into the taxable base, `tax_price`
     * would move with it; if it had put the band back on the carriage, `final_price` would move by
     * more than the delta. Both are excluded by measuring all three columns across the change
     * rather than asserting one figure once.
     */
    public function test_a_carriage_change_moves_delivery_price_and_leaves_the_tax_alone(): void
    {
        $cheap = $this->checkout(self::SHIP);

        $cheapTax = round((float) $cheap->tax_price, 2);
        $cheapTotal = round((float) $cheap->final_price, 2);
        $cheapDelivery = round((float) $cheap->delivery_price, 2);

        $this->assertGreaterThan(0.0, $cheapTax,
            'premise: the fixture records a tax, or the invariant is vacuous');
        $this->assertSame(round(self::SHIP, 2), $cheapDelivery, 'premise: the carriage was charged');

        /* A SECOND, LARGER CARRIAGE — A WHOLE FRESH FIXTURE IN THE SAME DATABASE, not a second
           database. `RefreshDatabase` wraps the method in one transaction and calling
           `refreshDatabase()` inside it raises *"There is already an active transaction"* and takes
           every case in the class down with it — measured. `seedTaxedCheckout()` mints its own
           store, shopper, band and carriage per call, so a second call is a second fixture. */
        $dear = $this->checkout(self::SHIP + 15.0);

        $this->assertSame($cheapTax, round((float) $dear->tax_price, 2),
            'THE TAX MOVED WITH THE CARRIAGE. `SingleTaxApplication` invariant 3 says the class is '
            . 'only ever handed merchandise, and the owner\'s Q4 forbids shipping becoming newly '
            . 'taxable. Carriage ' . self::SHIP . ' -> ' . (self::SHIP + 15.0) . ' recorded tax '
            . $cheap->tax_price . ' -> ' . $dear->tax_price);

        $this->assertSame(round($cheapDelivery + 15.0, 2), round((float) $dear->delivery_price, 2),
            'the carriage change did not land in `delivery_price`');

        $this->assertSame(round($cheapTotal + 15.0, 2), round((float) $dear->final_price, 2),
            'the landed charge moved by something other than the carriage delta: a band on the '
            . 'carriage would move it by 16.50, not 15.00');
    }

    /**
     * CLAIM 5 — THE PREMISE THE GATEWAY PAYABLE RESTS ON, which no docblock asked for and which
     * would fail silently. See this class's docblock: `payableForGateway()` adds the carriage to
     * `total_sub_price`, correct only while `processOrder()`'s P01-SEC-14 guard keeps the carriage
     * out of that key. ONCE, not twice.
     */
    public function test_the_gateway_payable_moves_by_the_carriage_once_and_not_twice(): void
    {
        $cheap = $this->gatewayAmount(self::SHIP);
        $dear = $this->gatewayAmount(self::SHIP + 15.0);

        $this->assertSame(round($cheap + 15.0, 2), $dear,
            'THE GATEWAY WOULD BE ASKED FOR THE CARRIAGE TWICE. `payableForGateway()` adds the '
            . 'carriage to `$cartlist[\'total_sub_price\']`; `cart_list()` itself computes that key '
            . 'as merchandise + shipping and is kept to merchandise only by `processOrder()` '
            . 'forcing `shipping_final_price` to 0. A delta of 30.00 here means that guard is gone. '
            . 'Measured: ' . $cheap . ' -> ' . $dear);
    }

    /** The amount the gateway form states, through the one gateway that makes no outbound call. */
    private function gatewayAmount(float $ship): float
    {
        $this->seedTaxedCheckout(self::UNIT, self::QTY, self::RATE, $ship, self::EXCLUSIVE);
        $this->primeTaxedCheckout();

        DB::table('settings')->insert([
            ['name' => 'payfast_merchant_id', 'value' => '10000100', 'created_by' => $this->ssMerchant->id,
                'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'payfast_merchant_key', 'value' => 'local-only', 'created_by' => $this->ssMerchant->id,
                'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'payfast_mode', 'value' => 'sandbox', 'created_by' => $this->ssMerchant->id,
                'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'is_payfast_enabled', 'value' => 'on', 'created_by' => $this->ssMerchant->id,
                'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        (new \App\Models\Setting)->flushCache();

        $response = $this->postTaxedCheckout('payfast');
        $body = (string) $response->getContent();

        /* THE HANDLER'S OWN SIGNATURE, not a status code: `processPayFast()` builds the form
           locally and `merchant_id` appears in no other answer this route can give. */
        $this->assertStringContainsString('merchant_id', $body,
            'premise: `processPayFast()` was reached. Body: ' . substr($body, 0, 300));

        /* THE FORM'S OWN QUOTING: the handler writes `value='...'` inside a JSON string, so the
           name is backslash-escaped and the value is not. Copied from
           `GatewayPayableSingleTaxApplicationTest`, which measured it. */
        $this->assertSame(
            1,
            preg_match('/name=\\\\?"amount\\\\?"[^>]*?value=\\\\?\'([^\']*?)\\\\?\'/', $body, $m),
            'premise: the gateway form states an amount. Body: ' . substr($body, 0, 400)
        );

        return round((float) stripslashes($m[1]), 2);
    }

    /**
     * CLAIM 2 — *"the excess really was removed rather than merely relabelled."*
     *
     * THE PRE-CORRECTION FIGURE IS DERIVED FROM THE SHIPPED CLASS, not from a constant: 267.00 is
     * in the owner's ruling and in this project's measurement table, and a constant copied here
     * would be the fourth copy of a figure with nothing checking it. `lineComponents()` carries
     * `pre_correction_charge` precisely so the excess can be stated without re-implementing the
     * defect.
     */
    public function test_the_excess_was_removed_from_the_charge_and_not_relabelled(): void
    {
        $row = $this->checkout(self::SHIP);

        $line = SingleTaxApplication::lineComponents(
            [
                'pre_discount' => self::UNIT * (1 + self::RATE / 100) * self::QTY,
                'discount' => 0.0,
                'product_id' => $this->ssProduct->id,
                'variant_id' => 0,
                'qty' => self::QTY,
                'tax_id' => $this->ssTax->id,
            ],
            $this->ssStore->slug,
            $this->ssStore->id,
            $this->ssCountry,
            $this->ssState,
            $this->ssCity
        );

        /*
         * THE SECOND APPLICATION, MEASURED INDEPENDENTLY OF THE CHARGE — and this is the assertion
         * that had to be rewritten, because the first form of it was a TAUTOLOGY and the mutation
         * harness said so.
         *
         * It read `assertSame(preCorrectionTotal - excess, landed)` with
         * `excess = pre_correction_charge - charge`. Substitute: that is
         * `(pre_correction + ship) - (pre_correction - charge) == charge + ship`, true for ANY
         * charge. Restoring the defect inside `lineComponents()` moved the landed charge to 265.00
         * and the case still PASSED, with 13 assertions — exactly the shape `CLAUDE.md` warns of,
         * found by `tests/Support/bin/mutate.py` and not by reading it.
         *
         * `pre_correction_addition` is `pre_correction_charge - gross`, derived from
         * `Cart::getProductTaxAmount()` and the gross alone, so it does NOT move with `charge`. The
         * claim then has content: the landed charge is the pre-correction total minus the WHOLE
         * second application, not minus some amount of it.
         */
        $gross = round(self::UNIT * (1 + self::RATE / 100) * self::QTY, 2);
        $secondApplication = round((float) $line['pre_correction_charge'] - $gross, 2);

        $this->assertGreaterThan(0.0, $secondApplication,
            'premise: the pre-correction derivation really did add a second amount, or there is no '
            . 'excess to have removed and every assertion below is vacuous');

        /* INVARIANT 1, which is the discriminator: *"THE TAX IS NEVER ADDED, ONLY EXTRACTED … it is
           never `engine figure + tax`, which was the defect."* Written as an inequality so it holds
           under either reading of the isolated `non_applicable_band` decision. */
        $this->assertLessThanOrEqual($gross, round((float) $line['charge'], 2),
            'the derivation charges MORE than the engine\'s own figure, which is the defect itself: '
            . 'gross ' . $gross . ', charge ' . $line['charge']);

        $preCorrectionTotal = round((float) $line['pre_correction_charge'] + self::SHIP, 2);
        $landed = round((float) $row->final_price, 2);

        $this->assertSame(round($preCorrectionTotal - $secondApplication, 2), $landed,
            'THE WHOLE SECOND APPLICATION WAS NOT TAKEN OFF WHAT THE SHOPPER PAYS. A relabelling — '
            . 'the band moved from `product_price` into `tax_price` — leaves this at '
            . $preCorrectionTotal . ', and a partial removal lands between. Measured landed charge '
            . $landed . ', second application ' . $secondApplication);

        /* AND NOTHING ABSORBED IT. The four components must sum to the charge, so the removal
           cannot have been achieved by parking the excess in a column nobody adds up. */
        $sum = round(
            (float) $row->product_price + (float) $row->tax_price
                + (float) $row->delivery_price - (float) $row->coupon_price,
            2
        );
        $this->assertSame($landed, $sum,
            'the row does not reconcile, so a component is carrying something the total is not: '
            . 'product ' . $row->product_price . ' + tax ' . $row->tax_price . ' + delivery '
            . $row->delivery_price . ' - coupon ' . $row->coupon_price . ' = ' . $sum
            . ' against final_price ' . $landed);

        $this->assertSame(round((float) $line['tax'], 2), round((float) $row->tax_price, 2),
            'the VAT record is not the single application the class derived');
    }

    /**
     * CLAIM 3, FIRST HALF — `product_price` IS the undiscounted net merchandise wherever the
     * measured bound says the two representations coincide: no band, or no discount.
     *
     * `productPriceFor()` is arithmetic over four figures the writer already holds, so the figures
     * are taken from `lineComponents()` rather than typed, and no fixture is needed.
     */
    public function test_product_price_is_the_undiscounted_net_wherever_the_bound_says_it_coincides(): void
    {
        $this->seedTaxedCheckout(self::UNIT, self::QTY, self::RATE, self::SHIP, self::EXCLUSIVE);

        $gross = self::UNIT * (1 + self::RATE / 100) * self::QTY;

        /* HALF ONE: A BAND, NO DISCOUNT. */
        $plain = $this->components($gross, 0.0, $this->ssTax->id);
        $this->assertGreaterThan(0.0, round((float) $plain['tax'], 2),
            'premise: this half is measured WITH a band, or it is the other half twice');

        $this->assertSame(
            round((float) $plain['net'], 2),
            round(OrderPriceComponents::productPriceFor(
                (float) $plain['charge'] + self::SHIP, (float) $plain['tax'], self::SHIP, 0.0
            ), 2),
            'with no discount recorded `product_price` must be the net merchandise exactly — the '
            . 'ruling\'s definition word for word'
        );

        /* HALF TWO: A DISCOUNT, NO BAND. `tax_id` empty is how a store with no configured tax
           reaches this class, which the bound names as "every store that has never configured
           tax". */
        $untaxed = $this->components(200.0, 50.0, null);
        $this->assertSame(0.0, round((float) $untaxed['tax'], 2),
            'premise: this half is measured with NO band');

        $this->assertSame(
            200.0,
            round(OrderPriceComponents::productPriceFor(
                (float) $untaxed['charge'] + self::SHIP, (float) $untaxed['tax'], self::SHIP, 50.0
            ), 2),
            'with a zero band the discount\'s tax share is zero, so `product_price` is still the '
            . 'undiscounted net'
        );
    }

    /**
     * CLAIM 3, SECOND HALF — AND IT DIVERGES, BY THE DISCOUNT'S TAX SHARE, WHERE THE BOUND SAYS IT
     * DOES.
     *
     * This is the half that makes the first one mean something: a `product_price` that silently
     * dropped the discount's tax share would satisfy the coincidence cases and fail here. The
     * divergence is reported to the owner in `OrderPriceComponents`'s docblock as the one component
     * whose meaning `net_base` moves; this pins its size so it cannot grow unnoticed.
     */
    public function test_the_two_representations_diverge_by_the_discounts_tax_share_when_both_are_present(): void
    {
        $this->seedTaxedCheckout(self::UNIT, self::QTY, self::RATE, self::SHIP, self::EXCLUSIVE);

        $gross = self::UNIT * (1 + self::RATE / 100) * self::QTY;
        $discount = 50.0;

        $undiscounted = $this->components($gross, 0.0, $this->ssTax->id);
        $discounted = $this->components($gross, $discount, $this->ssTax->id);

        $stored = round(OrderPriceComponents::productPriceFor(
            (float) $discounted['charge'] + self::SHIP, (float) $discounted['tax'], self::SHIP, $discount
        ), 4);

        $undiscountedNet = round((float) $undiscounted['net'], 4);

        $this->assertGreaterThan($undiscountedNet, $stored,
            'the stored merchandise must ABSORB the discount\'s tax share under the approved '
            . 'representation, because `coupon_price` stays the recorded gross discount');

        /* THE SIZE OF THE DIVERGENCE, STATED AS THE CLAIM STATES IT: a gross discount D against a
           band r reduces the net by D/(1+r) and the tax by D*r/(1+r), and it is that second term
           `product_price` carries. */
        $rate = (float) $undiscounted['embedded_rate'];
        $this->assertGreaterThan(0.0, $rate, 'premise: the band really is embedded');

        $this->assertSame(
            round($discount * $rate / (100 + $rate), 4),
            round($stored - $undiscountedNet, 4),
            'the divergence is not the discount\'s tax share. Stored ' . $stored
            . ', undiscounted net ' . $undiscountedNet
        );
    }

    /** @param  int|string|null  $taxId */
    private function components(float $preDiscount, float $discount, $taxId): array
    {
        return SingleTaxApplication::lineComponents(
            [
                'pre_discount' => $preDiscount,
                'discount' => $discount,
                'product_id' => $this->ssProduct->id,
                'variant_id' => 0,
                'qty' => self::QTY,
                'tax_id' => $taxId,
            ],
            $this->ssStore->slug,
            $this->ssStore->id,
            $this->ssCountry,
            $this->ssState,
            $this->ssCity
        );
    }

    /**
     * CLAIM 4 — the storefront cart payload's added `net_product_price` is ADDITIVE with the tax
     * and the carriage, which is what makes it the `net_base` representation rather than a second
     * name for a figure the client already had.
     *
     * DRIVEN OVER HTTP, not computed: the claim is about the payload a client decodes, and the
     * Flutter app and Lynomia Chat read these keys.
     */
    public function test_the_cart_payload_net_merchandise_is_additive_with_the_tax_and_the_carriage(): void
    {
        $this->seedTaxedCheckout(self::UNIT, self::QTY, self::RATE, self::SHIP, self::EXCLUSIVE);

        $token = $this->ssShopper->createToken('landed-charge')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
                'customer_id' => $this->ssShopper->id,
                'billing_address_id' => $this->ssAddress->id,
                'countryId' => $this->ssCountry,
                'stateId' => $this->ssState,
                'cityId' => $this->ssCity,
                /* NON-ZERO SO THE SHIPPING TERM IS NOT VACUOUS. On this display endpoint the key is
                   read from the request; `processOrder()` forces it to 0 before its own cart read,
                   which is the premise the gateway case above pins. */
                'shipping_final_price' => (int) self::SHIP,
            ]);

        $this->assertNotSame(404, $response->status(), 'premise: the cart-list route exists');
        $this->assertNotSame(401, $response->status(),
            'premise: the customer token authenticated, or this measures the middleware');

        $payload = $response->json('data') ?? $response->json();
        $this->assertIsArray($payload, 'premise: the endpoint answered a payload: '
            . substr((string) $response->getContent(), 0, 300));

        foreach (['net_product_price', 'total_tax_price', 'shipping_original_price', 'total_sub_price'] as $key) {
            $this->assertArrayHasKey($key, $payload,
                'premise: the payload carries `' . $key . '`, which the identity is about');
        }

        $this->assertGreaterThan(0.0, round((float) $payload['total_tax_price'], 2),
            'premise: the payload reports a tax, or the identity is one term short');
        $this->assertGreaterThan(0.0, round((float) $payload['shipping_original_price'], 2),
            'premise: the payload reports a carriage, or the shipping term is vacuous');

        $this->assertSame(
            round((float) $payload['total_sub_price'], 2),
            round(
                (float) $payload['net_product_price'] + (float) $payload['total_tax_price']
                    + (float) $payload['shipping_original_price'],
                2
            ),
            'the added `net_product_price` is not additive with the tax and the carriage, so it is '
            . 'not the net merchandise the `net_base` representation requires: net '
            . $payload['net_product_price'] . ' + tax ' . $payload['total_tax_price'] . ' + shipping '
            . $payload['shipping_original_price'] . ' against total_sub_price '
            . $payload['total_sub_price']
        );
    }
}
