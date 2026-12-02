<?php

namespace App\Support\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\Tax;
use App\Models\TaxOption;

/**
 * `GAP-143` (a) / work-queue `S21.4` — THE CORRECTED TAX DERIVATION, PREPARED AND NOT LANDED.
 * =================================================================================================
 *
 * THE DEFECT, MEASURED END TO END THROUGH THE SHIPPED COD CHECKOUT (2026-12-02).
 * -------------------------------------------------------------------------------------------------
 * `Product::ProductPrice()` adds the merchant's band to the line price whenever `price_type` is
 * anything but the inclusive PAIR, so the figure every cart reader calls `final_price` is already
 * TAX-INCLUSIVE. `ApiController::cart_list()` then hands THAT figure to
 * `Cart::getProductTaxAmount()` and adds the answer to the total. The band therefore lands twice,
 * and the second one compounds because it is taken on the first one's output:
 *
 *     cart original_price      200.00   2 x 100.00 of goods, as the merchant typed them
 *     cart total_final_price   220.00   ProductPrice() added the 10% band
 *     cart tax_price            22.00   10% of 220.00 -- the SECOND application
 *     cart total_sub_price     242.00   220.00 + 22.00
 *     orders.final_price       267.00   total_sub_price + delivery_price 25.00
 *
 * A single application of the merchant's own band on 200.00 of goods plus 25.00 of carriage is
 * **245.00**. The excess is `G x r x (1 + r)` -- 22.00 here, not 20.00, because the second
 * application lands on 220.00 rather than on 200.00.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY 245.00 IS NOT THIS CLASS'S OPINION: THE SHIPPED PRODUCT ANSWERS IT TWICE
 * -------------------------------------------------------------------------------------------------
 * Two shipped paths already produce 245.00 on the same basket, which is a stronger authority than
 * any arithmetic written here:
 *
 *   1. `PaymentController::whatsapp()` charges 245.00. It derives its total before any
 *      jurisdiction is known, so the cart's `tax_price` is 0.00 at that moment and the expression
 *      reduces to the tax-inclusive subtotal plus carriage. Its stored components do NOT reconcile
 *      (expected 289.00, claimed 245.00) -- the path with the wrong RECORD has the right CHARGE.
 *   2. The same COD writer charges 245.00 for a shopper OUTSIDE the band's jurisdiction, because
 *      `getProductTaxAmount()` then adds nothing while `ProductPrice()` has already embedded the
 *      band. Same code, same basket, one fixture field changed.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS IS, AND THE ONE PROPERTY THAT MAKES THE DUPLICATION SAFE
 * -------------------------------------------------------------------------------------------------
 * It computes no price of its own. It asks `Product::ProductPrice()` -- the shipped engine -- for
 * the line figure, INVERTS that engine's own expression to recover the base it started from, and
 * then **re-applies the band and checks that it reproduces the engine's answer**. When it does not,
 * `self_check` is false and the caller is told the derivation could not be explained rather than
 * handed a breakdown that would be a lie. That is the discipline
 * `App\Services\Commerce\PriceExplanation` already uses here, and the reason this class cannot
 * drift when `J18` or a flash-sale rule changes the engine: it stops answering instead of
 * answering wrongly. It therefore reimplements none of the discount, flash-sale, variant or
 * wholesale logic. The only arithmetic it owns is the band, which is the thing under correction.
 *
 * The jurisdiction's own rate is likewise RECOVERED from the shipped filter rather than re-read
 * from `tax_methods`: {@see jurisdictionRateFor()} probes `Cart::getProductTaxAmount()` with a
 * known base and inverts whichever of its two formulas the store's options select. So "which
 * methods apply to this shopper" stays the shipped answer, four jurisdiction branches included.
 *
 * -------------------------------------------------------------------------------------------------
 * IT IS WIRED INTO NOTHING, AND THAT IS ASSERTED
 * -------------------------------------------------------------------------------------------------
 * `CLAUDE.md` §2 reserves "material changes to prices/payments" to the owner, and the gap register
 * says so for this row in as many words: *"Not fixed here: it changes what every taxed order is
 * charged."* So no order writer, cart reader or payment service calls this class.
 * `Tests\Unit\Commerce\SingleTaxApplicationTest` asserts that absence over `app/` with comments
 * stripped by the tokenizer -- prose naming this class can neither satisfy nor break it -- and
 * asserts `config('commerce.single_tax_application.enabled')` is false. The prepared wiring, and
 * the inversion of the pin that currently records the 267.00, are a diff in
 * `docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md` and are NOT applied.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO CANDIDATE CHARGES, AND THE ONLY PLACE THEY DISAGREE
 * -------------------------------------------------------------------------------------------------
 * `charge_price_as_typed`            the band is part of the price for every shopper; a
 *                                    jurisdiction restricts the ADDITION only.
 * `charge_jurisdiction_conditional`  the band applies only where the merchant restricted it, so a
 *                                    shopper outside it pays the net price.
 *
 * They are EQUAL for a shopper inside the jurisdiction -- 245.00 on the fixture above -- so the
 * overcharge finding does not depend on the choice. They differ only outside it, and that
 * difference is the owner's question. `charge` returns whichever one
 * `config('commerce.single_tax_application.jurisdiction_conditional_band')` names, and
 * `charges_agree` says whether this basket reached the question at all.
 */
