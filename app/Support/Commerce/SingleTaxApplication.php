<?php

namespace App\Support\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\Tax;
use App\Models\TaxOption;

/**
 * `GAP-143` (a) / work-queue `S21.4` — THE SINGLE TAX APPLICATION.  **LANDED 2026-12-03.**
 * =================================================================================================
 *
 * AUTHORITY: `docs/development/OWNER-RULINGS-2026-12-03.md` §1, which answers the three questions
 * this class was written inert to ask.
 *
 *   * **Q1 APPROVED** — *"Correct the duplicated and compounded tax calculation across every
 *     affected checkout path. The exclusive-tax fixture must charge **245.00**, not 267.00; the
 *     inclusive-tax fixture **225.00**, not 243.18."*
 *   * **Q2 `net_base` APPROVED** for **newly calculated orders** — `product_price` = net merchandise
 *     value before separately recorded tax, `tax_price` = the applicable tax, `delivery_price` =
 *     shipping, `coupon_price` = the recorded discount, and ***`final_price` must reconcile against
 *     the correctly defined components.*** Binding: *"Do not assume existing historical rows
 *     already follow this representation."*
 *   * **Q3** — *"Jurisdiction restrictions determine applicable taxation, not merely whether a
 *     second amount is added … Preserve explicit inclusive-price behaviour. Do not invent statutory
 *     tax obligations — where the actual legal requirement is unknown, isolate that configuration
 *     decision rather than choosing one."*  {@see nonApplicableBandIsRemovedFromPrice()} is that
 *     isolation, and it is reported to the owner rather than decided here.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFECT THAT WAS CORRECTED, MEASURED END TO END THROUGH THE SHIPPED COD CHECKOUT (2026-12-02)
 * -------------------------------------------------------------------------------------------------
 * `Product::ProductPrice()` adds the merchant's band to the line price whenever `price_type` is
 * anything but the inclusive PAIR, so the figure every cart reader calls `final_price` is already
 * TAX-INCLUSIVE. `ApiController::cart_list()` then handed THAT figure to
 * `Cart::getProductTaxAmount()` and added the answer to the total. The band therefore landed twice,
 * and the second one compounded because it was taken on the first one's output:
 *
 *     cart original_price      200.00   2 x 100.00 of goods, as the merchant typed them
 *     cart total_final_price   220.00   ProductPrice() added the 10% band
 *     cart tax_price            22.00   10% of 220.00 -- the SECOND application
 *     cart total_sub_price     242.00   220.00 + 22.00
 *     orders.final_price       267.00   total_sub_price + delivery_price 25.00
 *
 * A single application of the merchant's own band on 200.00 of goods plus 25.00 of carriage is
 * **245.00**. The excess was `G x r x (1 + r)` -- 22.00 here, not 20.00, because the second
 * application landed on 220.00 rather than on 200.00.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY 245.00 WAS NEVER THIS CLASS'S OPINION: THE SHIPPED PRODUCT ANSWERED IT TWICE
 * -------------------------------------------------------------------------------------------------
 * Two shipped paths already produced 245.00 on the same basket before any correction, which is a
 * stronger authority than any arithmetic written here:
 *
 *   1. `PaymentController::whatsapp()` charged 245.00. It derives its total before any
 *      jurisdiction is known, so the cart's `tax_price` was 0.00 at that moment and the expression
 *      reduced to the tax-inclusive subtotal plus carriage. Its stored components did NOT reconcile
 *      (expected 289.00, claimed 245.00) -- the path with the wrong RECORD had the right CHARGE.
 *   2. The same COD writer charged 245.00 for a shopper OUTSIDE the band's jurisdiction, because
 *      `getProductTaxAmount()` then added nothing while `ProductPrice()` had already embedded the
 *      band. Same code, same basket, one fixture field changed.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS CLASS IS, AND THE ONE PROPERTY THAT MAKES IT SAFE
 * -------------------------------------------------------------------------------------------------
 * **IT COMPUTES NO PRICE AND IT IS NOT A SECOND PRICING ENGINE** -- which the `J18` ruling forbids
 * in as many words (*"No parallel pricing engine"*). It asks `Product::ProductPrice()` -- the
 * shipped engine -- for the line figure, INVERTS that engine's own expression to recover the base it
 * started from, and then **re-applies the band and checks that it reproduces the engine's answer.**
 * When it does not, the line is reported as NOT carrying an embedded band and the caller keeps the
 * pre-correction treatment for that line, which is the correct treatment for a base that never
 * contained the band. That is the discipline `App\Services\Commerce\PriceExplanation` already uses
 * here, and the reason this class cannot drift when a flash-sale, wholesale or `ProductPricing` rule
 * changes the engine: it stops explaining instead of explaining wrongly. It therefore reimplements
 * none of the discount, flash-sale, variant or wholesale logic. The only arithmetic it owns is the
 * band, which is the thing that was under correction.
 *
 * The jurisdiction's own rate is likewise **RECOVERED by probing the shipped filter** rather than
 * re-read from `tax_methods`: {@see jurisdictionRateFor()} hands `Cart::getProductTaxAmount()` a
 * known base and inverts whichever of its two formulas the store's options select. So "which
 * methods apply to this shopper" stays the shipped answer, four jurisdiction branches included.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE INVARIANTS THE CALLERS DEPEND ON
 * -------------------------------------------------------------------------------------------------
 * For every line, with `charge` the amount charged for that line's merchandise and `tax` the
 * applicable tax inside it:
 *
 *   1. **THE TAX IS NEVER ADDED, ONLY EXTRACTED.** `charge` is the engine's own figure (or, under
 *      the isolated reading, the engine's figure with a non-applicable band taken back out). It is
 *      never `engine figure + tax`, which was the defect.
 *   2. **`charge - tax` IS THE NET**, so `net + tax = charge` exactly, which is what lets
 *      `orders.{product_price,tax_price,delivery_price,coupon_price}` reconcile against
 *      `final_price` under `net_base`.
 *   3. **SHIPPING IS NEVER IN THE BASE.** The owner's constraint is *"Shipping must not become
 *      newly taxable through this repair"*; this class is only ever handed merchandise, and
 *      `Tests\Feature\Commerce\SingleTaxApplicationLandedChargeTest` asserts that a carriage change
 *      moves `delivery_price` and leaves `tax_price` alone.
 *
 * -------------------------------------------------------------------------------------------------
 * WHO MAY CALL THIS, AND WHY THAT IS A RATCHET
 * -------------------------------------------------------------------------------------------------
 * `Tests\Unit\Commerce\SingleTaxApplicationTest::test_only_the_declared_callers_read_the_derivation`
 * enumerates the SAFE set over `app/` with comments stripped by the tokenizer: the two cart readers,
 * the order-component helper and this file. Anything else is a finding by default, so an unthought-of
 * spelling -- an alias, a `::class` in a container binding, a string handed to `app()` -- is caught
 * rather than missed. It was an "is wired into nothing" census until the owner ruled; inverting it
 * rather than deleting it is what keeps the caller set a decision.
 */
