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
 * `GAP-143` (a) / `S21.4` — THE PREPARED CORRECTION IS CORRECT, AND IT IS INERT.
 * =================================================================================================
 *
 * The charge measurements live in `Tests\Feature\Commerce\TaxBandDoubleApplicationMeasurementTest`,
 * driven through the shipped checkout. This file asserts the three things that file cannot:
 *
 *   1. **THE CORRECTION IS NOT LANDED.** `config('commerce.single_tax_application.enabled')` is
 *      false, and **nothing under `app/` reads `SingleTaxApplication`**. `CLAUDE.md` §2 reserves
 *      "material changes to prices/payments" to the owner, and the gap register says so for this
 *      row in as many words. So "prepared, not landed" is a measured property here rather than a
 *      sentence in a docblock — if a later change wires it into a writer, THIS test fails and
 *      somebody has to say which owner decision authorised it.
 *
 *      The census strips comments with the tokenizer (`StripsSourceComments`), because `CLAUDE.md`
 *      §3 records eight occasions on which prose about the thing a census measures satisfied or
 *      broke that census. The class's own file is excluded by path, by name, for the obvious
 *      reason; its own docblock names it and must be able to.
 *
 *   2. **THE TWO CONVENTIONS' TRADE-OFF IS REAL AND MEASURED**, against the shipped
 *      `OrderTotalReconciler` rather than against a restatement of addition: under `net_base` the
 *      corrected components reconcile, under `gross_base` they do not — because the tax is inside
 *      `product_price` — so choosing `gross_base` means `OrderTotalReconciler`'s component map has
 *      to change as well. That is a cost the owner should see priced, not discovered afterwards.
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

    // =============================================================================================
    //  1. PREPARED, NOT LANDED
    // =============================================================================================

    public function test_the_corrected_charge_is_not_enabled(): void
    {
        $this->assertFalse(SingleTaxApplication::isLanded(),
            'THE CORRECTED CHARGE IS ENABLED. `config/commerce.php` ships `enabled => false` '
            . 'because this changes what every taxed order is charged, which CLAUDE.md §2 reserves '
            . 'to the owner. If the owner has ruled, invert this case and cite the decision; do not '
            . 'relax it.');

        $this->assertFalse(SingleTaxApplication::bandIsJurisdictionConditional(),
            'the out-of-jurisdiction reading has been switched on, and which reading is right is '
            . 'the owner\'s question (see the service docblock)');

        $this->assertSame(SingleTaxApplication::CONVENTION_GROSS, SingleTaxApplication::convention(),
            'the stored-component convention has been changed. Both conventions produce the same '
            . 'charge and different records, so this is a decision about the merchant\'s reports.');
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
            'config/commerce.php now reads an environment variable. These flags govern what a '
            . 'shopper is charged; an env var moves that with no diff, no review and no owner '
            . 'decision. Put the value in the file.');
    }

    /**
     * NOTHING ON A MONEY PATH READS THE PREPARED DERIVATION.
     *
     * The safe set is enumerated rather than the dangerous one, as `CLAUDE.md` §3 requires: the
     * ONLY file under `app/` permitted to name this class is the class itself. Anything else is a
     * finding by default, so a spelling nobody thought of — an alias, a `::class` in a container
     * binding, a string handed to `app()` — is caught rather than missed.
     */
    public function test_no_order_writer_cart_reader_or_payment_service_reads_it_yet(): void
    {
        $readers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $path) {
            $relative = ltrim(str_replace(base_path(), '', $path), '/');

            if ($relative === self::SERVICE_PATH) {
                continue;
            }

            $source = $this->sourceWithoutComments($path);

            if (str_contains($source, 'SingleTaxApplication')) {
                $readers[] = $relative;
            }
        }

        $this->assertSame([], $readers, sprintf(
            'THE PREPARED CORRECTION IS WIRED INTO %d FILE(S) UNDER `app/`: %s. It must be wired '
            . 'into nothing until the owner rules, because calling it from a cart reader or an '
            . 'order writer changes what every taxed order is charged. The prepared wiring is a '
            . 'diff in docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md and is '
            . 'not applied. If the owner HAS ruled, this case is the one to invert, in the same '
            . 'change as the two charge pins.',
            count($readers), implode(', ', $readers)
        ));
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
        $this->assertEqualsWithDelta(267.00, $derivation['shipped_charge'], 0.0001, json_encode($derivation));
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