final class SingleTaxApplication
{
    /** `orders.product_price` stays tax-inclusive; `tax_price` becomes a disclosure. */
    public const CONVENTION_GROSS = 'gross_base';

    /** `orders.product_price` becomes net goods; `tax_price` stays additive. */
    public const CONVENTION_NET = 'net_base';

    /** The base `jurisdictionRateFor()` probes the shipped filter with. Any positive value works. */
    private const PROBE_BASE = 100.0;

    /** Has the owner authorised the corrected charge? Shipped state: no. */
    public static function isLanded(): bool
    {
        return (bool) config('commerce.single_tax_application.enabled', false);
    }

    public static function convention(): string
    {
        $convention = (string) config('commerce.single_tax_application.convention', self::CONVENTION_GROSS);

        return in_array($convention, [self::CONVENTION_GROSS, self::CONVENTION_NET], true)
            ? $convention
            : self::CONVENTION_GROSS;
    }

    public static function bandIsJurisdictionConditional(): bool
    {
        return (bool) config('commerce.single_tax_application.jurisdiction_conditional_band', false);
    }

    /**
     * Is this store's pricing inclusive? THE PAIR, never either half.
     *
     * Ten sites in `app/` test `price_type == 'inclusive' && shop_price == 'including'` together,
     * so a merchant who sets one without the other gets the EXCLUSIVE behaviour. Reading one alone
     * here would make this class disagree with the engine it is explaining.
     */
    public static function pricingIsInclusive($storeId): bool
    {
        $options = TaxOption::where('store_id', $storeId)->pluck('value', 'name')->toArray();

        return ($options['price_type'] ?? null) === 'inclusive'
            && ($options['shop_price'] ?? null) === 'including';
    }