final class SingleTaxApplication
{
    /*
     * THE TWO CONVENTIONS ARE KEYS INTO {@see forBasket()}'s `components` MAP, NOT SWITCHES.
     *
     * They were briefly a `config('commerce.single_tax_application.convention')` flag and that was
     * WRONG IN A WAY WORTH RECORDING, because a dead switch is a false statement about the system:
     * nothing read it, so setting it to `gross_base` moved nothing while the config file said it
     * would. It cannot BE a switch either, because owner ruling 2026-12-03 §1 Q2 requires that
     * *"final_price must reconcile against the correctly defined components"* and under
     * `gross_base` the components do not sum to the total by construction — the tax sits inside
     * `product_price`. So `gross_base` is an unreconcilable state and a flag offering it would
     * offer a state no decision authorises.
     *
     * `net_base` is implemented unconditionally in
     * {@see \App\Support\Commerce\OrderPriceComponents::productPriceFor()}. Both maps are still
     * ANSWERED here so the trade-off the owner was shown stays measured rather than remembered;
     * `SingleTaxApplicationTest::test_only_the_net_convention_reconciles_against_the_shipped_reconciler`
     * is what prices it, in both directions.
     */

    /** `orders.product_price` stays tax-inclusive; `tax_price` becomes a disclosure. NOT RULED. */
    public const CONVENTION_GROSS = 'gross_base';

    /** `orders.product_price` is net merchandise; `tax_price` is additive. **THE RULED CONVENTION.** */
    public const CONVENTION_NET = 'net_base';

    /** A non-applicable band stays inside the price; the jurisdiction governs the RECORD. */
    public const BAND_STAYS_IN_PRICE = 'stays_in_price';

