<?php

namespace Tests\Feature\Commerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `GAP-1397` — THE AMOUNT SENT TO EVERY ONLINE PAYMENT GATEWAY WAS STILL DOUBLE-BANDED AFTER
 * `GAP-143` (a) LANDED, AND `GAP-143` (a) WAS MINE.
 * =================================================================================================
 *
 * Owner ruling `docs/development/OWNER-RULINGS-2026-12-03.md` §1 Q1, APPROVED: *"Correct the
 * duplicated and compounded tax calculation across **every affected checkout path**."* §2 `J18`:
 * *"The same basket must produce the same financial result across every supported checkout and
 * payment path."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS WAS MISSED AND HOW, STATED FIRST, BECAUSE THE METHOD ERROR IS THE REUSABLE PART
 * -------------------------------------------------------------------------------------------------
 * Commit `e097eaaea` corrected `orders.final_price` on fourteen writers and its census was run over
 * **`$order->final_price = …` right-hand sides**. That is a DANGEROUS-SPELLINGS list wearing a
 * safe-set costume, exactly as `CLAUDE.md` describes: the till's writer is `$pos->final_price` and
 * the gateway payable is not a writer at all — it is a REQUEST KEY,
 * `$request['cartlist_final_price']`, assembled by `PaymentController::prepareFinalRequestData()`
 * and read by twenty-odd gateway handlers in `App\Services\PaymentService` as the amount to charge.
 * Re-run as an inverted census — *every assignment to anything named `final_price` anywhere in
 * `app/`*, comment-stripped — it is **450 assignments, of which 6 mention a tax term**, and those
 * six are this defect, the till (`GAP-1398`) and four dead locals.
 *
 * So the stored order said 245.00 while the card was charged 267.00. **That is worse than the
 * original defect, not better**, because the two now disagree: a reconciliation against the
 * provider would show an unexplained 22.00, and `PaymentVerificationService`'s capture comparison
 * is made against the gateway figure.
 *
 * -------------------------------------------------------------------------------------------------
 * THE INSTRUMENT, AND WHY IT MAKES NO OUTBOUND REQUEST
 * -------------------------------------------------------------------------------------------------
 * `CLAUDE.md`: *"This container has outbound egress … choose an input refused BEFORE the outbound
 * call — never a credential-shaped placeholder, never a live provider host."*
 *
 * `PaymentService::processPayFast()` reads `$request->cartlist_final_price`, puts it into
 * `'amount' => $cartlist_final_price`, renders the gateway form's hidden inputs into a string and
 * **returns that array**. `PaymentController::processPayment()` returns it unchanged for `payfast`,
 * so the amount the shopper would be charged is a literal in THIS response body. It calls no
 * provider, needs no credential — the merchant keys resolve empty and the form is still built — and
 * `generateSignature()` is a local `md5`. Measured: no HTTP client is constructed on this path.
 *
 * The response carries a signature only this handler emits (`inputs` holding
 * `<input name="merchant_id" …>`), which is what distinguishes "the gateway amount is X" from the
 * bare 302 that `['auth','xss','setlocate','verified']` also produces.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED, 2026-12-03
 * -------------------------------------------------------------------------------------------------
 *   2 x 100.00 of goods, a 10% band, 25.00 of carriage, shopper inside the jurisdiction
 *
 *     stored orders.final_price (COD, same basket)     245.00   <- corrected by `GAP-143` (a)
 *     payfast hidden `amount`  BEFORE this fix         267.00   <- the band twice
 *     payfast hidden `amount`  AFTER  this fix         245.00
 *
 * The 22.00 is `G x r` on the gross: 220.00 x 10%.
 */
class GatewayPayableSingleTaxApplicationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    /**
     * Pull the gateway form's hidden `amount` out of the response the checkout answered with.
     *
     * Returned as a STRING and compared as a string-to-float, because the figure handed to a
     * provider is the formatted one: `processPayFast()` passes `$cartlist_final_price` through
     * unchanged, so what this reads is byte-for-byte what the gateway is told.
     */
    private function gatewayAmountFrom($response): ?string
    {
        $body = (string) $response->getContent();

        if (! str_contains($body, 'merchant_id')) {
            return null;
        }

        /* The handler builds `value='…'` with single quotes, inside a JSON string, so the body
           carries `value=\'245.00\'`. Match either quoting rather than assuming the encoder. */
        if (preg_match('/name=\\\\?"amount\\\\?"[^>]*?value=\\\\?\'([^\']*?)\\\\?\'/', $body, $m)) {
            return stripslashes($m[1]);
        }

        if (preg_match('/name=\\\\?"amount\\\\?"[^>]*?value=\\\\?"([^"]*?)\\\\?"/', $body, $m)) {
            return stripslashes($m[1]);
        }

        return null;
    }

    /**
     * THE PREMISE, SO A NULL AMOUNT CANNOT READ AS A PASS.
     *
     * Failure mode 1 and 2 of the project skill together: if `process-order` refused, or the route
     * did not exist, or the gateway branch was never reached, there is no `amount` in the body and
     * an assertion about its value would be satisfied by nothing at all.
     */
    public function test_premise_the_payfast_checkout_is_reached_and_states_an_amount(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();

        $response = $this->postTaxedCheckout('payfast');

        $this->assertNotSame(404, $response->status(), 'premise: process-order exists');
        $this->assertNotSame(500, $response->status(),
            'the checkout crashed: ' . substr((string) $response->getContent(), 0, 400));

        $amount = $this->gatewayAmountFrom($response);

        $this->assertNotNull($amount,
            'THE GATEWAY FORM WAS NOT REACHED, so every figure in this file would be vacuous. '
            . 'Status ' . $response->status() . ', body: '
            . substr((string) $response->getContent(), 0, 400));

        $this->assertStringNotContainsString('egate-t.paymera.cc', (string) $response->getContent(),
            'this case must not be driving a handler that calls a live provider');
    }

    /**
     * THE DEFECT: THE CARD IS CHARGED THE BAND TWICE.
     *
     * 2 x 100.00 at 10% with 25.00 of carriage. The applicable tax is 20.00 and the carriage is not
     * taxed, so the payable is 245.00. The shipped figure was 267.00 — the gross 220.00 (band once,
     * embedded by `Product::ProductPrice()`) plus the carriage plus a SECOND 22.00 derived from
     * that gross by `prepareFinalRequestData()`.
     */
    public function test_the_gateway_is_asked_for_the_single_banded_total(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();

        $amount = $this->gatewayAmountFrom($this->postTaxedCheckout('payfast'));
        $this->assertNotNull($amount, 'premise: the gateway form states an amount');

        $this->assertSame(245.00, round((float) $amount, 2),
            'THE AMOUNT SENT TO THE PAYMENT GATEWAY APPLIES THE MERCHANT\'S BAND TWICE. '
            . 'Measured 265.00 before this fix and 267.00 before `GAP-143` (a), against 245.00 '
            . 'owed and 245.00 stored in '
            . '`orders.final_price` for the same basket on the COD path. Read: ' . $amount);
    }

    /**
     * AND IT AGREES WITH THE ORDER THE SAME BASKET WRITES — `J18`, in the one shape that cannot be
     * satisfied by relabelling: two different paths, one basket, one number.
     *
     * COD writes the row through `PaymentService::getProductStatus()` from the cart payload;
     * payfast states its amount through `prepareFinalRequestData()` from the request. They were
     * two independent derivations of the same total and they disagreed by the band.
     */
    public function test_the_gateway_amount_equals_what_the_cod_path_records_for_the_same_basket(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();

        $amount = $this->gatewayAmountFrom($this->postTaxedCheckout('payfast'));
        $this->assertNotNull($amount, 'premise: the gateway form states an amount');

        /*
         * THE SAME BASKET, NOT A SECOND ONE — and the first version of this case got that wrong in
         * a way that read as the defect. A gateway checkout does NOT consume the cart (the order is
         * written on the gateway's return), so appending a second row gave the COD leg FOUR units
         * and it recorded 465.00 against the gateway's 265.00. The rows are left exactly as they
         * are; only the intake claim, which is keyed on the basket and payment type, is cleared so
         * the second post is not refused as a duplicate submission.
         */
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertSame(
            $this->ssQty,
            (int) \Illuminate\Support\Facades\DB::table('carts')
                ->where('store_id', $this->ssStore->id)->sum('qty'),
            'premise: the gateway leg left the basket untouched, so both legs price one basket'
        );

        $this->primeTaxedCheckout();
        $this->postTaxedCheckout('cod');

        /* RAW: `Order` is `Cachable` and `CLAUDE.md` records three measured false readings from an
           Eloquent read after a write. */
        $row = \Illuminate\Support\Facades\DB::table('orders')
            ->where('store_id', $this->ssStore->id)
            ->orderByDesc('id')->first();

        $this->assertNotNull($row, 'premise: the COD checkout wrote an order to compare against');

        $this->assertSame(round((float) $row->final_price, 2), round((float) $amount, 2),
            'THE SAME BASKET PRODUCES TWO DIFFERENT FINANCIAL RESULTS on two payment paths, which '
            . 'is what `J18` forbids. Gateway asked for ' . $amount . '; the COD order records '
            . $row->final_price . '.');
    }

    /**
     * INCLUSIVE PRICING IS NOT CHARGED THE BAND AT ALL — the ruling's *"Preserve explicit
     * inclusive-price behaviour"*, measured on the gateway rather than assumed from the cart.
     *
     * With the inclusive PAIR set the merchant declared the typed price final, so 2 x 100.00 plus
     * 25.00 of carriage is 225.00 and the 18.18 inside it is disclosed, never added. The shipped
     * figure was 243.18.
     */
    public function test_inclusive_pricing_asks_the_gateway_for_the_typed_price(): void
    {
        $this->seedTaxedCheckoutInclusive();
        $this->primeTaxedCheckout();

        $amount = $this->gatewayAmountFrom($this->postTaxedCheckout('payfast'));
        $this->assertNotNull($amount, 'premise: the gateway form states an amount');

        $this->assertSame(225.00, round((float) $amount, 2),
            'AN INCLUSIVE STORE\'S GATEWAY AMOUNT ADDS A BAND THE MERCHANT SAID WAS ALREADY IN THE '
            . 'PRICE. Measured 243.18 before this fix, against the owner\'s ruled 225.00. '
            . 'Read: ' . $amount);
    }

    /**
     * ZERO MOVEMENT FOR AN UNTAXED STORE, which is the overwhelming majority: a store with no
     * `tax_methods` row has no band to apply once or twice, and this correction must not touch it.
     */
    public function test_an_untaxed_basket_is_unchanged(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 0.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);
        $this->primeTaxedCheckout();

        $amount = $this->gatewayAmountFrom($this->postTaxedCheckout('payfast'));
        $this->assertNotNull($amount, 'premise: the gateway form states an amount');

        $this->assertSame(225.00, round((float) $amount, 2),
            'a basket with a 0% band must be charged goods plus carriage and nothing else. '
            . 'Read: ' . $amount);
    }

    /**
     * A COUPON IS SUBTRACTED ONCE AND THE TAXABLE BASIS FOLLOWS IT — `J18`, *"apply the legally
     * appropriate taxable basis after eligible discounts"* — and the gateway is asked for the same
     * figure the order records.
     *
     * A flat 50.00 coupon on the 2 x 100.00 gross basket with 25.00 of carriage. The cart allocates
     * the discount line by line and the band is applied once on what is left, so the merchandise
     * charge is 170.00 and the payable is 195.00. EXECUTED, not derived: the assertion below reads
     * the gateway form and the stored order and requires them equal.
     */
    public function test_a_coupon_is_taken_once_and_both_paths_agree(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);

        $coupon = \App\Models\Coupon::forceCreate([
            'coupon_name' => 'GW50', 'coupon_code' => 'GW50',
            'coupon_type' => 'flat', 'discount_amount' => 50,
            'coupon_limit' => 1000, 'coupon_limit_user' => 1000,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $this->ssStore->id,
        ]);
        (new \App\Models\Coupon)->flushCache();

        $this->primeTaxedCheckout();

        $amount = $this->gatewayAmountFrom($this->postTaxedCheckout('payfast', [
            'coupon_code' => $coupon->coupon_code,
        ]));
        $this->assertNotNull($amount, 'premise: the gateway form states an amount');

        $this->assertSame(195.00, round((float) $amount, 2),
            'a 50.00 coupon on a 220.00 gross basket with 25.00 of carriage leaves 195.00 payable. '
            . 'Read: ' . $amount);

        \Illuminate\Support\Facades\Cache::flush();
        $this->primeTaxedCheckout();
        $this->postTaxedCheckout('cod', ['coupon_code' => $coupon->coupon_code]);

        $row = \Illuminate\Support\Facades\DB::table('orders')
            ->where('store_id', $this->ssStore->id)->orderByDesc('id')->first();

        $this->assertNotNull($row, 'premise: the COD leg wrote an order');
        $this->assertSame(round((float) $row->final_price, 2), round((float) $amount, 2),
            'the gateway and the order disagree on a couponed basket: gateway ' . $amount
            . ', order ' . $row->final_price);
    }

    private function seedTaxedCheckoutInclusive(): void
    {
        $this->seedTaxedCheckout(100.00, 2, 10.0, 25.00, [
            'price_type' => 'inclusive', 'shop_price' => 'including', 'checkout_price' => 'including',
        ]);
    }
}