    /**
     * The corrected derivation for one basket.
     *
     * AUTHORISES NOTHING, exactly as `PriceExplanation` does not: it reads whichever products and
     * store the caller names, and `Product` carries no effective global scope, so every caller must
     * derive the target from the authenticated principal and never from request input.
     *
     * @param  string  $slug  the store slug, as the engine's own signature takes it
     * @param  mixed  $storeId
     * @param  list<array{product_id: int|string, variant_id?: int|string|null, qty: int|string, tax_id?: int|string|null}>  $lines
     * @param  float  $deliveryPrice  the selected shipping method's cost, server-derived
     * @param  float  $couponPrice  the allocated basket discount, server-derived
     * @return array<string, mixed>
     */
    public static function forBasket(
        string $slug,
        $storeId,
        array $lines,
        float $deliveryPrice = 0.0,
        float $couponPrice = 0.0,
        $countryId = null,
        $stateId = null,
        $cityId = null
    ): array {
        $inclusive = self::pricingIsInclusive($storeId);

        $grossGoods = 0.0;
        $containedTax = 0.0;
        $jurisdictionTax = 0.0;
        $secondApplication = 0.0;
        $selfCheck = true;
        $notes = [];

        foreach ($lines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $variantId = (int) ($line['variant_id'] ?? 0);
            $qty = (int) ($line['qty'] ?? 0);

            if ($productId <= 0 || $qty <= 0) {
                $selfCheck = false;
                $notes[] = 'a line named no product or no quantity, so this basket is not explained';

                continue;
            }

            /* THE ENGINE'S OWN ANSWER. Not recomputed: flash sales, the J17 sale-price guard,
               variants and the wholesale price list all live in there. */
            $lineGross = (float) Product::ProductPrice($slug, $productId, $variantId) * $qty;
            $grossGoods += $lineGross;

            /* The rate the ENGINE embedded: `Tax::tax_methods()` with NO jurisdiction filter,
               because that is the set the engine walks. Using the filtered set here would make the
               inversion disagree with the figure it is inverting for exactly the shopper this
               correction has to get right -- the one outside the band. */
            $embeddedRate = self::embeddedRateFor($productId);

            /*
             * THE TAX CONTAINED IN `$lineGross`, in whichever shape the engine produced it.
             *
             *   exclusive  the engine computed `gross = base * (1 + r/100)`, so the contained tax
             *              is `gross - gross / (1 + r/100)`, and re-applying must give `gross` back.
             *   inclusive  the engine added nothing; the merchant typed a price that already
             *              contains the band, whose share is `gross * r / (100 + r)` -- the same
             *              expression `Tax::TaxCount()`'s inclusive arm uses.
             */
            if ($embeddedRate <= 0.0) {
                $lineContained = 0.0;
            } elseif ($inclusive) {
                $lineContained = $lineGross * $embeddedRate / (100 + $embeddedRate);
            } else {
                $engineBase = $lineGross / (1 + $embeddedRate / 100);
                $lineContained = $lineGross - $engineBase;

                /* THE SELF-CHECK. Re-apply the band and demand the engine's own figure back. A
                   disagreement means the engine no longer embeds the band this way, and this class
                   must stop explaining rather than assert a figure. */
                $reapplied = $engineBase * (1 + $embeddedRate / 100);

                if (abs($reapplied - $lineGross) > 0.005) {
                    $selfCheck = false;
                    $notes[] = sprintf(
                        'product %d: re-applying %.4f%% to the recovered base %.4f gave %.4f, not '
                            . 'the engine\'s %.4f, so the engine no longer embeds the band this way',
                        $productId, $embeddedRate, $engineBase, $reapplied, $lineGross
                    );
                }
            }

            $containedTax += $lineContained;
            $lineNet = $lineGross - $lineContained;

            if (! empty($line['tax_id'])) {
                /* WHAT THE JURISDICTION SAYS IS OWED, on the NET base, at the rate the shipped
                   filter answers for this shopper. The shipped cart hands the filter the GROSS
                   line, which is the defect; the base is the whole correction. */
                $jurisdictionRate = self::jurisdictionRateFor($line['tax_id'], $storeId, $countryId, $stateId, $cityId, $inclusive);
                $jurisdictionTax += $lineNet * $jurisdictionRate / 100;

                /* AND WHAT THE SHIPPED CART ADDS TODAY, by doing exactly what `cart_list` does --
                   hand the GROSS line to the filter and add the answer -- so the excess below is
                   derived here rather than copied from a measurement that could go stale. */
                $secondApplication += (float) Cart::getProductTaxAmount(
                    $line['tax_id'], $lineGross, $storeId, $cityId, $stateId, $countryId, true
                );
            }
        }

        $grossGoods = round($grossGoods, 2);
        $containedTax = round($containedTax, 2);
        $netGoods = round($grossGoods - $containedTax, 2);
        $jurisdictionTax = round($jurisdictionTax, 2);
        $secondApplication = round($secondApplication, 2);
        $deliveryPrice = round($deliveryPrice, 2);
        $couponPrice = round($couponPrice, 2);

        if ($inclusive) {
            $notes[] = 'inclusive pricing: the band is contained in the typed price and is never added';
        }

        $asTyped = round($grossGoods + $deliveryPrice - $couponPrice, 2);
        $conditional = round($netGoods + $jurisdictionTax + $deliveryPrice - $couponPrice, 2);
        $shipped = round($grossGoods + $secondApplication + $deliveryPrice - $couponPrice, 2);

        $charge = self::bandIsJurisdictionConditional() ? $conditional : $asTyped;

        /* Under the NET convention `product_price` is the net goods in both readings; what moves is
           which tax figure is the additive one. With the band unconditional the tax charged IS the
           contained band (net + contained = gross); with it conditional it is the jurisdiction's. */
        $netConventionTax = self::bandIsJurisdictionConditional() ? $jurisdictionTax : $containedTax;

        return [
            'inclusive_pricing' => $inclusive,
            'gross_goods' => $grossGoods,
            'net_goods' => $netGoods,
            'contained_tax' => $containedTax,
            'jurisdiction_tax' => $jurisdictionTax,
            'second_application' => $secondApplication,
            'delivery_price' => $deliveryPrice,
            'coupon_price' => $couponPrice,
            'charge_price_as_typed' => $asTyped,
            'charge_jurisdiction_conditional' => $conditional,
            'charges_agree' => abs($asTyped - $conditional) < 0.005,
            'charge' => $charge,
            'shipped_charge' => $shipped,
            'excess' => round($shipped - $charge, 2),
            'components' => [
                /*
                 * `product_price` keeps the figure the storefront already prints. `tax_price`
                 * DISCLOSES the band inside it, so the parts no longer SUM to the total and
                 * `OrderTotalReconciler`'s component map would have to say so.
                 */
                self::CONVENTION_GROSS => [
                    'product_price' => $grossGoods,
                    'tax_price_disclosed' => $containedTax,
                    'delivery_price' => $deliveryPrice,
                    'coupon_price' => $couponPrice,
                    'final_price' => $charge,
                ],
                /*
                 * `product_price` becomes the net goods and `tax_price` stays additive, so the row
                 * keeps reconciling against the EXISTING component map -- at the cost of moving
                 * every price `ProductPrice()` feeds, most of them display.
                 */
                self::CONVENTION_NET => [
                    'product_price' => $netGoods,
                    'tax_price' => $netConventionTax,
                    'delivery_price' => $deliveryPrice,
                    'coupon_price' => $couponPrice,
                    'final_price' => $charge,
                ],
            ],
            'self_check' => $selfCheck,
            'notes' => $notes,
        ];
    }