    /** A non-applicable band is taken back out of the price, so such a shopper pays the net. */
    public const BAND_REMOVED_FROM_PRICE = 'removed_from_price';

    /** The base `jurisdictionRateFor()` probes the shipped filter with. Any positive value works. */
    private const PROBE_BASE = 100.0;

    /** Tolerance for "the engine's figure came back" and for every money comparison here. */
    private const EPSILON = 0.005;

    /*
     * THERE IS NO `isLanded()` AND NO KILL SWITCH, AND THAT IS DELIBERATE.
     *
     * One existed for part of this change, reading
     * `config('commerce.single_tax_application.enabled')`, and the REVERT CHECK is what exposed it:
     * setting it `false` reddened exactly one assertion — the one about the flag itself — while
     * all twelve measured charges stayed corrected. Nothing consulted it. A flag that does nothing
     * is worse than no flag, because a deployer setting it would believe a charge had moved when it
     * had not.
     *
     * AND IT MUST NOT BE MADE LIVE EITHER. Owner ruling 2026-12-03 §1 Q1 APPROVED the correction
     * across *"every affected checkout path"*; there is no authorised state in which the
     * pre-correction charge is restored, so an `off` position would be a state no decision
     * supports, on the very subject `CLAUDE.md` §2 reserves to the owner.
     *
     * WHAT THE HISTORICAL REPORT NEEDS INSTEAD, since that was the flag's stated purpose: the
     * pre-correction arithmetic is ANSWERED, not switched. {@see forBasket()} returns
     * `pre_correction_charge` and `pre_correction_charge_guest` beside `charge`, computed from the
     * same primitives, so `HistoricalTaxOverchargeReport` reads both answers from one call without
     * anything needing to be put back into a wrong state to get them.
     *
     * `SingleTaxApplicationTest::test_the_configuration_carries_no_flag_that_nothing_reads` keeps
     * this honest for whatever is added next: every key under
     * `commerce.single_tax_application` must be consulted by source under `app/`.
     */

