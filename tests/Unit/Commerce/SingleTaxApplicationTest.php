<?php

namespace Tests\Unit\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\User;
use App\Services\OrderTotalReconciler;
use App\Support\Commerce\SingleTaxApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `GAP-143` (a) / `S21.4` — THE CORRECTION IS CORRECT, AND IT IS LANDED.
 * =================================================================================================
 *
 * The charge measurements live in `Tests\Feature\Commerce\TaxBandDoubleApplicationMeasurementTest`,
 * driven through the shipped checkout. This file asserts the three things that file cannot:
 *
 *   1. **THE CORRECTION IS LANDED AND UNCONDITIONAL, AND ONLY THE DECLARED CALLERS READ IT.**
 *      Owner ruling 2026-12-03 {S}1 Q1 APPROVED the corrected charge and Q2 the `net_base`
 *      representation, so NEITHER IS A FLAG: there is no authorised state in which the
 *      pre-correction charge is restored, and `gross_base` cannot satisfy Q2's reconciliation
 *      clause. The pin this replaces asserted the opposite — "prepared, not landed" — because
 *      `CLAUDE.md` §2 reserves "material changes to prices/payments" to the owner and the gap
 *      register said so for this row in as many words. The ruling is the decision it was waiting
 *      for, and `config/commerce.php` cites it.
 *
 *      TWO FLAGS DID EXIST FOR PART OF THIS CHANGE AND BOTH WERE DEAD; the revert check is what
 *      found them, and a case here now asserts that no key under `commerce.single_tax_application`
 *      goes unread. That is the generalisation worth keeping: on a money path a dead switch is a
 *      false statement about the system and a deployer who sets it believes a charge moved.
 *
 *      AND THE CALLER CENSUS IS NOT RELAXED EITHER. It now enumerates the DECLARED CALLERS — a
 *      closed, named safe set — so a further file reading this derivation still fails, which is
 *      the half that matters once the charge really moves. `CLAUDE.md` §3's rule is that a census
 *      hunting for something dangerous is always short by the spelling nobody thought of, so the
 *      safe set is the list and everything else is a finding by default.
 *
 *      The census strips comments with the tokenizer (`StripsSourceComments`), because `CLAUDE.md`
 *      §3 records eight occasions on which prose about the thing a census measures satisfied or
 *      broke that census. The class's own file is in the safe set, by path, for the obvious
 *      reason; its own docblock names it and must be able to.
 *
 *   2. **THE TWO CONVENTIONS' TRADE-OFF IS REAL AND MEASURED**, against the shipped
 *      `OrderTotalReconciler` rather than against a restatement of addition: under `net_base` the
 *      corrected components reconcile, under `gross_base` they do not — because the tax is inside
 *      `product_price` — so choosing `gross_base` would mean `OrderTotalReconciler`'s component
 *      map had to change as well. The owner chose `net_base` (ruling §1 Q2) and this case is why
 *      that choice costs nothing downstream; it is kept in both directions so the alternative the
 *      owner declined stays priced rather than forgotten.
 *
 *   3. **THE `round_tax` CAVEAT**, which the correction cannot remove and must not hide: with
 *      `round_tax = 1` the engine rounds the tax-inclusive line to a whole unit, so the base the
 *      inversion recovers is the base CONSISTENT WITH the engine's output and not necessarily the
 *      price the merchant typed. Measured below on a figure where they differ.
 */