    /**
     * The band `ProductPrice()` embeds for this product: the rates of `Tax::tax_methods()`, summed,
     * WITH NO JURISDICTION FILTER, because that is the set the engine walks.
     */
    private static function embeddedRateFor(int $productId): float
    {
        $product = Product::find($productId);

        if (! $product) {
            return 0.0;
        }

        $tax = Tax::find($product->tax_id);

        if (! $tax) {
            return 0.0;
        }

        $rate = 0.0;

        foreach ($tax->tax_methods() as $method) {
            $rate += (float) $method->tax_rate;
        }

        return $rate;
    }

    /**
     * The rate the SHIPPED jurisdiction filter applies for this shopper, recovered by probing it.
     *
     * Reading `tax_methods` again and re-implementing the four country/state/city branches would be
     * a second copy of a decision the shipped code already makes -- the hazard `CLAUDE.md` records
     * as "a second copy of a brace walk". Instead: hand `Cart::getProductTaxAmount()` a known base
     * and invert whichever of its two formulas this store's options select.
     *
     *     exclusive   it answers `base * r / 100`           so  r = 100 * answer / base
     *     inclusive   it answers `base * r / (100 + r)`     so  r = 100 * answer / (base - answer)
     *
     * A shopper the merchant restricted out gets 0.00 from the filter and therefore a rate of 0.00,
     * which is the whole point of the `jurisdiction_conditional_band` reading.
     */
    private static function jurisdictionRateFor($taxId, $storeId, $countryId, $stateId, $cityId, bool $inclusive): float
    {
        $answer = (float) Cart::getProductTaxAmount(
            $taxId, self::PROBE_BASE, $storeId, $cityId, $stateId, $countryId, true
        );

        if ($answer <= 0.0) {
            return 0.0;
        }

        if (! $inclusive) {
            return 100 * $answer / self::PROBE_BASE;
        }

        /* An inclusive answer equal to the whole base would mean a rate of infinity; the filter
           cannot produce it (it is `base * r / (100 + r)`, strictly below `base`), but a future
           change could, and a division by zero in a money derivation is not an acceptable failure. */
        if (self::PROBE_BASE - $answer <= 0.0) {
            return 0.0;
        }

        return 100 * $answer / (self::PROBE_BASE - $answer);
    }
}