    /**
     * THE ISOLATED CONFIGURATION DECISION, REPORTED TO THE OWNER AND NOT CHOSEN HERE.
     *
     * The owner ruled that *"jurisdiction restrictions determine applicable taxation"*, and that is
     * implemented unconditionally: {@see lineComponents()} always takes the APPLICABLE rate -- the
     * one the shipped filter answers for this shopper -- as the tax charged and recorded. What the
     * ruling deliberately does not settle, because it depends on a statutory position this
     * repository cannot know, is **what becomes of a band the engine embedded for a shopper the
     * merchant excluded**:
     *
     *   `stays_in_price`        (the shipped default) the price the shopper was shown is honoured,
     *                           the applicable tax is 0.00 and the whole amount is merchandise. No
     *                           charge moves for such a shopper relative to the corrected baseline,
     *                           and the VAT record becomes internally honest: nothing is recorded as
     *                           tax and nothing is claimed to be.
     *
     *   `removed_from_price`    the band is not applicable, so it is not charged: such a shopper
     *                           pays the net price. Measured on the reference fixture: 225.00 rather
     *                           than 245.00. This is a further reduction in what a shopper is
     *                           charged, for a case the owner's Q1 figures do not cover.
     *
     * The default is `stays_in_price` because it moves no charge the ruling did not name. The
     * alternative is a material price change and is the owner's to authorise.
     */
    public static function nonApplicableBandIsRemovedFromPrice(): bool
    {
        return (string) config('commerce.single_tax_application.non_applicable_band', self::BAND_STAYS_IN_PRICE)
            === self::BAND_REMOVED_FROM_PRICE;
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
     * THE CORRECTED SPLIT FOR ONE CART LINE. This is the method both cart readers call.
     *
     * It answers what that line's merchandise is CHARGED and how much applicable tax is INSIDE that
     * charge. It never answers "the tax to add", because adding a tax to a figure that already
     * contains it is the defect.
     *
     * @param  array{
     *     pre_discount: float,   the line total the engine produced, BEFORE its share of the coupon
     *     discount: float,       this line's share of the basket discount, in the same (gross) basis
     *     product_id: int|string,
     *     variant_id?: int|string|null,
     *     qty: int|string,
     *     tax_id?: int|string|null
     * }  $line
     * @param  string  $slug  the store slug, as the engine's own signature takes it
     * @param  mixed  $storeId
     * @return array{
     *     charge: float, tax: float, net: float, embedded_rate: float, applicable_rate: float,
     *     band_was_embedded: bool, charge_if_band_stays: float, charge_if_band_removed: float,
     *     pre_correction_charge: float, pre_correction_charge_guest: float, notes: list<string>
     * }
     */
    public static function lineComponents(
        array $line,
        string $slug,
        $storeId,
        $countryId = null,
        $stateId = null,
        $cityId = null,
        ?bool $inclusive = null,
        ?float $applicableRate = null
    ): array {
        $inclusive ??= self::pricingIsInclusive($storeId);

        $preDiscount = (float) ($line['pre_discount'] ?? 0.0);
        $discount = max(0.0, (float) ($line['discount'] ?? 0.0));
        $grossAfterDiscount = max(0.0, $preDiscount - $discount);
        $taxId = $line['tax_id'] ?? null;

        $notes = [];

        if (empty($taxId)) {
            /* No tax class on the product: there is nothing to extract and nothing to add. This is
               the overwhelmingly common case and it must be bit-identical to the pre-correction
               behaviour, which also added nothing. */
            return [
                'charge' => $grossAfterDiscount,
                'tax' => 0.0,
                'net' => $grossAfterDiscount,
                'embedded_rate' => 0.0,
                'applicable_rate' => 0.0,
                'band_was_embedded' => false,
                'charge_if_band_stays' => $grossAfterDiscount,
                'charge_if_band_removed' => $grossAfterDiscount,
                'pre_correction_charge' => $grossAfterDiscount,
                'pre_correction_charge_guest' => $grossAfterDiscount,
                'notes' => $notes,
            ];
        }

        $embeddedRate = self::embeddedRateForTax($taxId);

        /*
         * `$applicableRate` IS NORMALLY THE JURISDICTION'S ANSWER, AND IS PASSED IN BY EXACTLY ONE
         * CALLER: THE MERCHANT'S TILL (`GAP-1398`).
         *
         * A counter sale has no destination. `ProductController::addToCart()` and
         * `PosController::store()` apply `Tax::tax_methods()` with NO jurisdiction filter -- the
         * same set `ProductPrice()` embeds -- because there is no shipping address to filter
         * against, and that is the till's existing rate choice, not a new one. Handing those
         * handlers the jurisdiction filter's answer would make it 0 for every method that names a
         * country (the filter requires a match on ids a till sale does not have), so the till would
         * charge the gross while RECORDING no tax: a false VAT record, and a worse defect than the
         * one being corrected. The owner's Q3 is explicit that a statutory position must not be
         * invented, so the till's rate is preserved rather than reinterpreted.
         *
         * Nothing else may pass it. `SingleTaxApplicationTest::test_only_the_declared_callers_read_the_derivation`
         * enumerates the callers, and the storefront readers pass nothing here.
         */
        $applicableRate ??= self::jurisdictionRateFor($taxId, $storeId, $countryId, $stateId, $cityId, $inclusive);

        /*
         * WHAT THE PRE-CORRECTION CODE CHARGED FOR THIS LINE, derived here rather than copied from a
         * measurement that could go stale. Both cart readers did exactly this: hand the GROSS line
         * to the shipped filter and ADD the answer. `HistoricalTaxOverchargeReport` reads it to
         * state the per-order excess without re-implementing the defect, and
         * `SingleTaxApplicationLandedChargeTest` reads it to assert that the excess really was
         * removed rather than merely relabelled.
         */
        $preCorrectionAddition = (float) Cart::getProductTaxAmount(
            $taxId, $grossAfterDiscount, $storeId, $cityId, $stateId, $countryId, true
        );

        /*
         * TWO PRE-CORRECTION MODELS, BECAUSE THE TWO READERS DISAGREED AND THE HISTORICAL
         * ASSESSMENT HAS TO TELL THEM APART (`orders.is_guest`).
         *
         *   pre_correction_charge        `ApiController::cart_list()`, the SIGNED-IN reader. It
         *                               added the figure with NO inclusive exemption, which is
         *                               where the measured 267.00 and 243.18 came from.
         *   pre_correction_charge_guest  `Cart::cart_list_cookie()`, the GUEST reader. It carried
         *                               `($is_inclusive_tax ? 0 : $tax_price)`, so under inclusive
         *                               pricing it already charged correctly -- which is why the
         *                               same basket cost a signed-in shopper 18.18 more
         *                               (`GAP-1392`).
         */
        $preCorrectionCharge = $grossAfterDiscount + $preCorrectionAddition;
        $preCorrectionChargeGuest = $grossAfterDiscount + ($inclusive ? 0.0 : $preCorrectionAddition);

        if ($inclusive) {
            /*
             * THE MERCHANT SAID THE TYPED PRICE ALREADY CONTAINS THE TAX, so the engine added
             * nothing and the applicable share is EXTRACTED -- `gross x r / (100 + r)`, the same
             * expression `Tax::TaxCount()`'s inclusive arm and `getProductTaxAmount()`'s inclusive
             * branch use. The charge is the typed price, which is the owner's constraint *"Preserve
             * explicit inclusive-price behaviour"* and is why the isolated reading below does not
             * apply to an inclusive store: there is no band to take back out of a price the
             * merchant declared as final.
             *
             * The guest cart carried `($is_inclusive_tax ? 0 : $tax_price)` and the signed-in cart
             * carried no exemption at all, so a shopper who signed in was charged the contained
             * share on top. That asymmetry is closed by this branch being the only inclusive
             * arithmetic either reader has.
             */
            $tax = $applicableRate > 0.0
                ? $grossAfterDiscount * $applicableRate / (100 + $applicableRate)
                : 0.0;
            $charge = $grossAfterDiscount;
            $notes[] = 'inclusive pricing: the band is contained in the typed price and is never added';

            return [
                'charge' => $charge,
                'tax' => $tax,
                'net' => $charge - $tax,
                'embedded_rate' => $embeddedRate,
                'applicable_rate' => $applicableRate,
                'band_was_embedded' => true,
                /* The isolated reading does NOT apply to an inclusive store: the merchant declared
                   the typed price final, so there is no band to take back out of it. That is the
                   ruling's *"Preserve explicit inclusive-price behaviour"*, and the two readings are
                   therefore equal here however the flag is set. */
                'charge_if_band_stays' => $charge,
                'charge_if_band_removed' => $charge,
                'pre_correction_charge' => $preCorrectionCharge,
                'pre_correction_charge_guest' => $preCorrectionChargeGuest,
                'notes' => $notes,
            ];
        }

        /*
         * EXCLUSIVE PRICING. DID THE HOST ENGINE PRODUCE THIS LINE PRICE?
         *
         * `ProductPrice()` multiplies the typed price by `(1 + r/100)`, so inverting that expression
         * recovers the typed price -- BUT ONLY IF THE LINE CAME FROM THAT ENGINE. It may not have:
         * with `WholesaleProduct` active the cart readers never call `ProductPrice()` at all
         * (`GAP-346`), and `ProductPricing` overwrites the line with a rule price on the next
         * statement. Such a figure carries NO embedded band, and inverting it would subtract a tax
         * that is not there -- an UNDER-charge and a false VAT record, which is the mirror image of
         * the defect being corrected.
         *
         * So the engine is ASKED, and its answer compared with the line the cart actually built. On
         * disagreement this line is reported as not carrying an embedded band and the caller keeps
         * the pre-correction treatment, which for an un-banded base is the CORRECT treatment. That
         * is the self-check discipline of `PriceExplanation`: stop explaining rather than explain
         * wrongly.
         */
        $enginePerUnit = (float) Product::ProductPrice(
            $slug, (int) ($line['product_id'] ?? 0), (int) ($line['variant_id'] ?? 0)
        );
        $qty = max(0, (int) ($line['qty'] ?? 0));
        $engineLine = $enginePerUnit * $qty;

        $bandWasEmbedded = $embeddedRate > 0.0
            && $qty > 0
            && abs($engineLine - $preDiscount) <= self::EPSILON;

        if ($embeddedRate > 0.0 && ! $bandWasEmbedded) {
            $notes[] = sprintf(
                'product %s: the engine answers %.4f for this line and the cart built %.4f, so the '
                    . 'band is not embedded in it and the applicable tax is ADDED, exactly as before '
                    . 'the correction. Another engine priced this line.',
                (string) ($line['product_id'] ?? '?'), $engineLine, $preDiscount
            );
        }

        if (! $bandWasEmbedded) {
            /* No band inside the figure: the applicable tax is additive, which is what the shipped
               cart already did and what is correct for this base. */
            $tax = $preCorrectionAddition;

            return [
                'charge' => $grossAfterDiscount + $tax,
                'tax' => $tax,
                'net' => $grossAfterDiscount,
                'embedded_rate' => $embeddedRate,
                'applicable_rate' => $applicableRate,
                'band_was_embedded' => false,
                /* Nothing was embedded, so there is nothing for either reading to take out. */
                'charge_if_band_stays' => $grossAfterDiscount + $tax,
                'charge_if_band_removed' => $grossAfterDiscount + $tax,
                'pre_correction_charge' => $preCorrectionCharge,
                'pre_correction_charge_guest' => $preCorrectionChargeGuest,
                'notes' => $notes,
            ];
        }

        /* THE INVERSION. `gross = typed x (1 + r/100)`, so `typed = gross / (1 + r/100)`. */
        $typedShare = $grossAfterDiscount / (1 + $embeddedRate / 100);
        $tax = $typedShare * $applicableRate / 100;

        /*
         * THE JURISDICTION DECIDES THE APPLICABLE TAX (the owner's Q3), and the isolated decision
         * decides whether a non-applicable band is taken back out of the price.
         */
        $chargeIfBandStays = $grossAfterDiscount;
        $chargeIfBandRemoved = $typedShare + $tax;

        $charge = self::nonApplicableBandIsRemovedFromPrice()
            ? $chargeIfBandRemoved
            : $chargeIfBandStays;

        if ($applicableRate < $embeddedRate - self::EPSILON) {
            $notes[] = sprintf(
                'the engine embedded %.4f%% and the shopper\'s jurisdiction makes %.4f%% applicable',
                $embeddedRate, $applicableRate
            );
        }

        return [
            'charge' => $charge,
            'tax' => $tax,
            'net' => $charge - $tax,
            'embedded_rate' => $embeddedRate,
            'applicable_rate' => $applicableRate,
            'band_was_embedded' => true,
            'charge_if_band_stays' => $chargeIfBandStays,
            'charge_if_band_removed' => $chargeIfBandRemoved,
            'pre_correction_charge' => $preCorrectionCharge,
            'pre_correction_charge_guest' => $preCorrectionChargeGuest,
            'notes' => $notes,
        ];
    }

    /**
     * A COUNTER SALE'S LINE — the merchant's own till, which has no destination to filter a
     * jurisdiction against. `GAP-1398`.
     *
     * THE RATE IS THE EMBEDDED ONE, DELIBERATELY, AND THAT IS NOT A NEW TAX POLICY. The till walks
     * `Tax::tax_methods()` with no jurisdiction predicate today — the same set `ProductPrice()`
     * embeds — so taking the embedded rate preserves the till's existing choice and changes only
     * the one thing the owner ruled on: the band is applied ONCE. Handing the till the
     * jurisdiction filter's answer would read 0 for every method that names a country, so the till
     * would charge the gross and record no tax; owner ruling §1 Q3 forbids inventing a statutory
     * position, and that would be inventing one.
     *
     * EVERYTHING ELSE IS `lineComponents()`. This adds no arithmetic of its own beyond splitting
     * the contained total across the methods for the cashier's display, which is proportional to
     * each method's rate and sums exactly to `tax`.
     *
     * @param  array{pre_discount: float|int|string, discount?: float|int|string, product_id: int|string, variant_id?: int|string|null, qty: int|string, tax_id?: int|string|null}  $line
     * @return array<string, mixed>  `lineComponents()`'s keys plus `methods`, a list of
     *                               `{id, name, rate, amount}` for display
     */
    public static function counterLineComponents(array $line, string $slug, $storeId): array
    {
        $taxId = $line['tax_id'] ?? null;
        $embeddedRate = empty($taxId) ? 0.0 : self::embeddedRateForTax($taxId);

        $components = self::lineComponents(
            $line, $slug, $storeId, null, null, null, null, $embeddedRate
        );

        $components['methods'] = [];

        if (empty($taxId) || $embeddedRate <= 0.0 || abs((float) $components['tax']) <= 0.0) {
            return $components;
        }

        $tax = Tax::find($taxId);

        foreach (($tax ? $tax->tax_methods() : []) as $key => $method) {
            $rate = (float) $method->tax_rate;

            $components['methods'][$key] = [
                'id' => $method->id,
                'name' => $method->name,
                'rate' => $method->tax_rate,
                /* PROPORTIONAL TO THE RATE, not re-derived from the price: the contained total is
                   already correct and a second derivation per method would reintroduce exactly the
                   rounding-and-basis divergence this class exists to remove. */
                'amount' => (float) $components['tax'] * $rate / $embeddedRate,
            ];
        }

        return $components;
    }

    /**
     * The corrected derivation for one basket, as an EXPLANATION rather than as a charge.
     *
     * Nothing on a checkout path reads this: the carts call {@see lineComponents()} line by line,
     * because they already hold each line's price and its share of the coupon and re-deriving them
     * here would be the second pricing engine `J18` forbids. This method exists for the evidence
     * harnesses, the unit tests and `HistoricalTaxOverchargeReport`, and it delegates to
     * `lineComponents()` so there is one definition of the arithmetic.
     *
     * AUTHORISES NOTHING, exactly as `PriceExplanation` does not: it reads whichever products and
     * store the caller names, and `Product` carries no effective global scope, so every caller must
     * derive the target from the authenticated principal and never from request input.
     *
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
        $merchandiseCharge = 0.0;
        $applicableTax = 0.0;
        $containedTax = 0.0;
        $preCorrectionMerchandise = 0.0;
        $preCorrectionMerchandiseGuest = 0.0;
        $merchandiseIfBandStays = 0.0;
        $merchandiseIfBandRemoved = 0.0;
        $selfCheck = true;
        $notes = [];

        /* The basket discount is spread PRO RATA so this explanation agrees with
           `CouponBasketAllocator`'s own allocation, which is the one the carts use. */
        $preDiscountTotal = 0.0;
        $engineLines = [];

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
            $preDiscountTotal += $lineGross;
            $engineLines[] = [$line, $productId, $variantId, $qty, $lineGross];
        }

