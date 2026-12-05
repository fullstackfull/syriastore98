<?php

return [

    /*
    |---------------------------------------------------------------------------
    | SINGLE TAX APPLICATION — `GAP-143` (a) / work-queue `S21.4`
    |---------------------------------------------------------------------------
    |
    | THE CORRECTION IS LANDED, AND IT IS NOT CONFIGURABLE. Authority:
    | `docs/development/OWNER-RULINGS-2026-12-03.md` §1 — Q1 APPROVED,
    | *"Correct the duplicated and compounded tax calculation across every
    | affected checkout path. The exclusive-tax fixture must charge 245.00, not
    | 267.00; the inclusive-tax fixture 225.00, not 243.18."*
    |
    | WHAT WAS WRONG. The merchant's tax band was applied TWICE to what a
    | shopper was charged on the shipped web checkout: `Product::ProductPrice()`
    | embeds the band in the line price and the cart then derived the band AGAIN
    | from that tax-inclusive figure and added it. Measured 2026-12-02 through
    | `POST {slug}/process-order`, `payment_type=cod` — 2 x 100.00 of goods, a
    | 10% band, 25.00 of carriage — stored `final_price` 267.00 where a single
    | application is 245.00.
    |
    | `App\Support\Commerce\SingleTaxApplication` holds the corrected
    | derivation; the two cart readers call it line by line and
    | `App\Support\Commerce\OrderPriceComponents` is the one definition the
    | fourteen order writers take `orders.product_price` from.
    |
    | ------------------------------------------------------------------------
    | WHY THIS FILE HOLDS ONE KEY AND NOT THREE
    | ------------------------------------------------------------------------
    | It briefly held `enabled` and `convention` as well, and the REVERT CHECK
    | this project requires is what showed both were DEAD: setting
    | `enabled => false` reddened one assertion about the flag itself and left
    | all twelve measured charges corrected, because nothing consulted it.
    |
    | A FLAG THAT DOES NOTHING IS WORSE THAN NO FLAG — a deployer setting it
    | believes a charge moved when it has not — and neither could honestly be
    | made live. Q1 is APPROVED across every checkout path, so there is no
    | authorised state in which the pre-correction charge is restored; and Q2
    | binds `final_price` to reconcile against the components, which
    | `gross_base` cannot do by construction because the tax sits inside
    | `product_price`. Both would have offered a state no decision supports.
    |
    | WHAT IS LEFT IS EXACTLY WHAT THE RULING ISOLATED. Q1 and Q2 are APPROVED,
    | so they are unconditional; Q3 says *"where the actual legal requirement is
    | unknown, isolate that configuration decision"*, so that one — and only
    | that one — is a setting.
    |
    | `SingleTaxApplicationTest::test_the_configuration_carries_no_flag_that_nothing_reads`
    | asserts it: every key below must be consulted by source under `app/`.
    |
    | THIS FILE READS NO `env()`, DELIBERATELY. `CLAUDE.md` §2 reserves
    | "material changes to prices/payments" to the owner. An environment
    | variable is exactly how such a change lands without a decision — a
    | deployer would flip what a shopper is charged with no diff and no review.
    | Changing the value below needs an edit to this file, which is reviewable
    | and attributable, and the same test asserts the absence of `env(` in both
    | directions.
    |
    | `docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md`
    | carries the measurements and the writer map;
    | `docs/development/phase-4/PHASE-04-GAP-143-HISTORICAL-IMPACT.md` is the
    | read-only assessment of orders already written at the inflated total.
    |
    */

    'single_tax_application' => [

        /*
         * ============================================================
         *  THE ISOLATED CONFIGURATION DECISION — THE OWNER'S, NOT OURS
         * ============================================================
         *
         * Owner ruling §1 Q3: *"Jurisdiction restrictions determine applicable
         * taxation, not merely whether a second amount is added … Preserve
         * explicit inclusive-price behaviour. **Do not invent statutory tax
         * obligations** — where the actual legal requirement is unknown,
         * **isolate that configuration decision** rather than choosing one."*
         *
         * THE RULED PART IS IMPLEMENTED UNCONDITIONALLY and is not this
         * setting: the tax charged and recorded is always the APPLICABLE one,
         * i.e. the rate the shipped jurisdiction filter answers for this
         * shopper. A shopper the merchant excluded is charged and recorded
         * 0.00 of tax, which closes the VAT-record defect where `tax_price`
         * 0.00 sat beside a price that contained the band.
         *
         * WHAT IS NOT RULED, AND IS ISOLATED HERE: what becomes of a band the
         * engine embedded in the price for a shopper the merchant excluded.
         *
         *   'stays_in_price'      THE DEFAULT. The price the shopper was shown
         *                         is honoured; the applicable tax is 0.00 and
         *                         the whole amount is merchandise. No charge
         *                         moves for such a shopper relative to the
         *                         corrected baseline, and the record becomes
         *                         internally honest. Measured: 245.00.
         *
         *   'removed_from_price'  The band is not applicable, so it is not
         *                         charged: such a shopper pays the net price.
         *                         Measured on the reference fixture: 225.00.
         *                         THIS IS A FURTHER REDUCTION IN WHAT A SHOPPER
         *                         IS CHARGED, for a case the owner's Q1 figures
         *                         do not cover, and it needs an owner decision
         *                         grounded in the merchant's actual statutory
         *                         position (destination-based taxation versus a
         *                         single-displayed-price obligation). That
         *                         position is not knowable from this
         *                         repository, which is why it is not chosen
         *                         here.
         *
         * An inclusive store is unaffected by either value: the merchant
         * declared the typed price final, so there is no band to take back out
         * of it. That is the ruling's *"Preserve explicit inclusive-price
         * behaviour"*.
         */
        'non_applicable_band' => 'stays_in_price',
    ],

];
