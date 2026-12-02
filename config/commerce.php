<?php

return [

    /*
    |---------------------------------------------------------------------------
    | SINGLE TAX APPLICATION — `GAP-143` (a) / work-queue `S21.4`
    |---------------------------------------------------------------------------
    |
    | THE CORRECTION IS PREPARED AND IS NOT LANDED. The merchant's tax band is
    | applied TWICE to what a shopper is charged on the shipped web checkout:
    | `Product::ProductPrice()` embeds the band in the line price and the cart
    | then derives the band AGAIN from that tax-inclusive figure and adds it.
    | Measured 2026-12-02 through `POST {slug}/process-order`, `payment_type=cod`
    | — 2 x 100.00 of goods, a 10% band, 25.00 of carriage — stores
    | `final_price` 267.00 where a single application is 245.00.
    |
    | `App\Support\Commerce\SingleTaxApplication` computes the corrected
    | derivation. Nothing on a money path calls it, and
    | `Tests\Unit\Commerce\SingleTaxApplicationTest` asserts that in both
    | directions, so "inert" is a measured property rather than a claim.
    |
    | THESE FLAGS READ NO `env()`, DELIBERATELY. `CLAUDE.md` §2 reserves
    | "material changes to prices/payments" to the owner. An environment
    | variable is exactly how such a change lands without a decision — a
    | deployer would flip what every taxed order is charged with no diff and no
    | review. Flipping these needs an edit to this file, which is reviewable and
    | attributable. The owner's ruling is what changes them.
    |
    | `docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md`
    | carries the measurements, the writer map and the three questions that are
    | the owner's rather than engineering's.
    |
    */

    'single_tax_application' => [

        /*
         * `false` is the shipped state and what the owner has authorised. With
         * it false nothing reads the corrected derivation and not one charged
         * figure moves.
         */
        'enabled' => false,

        /*
         * WHAT `orders.product_price` AND `orders.tax_price` MEAN once the
         * charge is corrected. Both conventions produce the SAME charge; they
         * differ in the stored row, the merchant's reports and the storefront's
         * displayed prices. See the document's §5.
         *
         *   'gross_base'  `product_price` stays the tax-INCLUSIVE figure the
         *                 storefront already displays, `tax_price` becomes a
         *                 DISCLOSURE of the tax contained in it, and the
         *                 components no longer sum to `final_price`.
         *                 `Product::ProductPrice()` is untouched, so no
         *                 displayed price moves.
         *
         *   'net_base'    `product_price` becomes the NET goods and `tax_price`
         *                 stays additive, so the row keeps reconciling against
         *                 `OrderTotalReconciler`'s existing component map. This
         *                 requires `ProductPrice()` to stop embedding the band,
         *                 which moves every price the storefront prints —
         *                 measured at 37 call sites, most of them display.
         */
        'convention' => 'gross_base',

        /*
         * THE ONE CASE WHERE THE TWO READINGS OF THE MERCHANT'S CONFIGURATION
         * DISAGREE, and it is the owner's question, not engineering's.
         *
         * A tax method carrying country/state/city is one the merchant
         * restricted. `ProductPrice()` applies the band with NO jurisdiction
         * filter, so the band is embedded in the price for every shopper,
         * including those the merchant excluded. Measured: a shopper outside the
         * band's jurisdiction is charged 245.00 with `orders.tax_price` 0.00 —
         * the 20.00 band is inside `product_price` 220.00 and the VAT record
         * says none was collected.
         *
         *   false  the typed price contains the band for everyone; the
         *          jurisdiction restricts the ADDITION only. 245.00 in and out.
         *
         *   true   the band applies only where the merchant said it does.
         *          245.00 in the jurisdiction, 225.00 outside it.
         *
         * Both answers agree at 245.00 for a shopper INSIDE the jurisdiction,
         * which is why the overcharge finding does not depend on this choice.
         */
        'jurisdiction_conditional_band' => false,
    ],

];