        foreach ($engineLines as [$line, $productId, $variantId, $qty, $lineGross]) {
            $share = $preDiscountTotal > 0.0 ? $couponPrice * $lineGross / $preDiscountTotal : 0.0;

            $components = self::lineComponents([
                'pre_discount' => $lineGross,
                'discount' => $share,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'qty' => $qty,
                'tax_id' => $line['tax_id'] ?? null,
            ], $slug, $storeId, $countryId, $stateId, $cityId, $inclusive);

            $grossGoods += $lineGross;
            $merchandiseCharge += $components['charge'];
            $applicableTax += $components['tax'];
            $preCorrectionMerchandise += $components['pre_correction_charge'];
            $preCorrectionMerchandiseGuest += $components['pre_correction_charge_guest'];
            $merchandiseIfBandStays += $components['charge_if_band_stays'];
            $merchandiseIfBandRemoved += $components['charge_if_band_removed'];

            /* The tax CONTAINED in the typed price, i.e. at the rate the engine embedded rather
               than the rate this shopper's jurisdiction makes applicable. The two differ only for a
               shopper the merchant excluded, which is the whole of Q3. */
            $containedTax += $components['band_was_embedded'] && $components['embedded_rate'] > 0.0
                ? ($inclusive
                    ? $lineGross * $components['embedded_rate'] / (100 + $components['embedded_rate'])
                    : $lineGross - $lineGross / (1 + $components['embedded_rate'] / 100))
                : 0.0;

            if (! empty($components['notes'])) {
                $notes = array_merge($notes, $components['notes']);
            }
        }