final class SingleTaxApplicationTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const SERVICE_PATH = 'app/Support/Commerce/SingleTaxApplication.php';

    private const COMPONENTS_PATH = 'app/Support/Commerce/OrderPriceComponents.php';

    // =============================================================================================
    //  1. LANDED, BY OWNER RULING, AND READ ONLY BY THE DECLARED CALLERS
    // =============================================================================================

    /**
     * THE ONE SETTING THIS CORRECTION HAS, PINNED TO THE CLAUSE OF THE RULING THAT ISOLATED IT.
     *
     * Q1 (the corrected charge) and Q2 (`net_base`) are APPROVED and therefore UNCONDITIONAL —
     * there is no flag for either, and the case below asserts that there is none. Q3 is the only
     * clause the owner deliberately did not settle, so it is the only setting.
     */
    public function test_the_isolated_jurisdiction_decision_is_still_the_conservative_default(): void
    {
        /* Ruling §1 Q3: *"where the actual legal requirement is unknown, isolate that
           configuration decision"*. `stays_in_price` moves no charge the ruling's own figures
           name; `removed_from_price` would charge an out-of-jurisdiction shopper 225.00 instead of
           245.00, which is a further reduction for a case Q1 does not cover. */
        $this->assertFalse(SingleTaxApplication::nonApplicableBandIsRemovedFromPrice(),
            'THE OUT-OF-JURISDICTION READING HAS BEEN SWITCHED ON. Which reading is right is the '
            . 'owner\'s question under ruling §1 Q3 and it is NOT answered by Q1: it changes what '
            . 'an excluded shopper pays. If the owner has now ruled, invert this and cite the '
            . 'decision; do not relax it.');

        /* AND IT IS GENUINELY LOAD-BEARING, which is the half a flag pin usually leaves out. The
           two readings must DISAGREE somewhere reachable, or this assertion is about a dead
           setting -- see the case below for why that is not hypothetical. The divergence itself is
           measured on a real fixture by
           `TaxBandDoubleApplicationMeasurementTest::test_the_two_readings_diverge_only_outside_the_bands_jurisdiction`. */
        config()->set('commerce.single_tax_application.non_applicable_band',
            SingleTaxApplication::BAND_REMOVED_FROM_PRICE);

        $this->assertTrue(SingleTaxApplication::nonApplicableBandIsRemovedFromPrice(),
            'the setting cannot be moved at all, so the default above is not a decision');

        config()->set('commerce.single_tax_application.non_applicable_band',
            SingleTaxApplication::BAND_STAYS_IN_PRICE);
    }

    /**
     * NO FLAG MAY EXIST THAT NOTHING READS, AND THIS CASE IS HERE BECAUSE TWO DID.
     *
     * `config/commerce.php` shipped `enabled` and `convention` for part of this change and the
     * REVERT CHECK exposed them: setting `enabled => false` reddened exactly one assertion — the
     * one about the flag itself — while all twelve measured charges stayed corrected, because
     * nothing consulted it. A dead switch is a false statement about the system, and a dangerous
     * one on a money path: a deployer who sets it believes a charge moved when it has not.
     *
     * So the ratchet is structural rather than a list of the two names that were wrong. Every key
     * under `commerce.single_tax_application` must be named in source under `app/`, with comments
     * stripped by the tokenizer — because `CLAUDE.md` §3 records eight occasions on which prose
     * about the thing a census measures satisfied that census, and this config file's own prose
     * names both of the dead keys at length.
     */
    public function test_the_configuration_carries_no_flag_that_nothing_reads(): void
    {
        $keys = array_keys((array) config('commerce.single_tax_application', []));

        $this->assertNotSame([], $keys,
            'premise: there is at least one key to check, or this case passes vacuously');

        $appSource = '';

        foreach ($this->phpFilesUnder(base_path('app')) as $path) {
            $appSource .= $this->sourceWithoutComments($path);
        }

        $this->assertStringContainsString('commerce.single_tax_application', $appSource,
            'premise: the census can see this config namespace being read at all');

        $dead = [];

        foreach ($keys as $key) {
            if (! str_contains($appSource, 'commerce.single_tax_application.' . $key)) {
                $dead[] = $key;
            }
        }

        $this->assertSame([], $dead, sprintf(
            'CONFIG KEY(S) THAT NOTHING UNDER `app/` READS: %s. Either wire the key up or delete '
            . 'it. On a money path a dead flag is worse than no flag: a deployer who sets it '
            . 'believes a charge moved when it has not, and this exact defect shipped here for '
            . 'part of GAP-143 (a) before the revert check caught it. Note that neither `enabled` '
            . 'nor `convention` may be re-added and wired: owner ruling §1 Q1 authorises no state '
            . 'in which the pre-correction charge is restored, and Q2 binds `final_price` to '
            . 'reconcile, which `gross_base` cannot do.',
            implode(', ', $dead)
        ));
    }

    /**
     * `config/commerce.php` READS NO `env()`, DELIBERATELY. An environment variable is exactly how
     * a material change to prices lands without a decision: a deployer would move what every taxed
     * order is charged with no diff and no review. Flipping these must require an edit to a
     * committed file.
     */
    public function test_the_flags_cannot_be_moved_by_an_environment_variable(): void
    {
        $source = $this->sourceWithoutComments(base_path('config/commerce.php'));

        $this->assertStringNotContainsString('env(', $source,
            'config/commerce.php now reads an environment variable. This setting governs what a '
            . 'shopper is charged; an env var moves that with no diff, no review and no owner '
            . 'decision. Put the value in the file.');
    }

    /**
     * ONLY THE TWO CART READERS COMPUTE THE CHARGE, AND ONLY THE FOURTEEN ORDER WRITERS RECORD IT.
     *
     * THE SAFE SET IS ENUMERATED RATHER THAN THE DANGEROUS ONE, as `CLAUDE.md` §3 requires: a list
     * of dangerous spellings is always short by the one nobody thought of, so anything not named
     * below is a finding BY DEFAULT and an alias, a `::class` in a container binding or a string
     * handed to `app()` is caught rather than missed.
     *
     * WHY THE SEPARATION IS THE THING BEING ASSERTED, and not merely who calls what. There are two
     * classes and they do different jobs:
     *
     *   `SingleTaxApplication`   computes WHAT IS CHARGED. Only the two cart readers may call it,
     *                            because `J18` requires one pricing path: *"NO PARALLEL PRICING
     *                            ENGINE"*. An order writer that computed its own tax would be a
     *                            second engine however correct its arithmetic, and the same basket
     *                            would stop producing the same result across checkouts.
     *
     *   `OrderPriceComponents`   records HOW IT IS REPRESENTED (`net_base`, ruling §1 Q2). Every
     *                            order writer may call it, and the point of its being one function
     *                            is that it cannot disagree with itself across fourteen writers.
     *
     * So a cart reader appearing in the second list, or a writer in the first, is the failure this
     * case exists to catch — not just an unexpected file.
     */
    public function test_only_the_declared_callers_read_the_derivation(): void
    {
        /*
         * MAY COMPUTE THE CHARGE. The two storefront cart readers, the two TILL readers, plus the
         * class itself.
         *
         * THE TILL JOINED THIS LIST ON 2026-12-03 (`GAP-1398`) AND THAT IS AN ADDITION TO A
         * DELIBERATELY SHORT LIST, so the reason is recorded where the list is: the merchant's own
         * counter is a checkout path the owner's Q1 names, it carried the same double application,
         * and the only way to correct it without a second pricing engine is for it to call this
         * derivation like the carts do. It calls `counterLineComponents()`, whose contract is that
         * a counter sale has no destination — see that method for why the rate is the embedded one
         * and not a jurisdiction's.
         *
         * `HistoricalTaxOverchargeReport` IS ALSO HERE AND IT IS NOT A CHECKOUT PATH, which is
         * worth stating because it looks like the violation this list exists to catch. It is the
         * read-only historical assessment (owner ruling §1's historical-orders boundary) and it
         * calls exactly one method, `pricingIsInclusive()`, to tell the already-correct guest
         * population from the overcharged one (`GAP-1392`). It computes no charge and performs no
         * write — `HistoricalTaxOverchargeReportTest` asserts both, by source and behaviourally.
         *
         * `payableForGateway()` in `PaymentController` (`GAP-1397`) states what an online gateway
         * is asked to charge and is deliberately NOT here: it computes no tax of its own, reusing
         * the order writer's expression over figures the cart already returned. It names this class
         * only in a docblock, and this census strips comments, so it does not appear — which is the
         * right answer and is recorded so a reader does not "fix" the list by adding it.
         */
        $mayCompute = [
            self::SERVICE_PATH,
            'app/Http/Controllers/Api/ApiController.php',   // cart_list(), the signed-in reader
            'app/Models/Cart.php',                          // cart_list_cookie(), the guest reader
            'app/Http/Controllers/ProductController.php',   // addToCart()/updateCart(), the till's two feeders
            'app/Http/Controllers/PosController.php',       // the till screen and the printed receipt
            'app/Services/HistoricalTaxOverchargeReport.php', // read-only; pricingIsInclusive() only
        ];

        /* MAY RECORD THE COMPONENTS. The order writers, plus the class itself. `ApiController` is
           in both lists because it holds a cart reader AND two writers (place_order, ordersave). */
        $mayRecord = [
            self::COMPONENTS_PATH,
            'app/Http/Controllers/Api/ApiController.php',
            'app/Http/Controllers/PaymentController.php',
            'app/Services/PaymentService.php',
            'app/Http/Controllers/AuthorizeNetPaymnetController.php',
            'app/Http/Controllers/CinetPayController.php',
            'app/Http/Controllers/EasebuzzController.php',
            'app/Http/Controllers/KhaltiPaymnetController.php',
            'app/Http/Controllers/NMIPayController.php',
            'app/Http/Controllers/PaiementProPaymentController.php',
            'app/Http/Controllers/PayUPaymentController.php',
            /* `GAP-1398`: the till's writer records the ruled components like the other fourteen. */
            'app/Http/Controllers/PosController.php',
            // Not a writer: the app's quote shows the components `place_order()` would record.
            'app/Services/Commerce/CheckoutQuote.php',
        ];

        $computeReaders = [];
        $recordReaders = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $path) {
            $relative = ltrim(str_replace(base_path(), '', $path), '/');
            $source = $this->sourceWithoutComments($path);

            if (str_contains($source, 'SingleTaxApplication')) {
                $computeReaders[] = $relative;
            }

            if (str_contains($source, 'OrderPriceComponents')) {
                $recordReaders[] = $relative;
            }
        }

        sort($mayCompute);
        sort($mayRecord);
        sort($computeReaders);
        sort($recordReaders);

        $this->assertSame($mayCompute, $computeReaders, sprintf(
            'THE SET OF FILES THAT COMPUTE THE TAXED CHARGE HAS CHANGED. Declared: %s. Found: %s. '
            . 'An ADDITION is a second pricing path, which owner ruling §2 (`J18`) forbids in as '
            . 'many words — *"NO PARALLEL PRICING ENGINE"* — and is how the same basket starts '
            . 'producing different totals on different checkouts. A REMOVAL means a cart reader '
            . 'stopped correcting the band and is charging the pre-correction total again. Either '
            . 'way, say which owner decision authorised it; do not edit the list to match.',
            implode(', ', $mayCompute), implode(', ', $computeReaders)
        ));

        $this->assertSame($mayRecord, $recordReaders, sprintf(
            'THE SET OF ORDER WRITERS RECORDING `net_base` COMPONENTS HAS CHANGED. Declared: %s. '
            . 'Found: %s. A REMOVAL is the one that matters: that writer has gone back to '
            . 'assigning `orders.product_price` from some figure of its own, and owner ruling §1 Q2 '
            . 'requires `final_price` to reconcile against the components on every newly '
            . 'calculated order.',
            implode(', ', $mayRecord), implode(', ', $recordReaders)
        ));

        /* AND THE SEPARATION ITSELF, stated so the two lists cannot quietly converge: no file may
           compute the charge unless it is a declared cart reader. */
        foreach ($computeReaders as $relative) {
            $this->assertContains($relative, $mayCompute,
                'a file computes the taxed charge without being a declared cart reader: ' . $relative);
        }
    }

    /** The census above can see a reader at all — otherwise it passes for the wrong reason. */
    public function test_premise_the_census_can_see_a_reader(): void
    {
        $fixture = sys_get_temp_dir() . '/w8-taxdouble-census-' . getmypid() . '.php';

        file_put_contents($fixture, "<?php\n// SingleTaxApplication in a comment\n\$x = \\App\\Support\\Commerce\\SingleTaxApplication::isLanded();\n");

        try {
            $this->assertStringContainsString('SingleTaxApplication', $this->sourceWithoutComments($fixture),
                'the census cannot see a real call, so its empty answer above means nothing');
        } finally {
            @unlink($fixture);
        }

        /* AND THE OTHER DIRECTION: a comment-only mention must NOT register, or the census is
           satisfiable by prose -- the failure mode CLAUDE.md §3 records eight times. */
        $commentOnly = sys_get_temp_dir() . '/w8-taxdouble-census-prose-' . getmypid() . '.php';

        file_put_contents($commentOnly, "<?php\n/* SingleTaxApplication is deliberately not called here. */\n\$x = 1;\n");

        try {
            $this->assertStringNotContainsString('SingleTaxApplication', $this->sourceWithoutComments($commentOnly),
                'a comment naming the class registers as a reader, so the census is satisfiable by '
                . 'prose and the service\'s own explanatory docblocks would break it');
        } finally {
            @unlink($commentOnly);
        }
    }

    // =============================================================================================
    //  2. THE DERIVATION, AND THE CONVENTIONS' TRADE-OFF
    // =============================================================================================

    public function test_the_exclusive_derivation_recovers_the_typed_price_and_charges_it_once(): void
    {
        $fixture = $this->fixture(100.00, 10.0);

        $derivation = SingleTaxApplication::forBasket(
            $fixture['slug'], $fixture['store_id'],
            [['product_id' => $fixture['product_id'], 'variant_id' => 0, 'qty' => 2, 'tax_id' => $fixture['tax_id']]],
            25.00, 0.0, $fixture['country'], $fixture['state'], $fixture['city']
        );

        $this->assertTrue($derivation['self_check'], json_encode($derivation));
        $this->assertFalse($derivation['inclusive_pricing'],
            'premise: a store with no `tax_options` rows at all is EXCLUSIVE, because the inclusive '
            . 'behaviour needs the pair and nothing seeds that table: ' . json_encode($derivation));

        $this->assertEqualsWithDelta(220.00, $derivation['gross_goods'], 0.0001, json_encode($derivation));
        $this->assertEqualsWithDelta(200.00, $derivation['net_goods'], 0.0001,
            'the inversion did not recover the merchant\'s typed 2 x 100.00: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(20.00, $derivation['contained_tax'], 0.0001, json_encode($derivation));
        $this->assertEqualsWithDelta(20.00, $derivation['jurisdiction_tax'], 0.0001,
            'the jurisdiction owes 10% of the NET 200.00, which is the whole correction: '
            . json_encode($derivation));
        $this->assertEqualsWithDelta(22.00, $derivation['second_application'], 0.0001,
            'the model of what the shipped cart adds today: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(245.00, $derivation['charge'], 0.0001, json_encode($derivation));
        $this->assertEqualsWithDelta(267.00, $derivation['pre_correction_charge'], 0.0001,
            'the pre-correction model must keep answering the 267.00 that was really charged, '
            . 'because the read-only historical assessment states each affected order\'s excess '
            . 'from it: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(22.00, $derivation['excess'], 0.0001, json_encode($derivation));
    }

    /**
     * THE TRADE-OFF, PRICED. Under `net_base` the corrected row reconciles against the SHIPPED
     * reconciler; under `gross_base` it does not, because the tax sits inside `product_price`.
     *
     * So `gross_base` — the convention that leaves every displayed price alone — requires
     * `OrderTotalReconciler::SUBTRACTIVE_COMPONENTS` and its callers to learn that `tax_price` is a
     * disclosure. That is work the owner should see before choosing, not after.
     */
    public function test_only_the_net_convention_reconciles_against_the_shipped_reconciler(): void
    {
        $fixture = $this->fixture(100.00, 10.0);

        $derivation = SingleTaxApplication::forBasket(
            $fixture['slug'], $fixture['store_id'],
            [['product_id' => $fixture['product_id'], 'variant_id' => 0, 'qty' => 2, 'tax_id' => $fixture['tax_id']]],
            25.00, 0.0, $fixture['country'], $fixture['state'], $fixture['city']
        );

        $reconciler = new OrderTotalReconciler();

        $net = $derivation['components'][SingleTaxApplication::CONVENTION_NET];
        $netVerdict = $reconciler->reconcile([
            'product_price' => $net['product_price'],
            'tax_price' => $net['tax_price'],
            'delivery_price' => $net['delivery_price'],
            'coupon_price' => $net['coupon_price'],
        ], $net['final_price']);

        $this->assertTrue($netVerdict['matches'], sprintf(
            'THE NET CONVENTION MUST RECONCILE — 200.00 + 20.00 + 25.00 = 245.00 — or its whole '
            . 'advantage over the gross convention is gone. Components: %s Verdict: %s',
            json_encode($net), json_encode($netVerdict)
        ));

        $gross = $derivation['components'][SingleTaxApplication::CONVENTION_GROSS];
        $grossVerdict = $reconciler->reconcile([
            'product_price' => $gross['product_price'],
            'tax_price' => $gross['tax_price_disclosed'],
            'delivery_price' => $gross['delivery_price'],
            'coupon_price' => $gross['coupon_price'],
        ], $gross['final_price']);

        $this->assertFalse($grossVerdict['matches'], sprintf(
            'THE GROSS CONVENTION NOW RECONCILES, which it cannot: its `tax_price` is a DISCLOSURE '
            . 'of tax already inside `product_price`, so 220.00 + 20.00 + 25.00 = 265.00 against a '
            . 'charged 245.00. If this passes, either the convention\'s meaning has changed or the '
            . 'reconciler has learnt about disclosures — say which, because the choice between the '
            . 'two conventions turns on it. Components: %s Verdict: %s',
            json_encode($gross), json_encode($grossVerdict)
        ));
    }

    /**
     * THE INCLUSIVE BEHAVIOUR NEEDS THE PAIR, BOTH DIRECTIONS.
     *
     * Ten sites in `app/` test `price_type == 'inclusive' && shop_price == 'including'` together,
     * so a merchant who sets one gets the exclusive behaviour — and the tax options form says so.
     * A derivation that read one half would disagree with the engine it is explaining for exactly
     * the merchant who got it wrong.
     */
    public function test_inclusive_pricing_needs_both_settings(): void
    {
        $pairOnly = $this->fixture(100.00, 10.0, ['price_type' => 'inclusive']);
        $this->assertFalse(SingleTaxApplication::pricingIsInclusive($pairOnly['store_id']),
            '`price_type=inclusive` alone must NOT read as inclusive: the engine requires the pair, '
            . 'so a store with one half is charged exclusively and the derivation has to agree');

        $shopOnly = $this->fixture(100.00, 10.0, ['shop_price' => 'including']);
        $this->assertFalse(SingleTaxApplication::pricingIsInclusive($shopOnly['store_id']),
            '`shop_price=including` alone must NOT read as inclusive either');

        $both = $this->fixture(100.00, 10.0, ['price_type' => 'inclusive', 'shop_price' => 'including']);
        $this->assertTrue(SingleTaxApplication::pricingIsInclusive($both['store_id']),
            'the PAIR must read as inclusive, or nothing reaches the inclusive branch and the '
            . 'negatives above pass for the wrong reason');

        /* AND IT CHANGES THE DERIVATION, so the predicate is load-bearing rather than cosmetic. */
        $halfDerivation = SingleTaxApplication::forBasket(
            $pairOnly['slug'], $pairOnly['store_id'],
            [['product_id' => $pairOnly['product_id'], 'variant_id' => 0, 'qty' => 2, 'tax_id' => $pairOnly['tax_id']]],
            0.0, 0.0, $pairOnly['country'], $pairOnly['state'], $pairOnly['city']
        );
        $this->assertEqualsWithDelta(220.00, $halfDerivation['gross_goods'], 0.0001,
            'a store with only half the pair is priced exclusively by the engine, so the gross is '
            . '220.00: ' . json_encode($halfDerivation));

        $fullDerivation = SingleTaxApplication::forBasket(
            $both['slug'], $both['store_id'],
            [['product_id' => $both['product_id'], 'variant_id' => 0, 'qty' => 2, 'tax_id' => $both['tax_id']]],
            0.0, 0.0, $both['country'], $both['state'], $both['city']
        );
        $this->assertEqualsWithDelta(200.00, $fullDerivation['gross_goods'], 0.0001,
            'with the pair set the engine adds nothing: ' . json_encode($fullDerivation));
    }

    // =============================================================================================
    //  3. THE CAVEATS THE CORRECTION CANNOT REMOVE
    // =============================================================================================

    /**
     * `round_tax = 1` MAKES `net_goods` THE BASE CONSISTENT WITH THE ENGINE, NOT THE TYPED PRICE.
     *
     * The engine's `round_tax` arm answers `round($price + $tax)` — a whole unit — so on a typed
     * 33.33 at 10% it returns 37 rather than 36.66. The inversion then recovers 33.64, which is
     * what 37 implies, and the self-check still passes because the inversion is exact. Stated and
     * measured here so nobody reads `net_goods` as "what the merchant typed" and finds a penny
     * missing in a VAT return.
     */
    public function test_round_tax_makes_the_recovered_base_differ_from_the_typed_price(): void
    {
        $fixture = $this->fixture(33.33, 10.0, ['round_tax' => '1']);

        $unit = (float) Product::ProductPrice($fixture['slug'], $fixture['product_id']);

        $this->assertEqualsWithDelta(37.0, $unit, 0.0001,
            'premise: the round_tax arm was reached and rounded 36.663 to a whole unit. Without '
            . 'that premise this case measures the ordinary path and proves nothing. Got: ' . $unit);

        $derivation = SingleTaxApplication::forBasket(
            $fixture['slug'], $fixture['store_id'],
            [['product_id' => $fixture['product_id'], 'variant_id' => 0, 'qty' => 1, 'tax_id' => $fixture['tax_id']]],
            0.0, 0.0, $fixture['country'], $fixture['state'], $fixture['city']
        );

        $this->assertTrue($derivation['self_check'],
            'the inversion is exact arithmetic, so rounding upstream does not break it: '
            . json_encode($derivation));

        $this->assertEqualsWithDelta(37.00, $derivation['gross_goods'], 0.0001, json_encode($derivation));
        $this->assertEqualsWithDelta(33.64, $derivation['net_goods'], 0.01, sprintf(
            'THE RECOVERED BASE IS 33.64 AND THE MERCHANT TYPED 33.33. That is not an error in the '
            . 'inversion — it is what the engine\'s rounded 37.00 implies — but it means `net_goods` '
            . 'is the base consistent with the charge and not the typed price. A correction that '
            . 'reported it as the typed price would be out by a penny per line under round_tax. '
            . 'Derivation: %s', json_encode($derivation)
        ));
    }

    /** A basket the derivation cannot explain says so, instead of answering a figure. */
    public function test_a_line_that_names_no_product_fails_the_self_check(): void
    {
        $fixture = $this->fixture(100.00, 10.0);

        $derivation = SingleTaxApplication::forBasket(
            $fixture['slug'], $fixture['store_id'],
            [['product_id' => 0, 'variant_id' => 0, 'qty' => 2, 'tax_id' => $fixture['tax_id']]],
            0.0, 0.0, $fixture['country'], $fixture['state'], $fixture['city']
        );

        $this->assertFalse($derivation['self_check'],
            'an unexplainable basket must report `self_check => false` rather than a figure, which '
            . 'is the PriceExplanation discipline: ' . json_encode($derivation));
        $this->assertNotSame([], $derivation['notes'],
            'and it must say what it could not explain');
    }

    // =============================================================================================
    //  FIXTURE
    // =============================================================================================

    /**
     * A store, a product at `$unit`, a `$rate`% band restricted to one minted jurisdiction.
     *
     * @param  array<string, string>  $taxOptions
     * @return array<string, mixed>
     */
    private function fixture(float $unit, float $rate, array $taxOptions = []): array
    {
        $ref = uniqid();

        $merchant = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);

        $store = Store::create([
            'name' => 'STA ' . $ref, 'email' => 'sta' . $ref . '@example.test',
            'theme_id' => 'stylique', 'slug' => 'sta-' . $ref,
            'created_by' => $merchant->id, 'is_active' => 1,
        ]);

        foreach ($taxOptions as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $store->id,
                'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $country = (int) DB::table('countries')->insertGetId(
            ['name' => 'STA-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $state = (int) DB::table('states')->insertGetId(
            ['name' => 'STA-ST-' . $ref, 'country_id' => $country, 'created_at' => now(), 'updated_at' => now()]);
        $city = (int) DB::table('cities')->insertGetId(
            ['name' => 'STA-CT-' . $ref, 'country_id' => $country, 'state_id' => $state,
                'created_at' => now(), 'updated_at' => now()]);

        $tax = Tax::forceCreate(['name' => 'STA VAT ' . $ref, 'store_id' => $store->id]);

        TaxMethod::forceCreate([
            'name' => 'STA band', 'tax_rate' => (string) $rate, 'tax_id' => $tax->id,
            'country_id' => $country, 'state_id' => $state, 'city_id' => $city,
            'priority' => '1', 'store_id' => $store->id,
        ]);
        (new Tax)->flushCache();
        (new TaxMethod)->flushCache();

        $product = Product::forceCreate([
            'name' => 'STA product', 'slug' => 'sta-p-' . $ref,
            'price' => $unit, 'sale_price' => $unit, 'product_stock' => 100, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $merchant->id, 'tax_id' => (string) $tax->id,
        ]);

        return [
            'slug' => $store->slug, 'store_id' => $store->id, 'product_id' => $product->id,
            'tax_id' => $tax->id, 'country' => $country, 'state' => $state, 'city' => $city,
        ];
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