        $grossGoods = round($grossGoods, 2);
        $merchandiseCharge = round($merchandiseCharge, 2);
        $applicableTax = round($applicableTax, 2);
        $containedTax = round($containedTax, 2);
        $netGoods = round($merchandiseCharge - $applicableTax, 2);
        $deliveryPrice = round($deliveryPrice, 2);
        $couponPrice = round($couponPrice, 2);
        $preCorrectionMerchandise = round($preCorrectionMerchandise, 2);
        $preCorrectionMerchandiseGuest = round($preCorrectionMerchandiseGuest, 2);
        $merchandiseIfBandStays = round($merchandiseIfBandStays, 2);
        $merchandiseIfBandRemoved = round($merchandiseIfBandRemoved, 2);

        if ($inclusive) {
            $notes[] = 'inclusive pricing: the band is contained in the typed price and is never added';
        }

        $charge = round($merchandiseCharge + $deliveryPrice, 2);
        $shipped = round($preCorrectionMerchandise + $deliveryPrice, 2);
        $shippedGuest = round($preCorrectionMerchandiseGuest + $deliveryPrice, 2);

        /*
         * THE TWO READINGS OF THE MERCHANT'S JURISDICTION RESTRICTION, both answered so the
         * isolated decision stays MEASURED rather than described. They are EQUAL for a shopper
         * inside the jurisdiction -- which is why the owner's Q1 figures do not depend on it -- and
         * `charges_agree` says whether this basket reached the question at all.
         */
        $chargeIfBandStays = round($merchandiseIfBandStays + $deliveryPrice, 2);
        $chargeIfBandRemoved = round($merchandiseIfBandRemoved + $deliveryPrice, 2);

        return [
            'inclusive_pricing' => $inclusive,
            'gross_goods' => $grossGoods,
            'net_goods' => $netGoods,
            'contained_tax' => $containedTax,
            'jurisdiction_tax' => $applicableTax,
            'second_application' => round(max(0.0, $preCorrectionMerchandise - $merchandiseCharge), 2),
            'delivery_price' => $deliveryPrice,
            'coupon_price' => $couponPrice,
            'charge' => $charge,

            /*
             * THE Q3 READINGS. `charge_price_as_typed` is `stays_in_price` -- the band is part of
             * the price for everyone and the jurisdiction restricts the RECORD;
             * `charge_jurisdiction_conditional` is `removed_from_price` -- the band applies only
             * where the merchant said it does, so an excluded shopper pays the net.
             */
            'charge_price_as_typed' => $chargeIfBandStays,
            'charge_jurisdiction_conditional' => $chargeIfBandRemoved,
            'charges_agree' => abs($chargeIfBandStays - $chargeIfBandRemoved) < self::EPSILON,

            /*
             * THE PRE-CORRECTION CHARGE, kept because it is what a historical row was written with
             * and `HistoricalTaxOverchargeReport` states the excess from it. `excess` is the
             * overcharge this correction removes, per basket.
             *
             * NAMED `pre_correction_*` AND NOT `shipped_*` SINCE 2026-12-03, WHICH IS NOT COSMETIC.
             * These keys were `shipped_charge`/`shipped_charge_guest` while the correction was
             * unlanded, when "what the shipped cart charges" and "what it charged before the
             * correction" were the same figure. Landing Q1 separated them, and two measurement
             * cases that read `shipped_charge` to mean the live charge then compared 267.00 against
             * a correctly charged 245.00 -- a name that had silently become a claim about history.
             * `charge` is now the only key that answers what a shopper pays.
             */
            'pre_correction_charge' => $shipped,
            'pre_correction_charge_guest' => $shippedGuest,
            'excess' => round($shipped - $charge, 2),
            'excess_guest' => round($shippedGuest - $charge, 2),
            'components' => [
                /*
                 * NOT THE RULED CONVENTION. Kept so the trade-off the owner was shown stays
                 * measurable and `test_only_the_net_convention_reconciles_against_the_shipped_reconciler`
                 * keeps both directions: `tax_price` here DISCLOSES the band inside
                 * `product_price`, so the parts do not SUM to the total.
                 */
                self::CONVENTION_GROSS => [
                    'product_price' => $merchandiseCharge,
                    'tax_price_disclosed' => $applicableTax,
                    'delivery_price' => $deliveryPrice,
                    'coupon_price' => $couponPrice,
                    'final_price' => $charge,
                ],
                /*
                 * **THE RULED CONVENTION.** `product_price` is the net merchandise and `tax_price`
                 * is additive, so the row reconciles against `OrderTotalReconciler`'s existing
                 * component map. `coupon_price` is carried in the same basis the caller handed it,
                 * which for a basket with a discount AND a band is the one component whose basis
                 * the net convention moves -- see `OrderPriceComponents::productPriceFor()`.
                 */
                self::CONVENTION_NET => [
                    'product_price' => round($netGoods + $couponPrice, 2),
                    'tax_price' => $applicableTax,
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
     * The band `ProductPrice()` embeds for this tax class: the rates of `Tax::tax_methods()`,
     * summed, WITH NO JURISDICTION FILTER, because that is the set the engine walks.
     *
     * `tax_methods()` is itself scoped to the tax group's own store (F263), so this reads no other
     * tenant's rates even though `Tax` carries no global scope.
     */
    public static function embeddedRateForTax($taxId): float
    {
        $tax = Tax::find($taxId);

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
     * which is what makes the jurisdiction decide the APPLICABLE taxation rather than merely whether
     * a second amount is added.
     */
    public static function jurisdictionRateFor($taxId, $storeId, $countryId, $stateId, $cityId, bool $inclusive): float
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
