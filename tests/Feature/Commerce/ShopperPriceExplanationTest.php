<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Store;
use App\Services\Commerce\PriceExplanation;
use App\Services\Commerce\ShopperPriceExplanation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-006` — THE SHOPPER-FACING PRICE EXPLANATION, AND THE TWO WAYS IT CAN BE WRONG.
 * =================================================================================================
 *
 * Owner ruling 2026-12-13 authorises showing a shopper the breakdown and names six figures and six
 * prohibitions. A projection of a merchant-facing service can therefore fail in two directions, and
 * this file drives both deliberately:
 *
 *   1. IT CAN DISAGREE WITH THE TILL. A breakdown that does not add up to the amount charged is the
 *      screen a shopper quotes back when the card takes something else, so the load-bearing case
 *      here is `test_a_breakdown_that_cannot_reconcile_is_withdrawn_rather_than_shown`, which moves
 *      the pricing engine out from under the projection and asserts the projection REFUSES.
 *
 *   2. IT CAN LEAK. The merchant panel renders layer codes, rule names, the configured stacking
 *      mode and the price list a customer GROUP resolved — all four forbidden by the ruling — from
 *      the same service call. `test_the_projection_names_no_rule_no_list_and_no_segment` drives a
 *      fixture carrying every one of those at once and asserts the shopper payload names none of
 *      them, keyed on the projection's own output rather than on a view.
 *
 * THE REDACTION IS ASSERTED AS A CLOSED SET, NOT AS A LIST OF BANNED WORDS. CLAUDE.md records the
 * measured reason: a dangerous-spellings list is always short by the one nobody thought of, and a
 * concatenation census built that way reported one dynamic SQL site where there were fifteen. So
 * `test_the_payload_is_a_closed_vocabulary` asserts the top-level keys and every row code are
 * members of the service's declared constants — which makes an unforeseen leak a FAILURE rather
 * than something the banned-word list happens to miss. The banned-word case is kept as well,
 * because it is the one that reads as the requirement.
 *
 * @see \App\Services\Commerce\ShopperPriceExplanation
 * @see \App\Services\Commerce\PriceExplanation  the central service this projects
 * @see \Tests\Feature\Commerce\PriceExplanationTest  the merchant half
 */
final class ShopperPriceExplanationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'shop006-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'shop006', 'slug' => 'shop006-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function storeModel($store): Store
    {
        return Store::findOrFail($store->id);
    }

    /** An exclusive tax band of `$rate`%, attached to `$product`. */
    private function taxBand($store, Product $product, float $rate): void
    {
        $taxId = DB::table('taxes')->insertGetId([
            'name' => 'shop006-vat', 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('tax_methods')->insert([
            'name' => 'VAT', 'tax_rate' => (string) $rate, 'tax_id' => $taxId,
            'priority' => '1', 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $product->tax_id = $taxId;
        $product->save();
    }

    /** This store prices tax-inclusive, the way the merchant's tax panel writes it. */
    private function inclusivePricing($store): void
    {
        foreach (['price_type' => 'inclusive', 'shop_price' => 'including'] as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $store->id,
                'created_by' => $store->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function flashSale($store, Product $product, string $type, float $amount): void
    {
        FlashSale::forceCreate([
            'name' => 'shop006-sale', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => $type, 'discount_amount' => $amount, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $store->created_by, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Six', 'email' => 'shop006-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function basket($store, Customer $customer, Product $product, int $qty = 1): void
    {
        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?? $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();
    }

    /** A genuine 10%-off coupon belonging to this store. */
    private function coupon($store): void
    {
        DB::table('coupons')->insert([
            'coupon_name' => 'SHOP10', 'coupon_code' => 'SHOP10', 'coupon_type' => 'percentage',
            'discount_amount' => 10, 'coupon_limit' => 100, 'coupon_limit_user' => 100,
            'coupon_expiry_date' => now()->addYear()->toDateString(), 'free_shipping_coupon' => 0,
            'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The real server basket read — the same method `ApiController::place_order()` prices from.
     *
     * @return array<string, mixed>
     */
    private function basketPayload($store, Customer $shopper, array $extra = []): array
    {
        $token = $shopper->createToken('shop006')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', $extra + ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status(),
            'premise: the cart reader answered 200. Body: ' . $response->getContent());

        $data = (array) ($response->json('data') ?? []);
        $this->assertNotSame([], $data, 'premise: the reader returned a data envelope.');

        return $data;
    }

    /** @param array<string, mixed> $breakdown */
    private function amountFor(array $breakdown, string $code): ?float
    {
        foreach ($breakdown['rows'] as $row) {
            if ($row['code'] === $code) {
                return (float) $row['amount'];
            }
        }

        return null;
    }

    /**
     * THE INVARIANT, asserted on every reconciled case: the rows a shopper can add up really do add
     * up to the figure on the pay button.
     *
     * A `disclosure` row is excluded on purpose — under `GAP-143` (a) a basket's merchandise figure
     * already carries the tax band once, so counting the stated tax as a summand would overstate
     * the total by exactly the band.
     *
     * @param array<string, mixed> $breakdown
     */
    private function assertRowsAddUp(array $breakdown): void
    {
        $this->assertTrue($breakdown['reconciled'], sprintf(
            'the breakdown was withdrawn. Payload: %s', json_encode($breakdown)
        ));

        $sum = 0.0;

        foreach ($breakdown['rows'] as $row) {
            if (in_array($row['kind'], [
                ShopperPriceExplanation::KIND_BASE,
                ShopperPriceExplanation::KIND_SAVING,
                ShopperPriceExplanation::KIND_CHARGE,
            ], true)) {
                $sum += (float) $row['amount'];
            }
        }

        $this->assertSame(round((float) $breakdown['payable'], 2), round($sum, 2), sprintf(
            'the rows shown to the shopper do not sum to the payable. Payload: %s',
            json_encode($breakdown)
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | (a) THE SHOPPER'S FIGURE IS THE CHARGED FIGURE
    |--------------------------------------------------------------------------
    */

    public function test_the_shopper_figure_is_the_figure_the_pricing_engine_charges(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $engineAnswer = round((float) Product::ProductPrice($store->slug, $product->id), 2);
        $this->assertSame(80.00, $engineAnswer, 'premise: the engine charges the sale price.');

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);

        $this->assertSame($engineAnswer, $breakdown['payable'],
            'the shopper must be shown the ENGINE\'s price, not one this projection derived.');
        $this->assertSame(100.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_ORIGINAL));
        $this->assertSame(-20.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_DISCOUNT));
        $this->assertRowsAddUp($breakdown);
    }

    public function test_every_discount_layer_is_folded_into_one_figure_that_still_reconciles(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $engineAnswer = round((float) Product::ProductPrice($store->slug, $product->id), 2);
        $this->assertSame(72.00, $engineAnswer,
            'premise: 100.00 -> 80.00 (sale price) -> 72.00 (10% flash sale).');

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);

        $this->assertSame(72.00, $breakdown['payable']);
        $this->assertSame(-28.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_DISCOUNT),
            'two stacked discounts must reach the shopper as ONE figure: naming which layer gave '
            . 'which part is the confidential pricing rule the ruling forbids.');
        $this->assertRowsAddUp($breakdown);

        $rowCodes = array_column($breakdown['rows'], 'code');
        $this->assertSame(1, count(array_keys($rowCodes, ShopperPriceExplanation::ROW_DISCOUNT, true)),
            'a second discount row would be a per-layer disclosure by another name.');
    }

    public function test_tax_is_added_on_a_line_and_the_total_is_still_the_engines(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->taxBand($store, $product, 10.0);

        $engineAnswer = round((float) Product::ProductPrice($store->slug, $product->id), 2);
        $this->assertSame(88.00, $engineAnswer, 'premise: 80.00 + 10% band = 88.00.');

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);

        $this->assertSame(88.00, $breakdown['payable']);
        $this->assertSame(8.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_TAX));
        $this->assertRowsAddUp($breakdown);
    }

    public function test_an_inclusive_pricing_store_tells_the_shopper_the_tax_is_already_in_the_price(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->taxBand($store, $product, 10.0);
        $this->inclusivePricing($store);

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);

        $this->assertSame(80.00, $breakdown['payable'],
            'premise: an inclusive-pricing store adds nothing on top.');
        $this->assertNull($this->amountFor($breakdown, ShopperPriceExplanation::ROW_TAX),
            'a 0.00 tax row is noise; the note carries the fact instead.');
        $this->assertContains('tax_included_in_price', $breakdown['notes']);
        $this->assertRowsAddUp($breakdown);
    }

    public function test_a_sale_price_above_the_list_price_is_not_presented_as_a_discount(): void
    {
        // GAP-311: `sale_price` is an unconditional OVERRIDE, so a sale price above the list price
        // is charged as-is. Printing "Original 100.00 / Discount +20.00" would tell a shopper they
        // were saving money while charging them more.
        [, $store] = $this->tenant();
        $product = $this->product($store, ['sale_price' => 120.00]);

        $this->assertSame(120.00, round((float) Product::ProductPrice($store->slug, $product->id), 2),
            'premise: the engine charges the above-list sale price.');

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);

        $this->assertSame(120.00, $breakdown['payable']);
        $this->assertSame(120.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_ORIGINAL),
            'with nothing taken off, the price asked IS the original selling price.');
        $this->assertNull($this->amountFor($breakdown, ShopperPriceExplanation::ROW_DISCOUNT));
        $this->assertRowsAddUp($breakdown);
    }

    /*
    |--------------------------------------------------------------------------
    | (b) THE PROJECTION REFUSES TO EMIT A FORBIDDEN FIELD — asserted as absence
    |--------------------------------------------------------------------------
    */

    /**
     * Every prohibition in the ruling, driven at once against a fixture that really carries them.
     *
     * The merchant panel, given this same fixture, prints `price_list`, `flash_sale`,
     * `sale_price_override`, the configured stacking mode and the customer group a list resolved
     * for. The shopper payload must name none of them.
     */
    public function test_the_projection_names_no_rule_no_list_and_no_segment(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store, ['cost_price' => 42.50]);
        $this->flashSale($store, $product, 'percentage', 10.0);
        $this->taxBand($store, $product, 10.0);

        // A store-wide first-party price list, which rank 1 makes REPLACE the layers above.
        DB::table('price_lists')->insert([
            'store_id' => $store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 60.00, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('customer_segments')->insert([
            'store_id' => $store->id, 'created_by' => $store->created_by,
            'name' => 'PLATINUM-TIER', 'kind' => 'static', 'definition' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $merchantView = PriceExplanation::forProduct($store->slug, $product->id);
        $this->assertContains('price_list_applied', $merchantView['notes'],
            'premise: the merchant-facing service really does disclose the price list for this '
            . 'fixture, so the shopper projection has something to redact.');

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($store), $product);
        $this->assertTrue($breakdown['reconciled'], 'premise: the fixture produces a real breakdown.');

        $payload = json_encode($breakdown);
        $prose = json_encode(ShopperPriceExplanation::noteText());

        /*
         * THE MERCHANT'S OWN VOCABULARY, read out of the merchant payload rather than typed here,
         * so this case cannot go stale against a component code added to that service later. Every
         * component code and every note code the central service emitted for THIS fixture must be
         * absent from the shopper's.
         */
        foreach (array_column($merchantView['components'], 'code') as $merchantCode) {
            $this->assertStringNotContainsString($merchantCode, (string) $payload, sprintf(
                'the shopper payload carries the merchant-facing component code "%s". The ruling '
                . 'forbids disclosing confidential pricing rules, and a layer code IS the rule\'s '
                . 'name. Payload: %s', $merchantCode, $payload
            ));
        }

        foreach ($merchantView['notes'] as $merchantNote) {
            $this->assertStringNotContainsString($merchantNote, (string) $payload, sprintf(
                'the shopper payload carries the merchant-facing note "%s". Payload: %s',
                $merchantNote, $payload
            ));
        }

        // And the named prohibitions, in the words the ruling uses, over both the payload and the
        // prose a surface renders beside it.
        $forbidden = [
            'cost_price', 'cost price', '42.5', 'margin', 'profit',
            'PLATINUM-TIER', 'segment', 'customer group', 'customer_group',
            'price list', 'Price Lists', 'price_list', 'flash sale', 'Flash sale',
            'sale_price', 'Discount Rules', 'wholesale', 'tier', 'engine', 'component',
        ];

        foreach ($forbidden as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, (string) $payload, sprintf(
                'the shopper payload discloses "%s". Payload: %s', $needle, $payload
            ));
            $this->assertStringNotContainsStringIgnoringCase($needle, (string) $prose, sprintf(
                'the shopper-facing prose discloses "%s".', $needle
            ));
        }
    }

    /**
     * The payload is a CLOSED vocabulary, which is the structural half of the redaction.
     *
     * Driven over every shape the service can produce, because the leak that matters is the one
     * a single-fixture case would not reach.
     */
    public function test_the_payload_is_a_closed_vocabulary(): void
    {
        [, $store] = $this->tenant();
        $storeModel = $this->storeModel($store);

        $plain = $this->product($store, ['sale_price' => 0]);
        $discounted = $this->product($store);
        $this->flashSale($store, $discounted, 'flat', 5.0);
        $taxed = $this->product($store);
        $this->taxBand($store, $taxed, 7.5);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $discounted, 2);
        $this->coupon($store);

        $payloads = [
            'plain line' => ShopperPriceExplanation::forProductLine($storeModel, $plain),
            'discounted line' => ShopperPriceExplanation::forProductLine($storeModel, $discounted, 0, 3),
            'taxed line' => ShopperPriceExplanation::forProductLine($storeModel, $taxed),
            'basket' => ShopperPriceExplanation::forBasket(
                $this->basketPayload($store, $shopper, ['coupon_code' => 'SHOP10']), $storeModel, 12.50
            ),
            'empty basket' => ShopperPriceExplanation::forBasket([], $storeModel),
            'rubbish basket' => ShopperPriceExplanation::forBasket('not a basket', $storeModel),
        ];

        foreach ($payloads as $label => $payload) {
            $this->assertSame(
                ShopperPriceExplanation::TOP_LEVEL_KEYS,
                array_keys($payload),
                sprintf('the %s payload does not carry exactly the declared key set. A field added '
                    . 'here reaches every storefront surface at once, so it must be a deliberate '
                    . 'edit to the declared list. Payload: %s', $label, json_encode($payload))
            );

            foreach ($payload['rows'] as $row) {
                $this->assertContains($row['code'], ShopperPriceExplanation::ROW_CODES, sprintf(
                    'the %s payload emitted row code "%s", which is outside the declared set. '
                    . 'Payload: %s', $label, $row['code'], json_encode($payload)
                ));

                $this->assertSame(['code', 'label', 'amount', 'kind'], array_keys($row), sprintf(
                    'the %s payload\'s rows carry an undeclared field.', $label
                ));

                $this->assertIsFloat($row['amount'], sprintf('%s: an amount must be a number.', $label));
            }

            foreach ($payload['notes'] as $note) {
                $this->assertContains($note, ShopperPriceExplanation::NOTE_CODES, sprintf(
                    'the %s payload emitted note "%s", which is outside the declared set.',
                    $label, $note
                ));
            }
        }
    }

    public function test_an_unavailable_breakdown_shows_nothing_rather_than_a_partial_one(): void
    {
        [, $store] = $this->tenant();

        $breakdown = ShopperPriceExplanation::forBasket([], $this->storeModel($store));

        $this->assertFalse($breakdown['reconciled']);
        $this->assertSame([], $breakdown['rows'],
            'a withdrawn breakdown must carry NO rows: a shopper cannot act on a discrepancy, so '
            . 'half a breakdown is worse than none.');
        $this->assertNull($breakdown['payable']);
        $this->assertSame(['breakdown_unavailable'], $breakdown['notes']);
    }

    /**
     * THE LOAD-BEARING CASE, DOOR 1: the central service refuses, so the projection refuses.
     *
     * Reached for real rather than by reflection. `PriceExplanation::forProduct()` does its own
     * `Product::find()`, so a row deleted under a loaded model drives its `product_not_found`
     * refusal through the shipped code path — there is no seam in the pricing path that a test
     * body can open without contriving one, and `PriceExplanationTest` records that a contrived
     * slug was tried first and raised a `TypeError` instead of charging a different price.
     */
    public function test_the_line_breakdown_is_withdrawn_when_the_central_service_refuses(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $storeModel = $this->storeModel($store);

        $this->assertTrue(
            ShopperPriceExplanation::forProductLine($storeModel, $product)['reconciled'],
            'control: this fixture reconciles while the row is there, so the refusal below is the '
            . 'predicate and not a broken fixture.'
        );

        DB::table('products')->where('id', $product->id)->delete();
        (new Product)->flushCache();

        $refused = PriceExplanation::forProduct($store->slug, (int) $product->id);
        $this->assertFalse($refused['reconciled'],
            'premise: the central service really does refuse for this input.');

        $breakdown = ShopperPriceExplanation::forProductLine($storeModel, $product);

        $this->assertFalse($breakdown['reconciled'], sprintf(
            'the projection presented a breakdown the central service had already withdrawn. '
            . 'Payload: %s', json_encode($breakdown)
        ));
        $this->assertSame([], $breakdown['rows']);
    }

    /**
     * DOOR 2: an `unexplained` residual is honoured, never absorbed.
     *
     * `PriceExplanation` appends that component when its own components do not account for the
     * engine's price and says in its own words that the breakdown *"must not be presented as the
     * reason for the price"*. A projection that quietly folded it into the discount bucket would
     * make the arithmetic close and the statement false — which is the one failure mode a shopper
     * cannot detect. Driven against `bucket()` directly, the same choice
     * `PriceExplanationTest::test_the_refusal_branch_names_signs_and_flags_an_unaccounted_difference`
     * makes and for the same reason.
     */
    public function test_an_unexplained_residual_is_honoured_rather_than_absorbed(): void
    {
        $bucket = new \ReflectionMethod(ShopperPriceExplanation::class, 'bucket');
        $bucket->setAccessible(true);

        $accounted = [
            ['code' => 'base_list_price', 'label' => 'List price', 'amount' => 100.00, 'detail' => ''],
            ['code' => 'sale_price_override', 'label' => 'Sale price', 'amount' => -20.00, 'detail' => ''],
        ];

        $this->assertSame([100.00, -20.00, 0.00, false], $bucket->invoke(null, $accounted),
            'control: a reconciled component list buckets into base, adjustment and band.');

        $unaccounted = array_merge($accounted, [
            ['code' => 'unexplained', 'label' => 'Unexplained difference', 'amount' => 8.00, 'detail' => ''],
        ]);

        $this->assertNull($bucket->invoke(null, $unaccounted),
            'THE LOAD-BEARING ASSERTION. An 8.00 hole the central service refused to stand behind '
            . 'must not become 8.00 of "discount" on a shopper\'s screen.');
    }

    public function test_a_product_from_another_store_yields_no_breakdown(): void
    {
        // `Product` is absent from `config/tenancy.php`'s `scoped_models`, so no global scope adds
        // a predicate for any principal. Six numbers about another merchant's store are still
        // another merchant's store.
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();
        $productB = $this->product($storeB);

        $breakdown = ShopperPriceExplanation::forProductLine($this->storeModel($storeA), $productB);

        $this->assertFalse($breakdown['reconciled'], 'store A explained store B\'s product.');
        $this->assertSame([], $breakdown['rows']);

        $own = ShopperPriceExplanation::forProductLine($this->storeModel($storeB), $productB);
        $this->assertTrue($own['reconciled'],
            'control: the owning store DOES get the breakdown, so the refusal above is the '
            . 'predicate and not a broken fixture.');
    }

    /*
    |--------------------------------------------------------------------------
    | (c) THE BASKET — the figure on the pay button
    |--------------------------------------------------------------------------
    */

    public function test_the_basket_breakdown_equals_what_the_server_will_charge(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);

        $basket = $this->basketPayload($store, $shopper);
        $breakdown = ShopperPriceExplanation::forBasket($basket, $this->storeModel($store));

        $this->assertSame(round((float) $basket['total_sub_price'], 2), $breakdown['payable'],
            'the payable must be the server\'s own basket figure.');
        $this->assertSame(160.00, $breakdown['payable'], 'premise: 2 x 80.00.');
        $this->assertSame(200.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_ORIGINAL));
        $this->assertSame(-40.00, $this->amountFor($breakdown, ShopperPriceExplanation::ROW_DISCOUNT));
        $this->assertRowsAddUp($breakdown);
    }

    public function test_the_basket_reports_the_actual_coupon_saving(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);
        $this->coupon($store);

        $withoutCoupon = $this->basketPayload($store, $shopper);
        $withCoupon = $this->basketPayload($store, $shopper, ['coupon_code' => 'SHOP10']);

        $this->assertGreaterThan(0.0, (float) $withCoupon['total_coupon_price'],
            'premise: the coupon really applied. Payload: ' . json_encode($withCoupon));

        $breakdown = ShopperPriceExplanation::forBasket($withCoupon, $this->storeModel($store));

        $this->assertSame(
            -round((float) $withCoupon['total_coupon_price'], 2),
            $this->amountFor($breakdown, ShopperPriceExplanation::ROW_COUPON),
            'the coupon row must be the saving the SERVER allocated, not the coupon\'s face value: '
            . 'a flat coupon larger than the basket is capped, and the ruling asks for the ACTUAL '
            . 'coupon savings.'
        );

        $this->assertSame(
            round((float) $withoutCoupon['total_sub_price'] - (float) $withCoupon['total_sub_price'], 2),
            round(-(float) $this->amountFor($breakdown, ShopperPriceExplanation::ROW_COUPON), 2),
            'the saving shown must equal the drop in the amount the server will charge — the same '
            . 'measurement AppliedCouponDiscountRecordedTest makes against the stored order.'
        );

        $this->assertRowsAddUp($breakdown);
    }

    public function test_tax_is_stated_on_a_basket_and_is_not_added_to_the_total(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->taxBand($store, $product, 10.0);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);

        $basket = $this->basketPayload($store, $shopper);
        $breakdown = ShopperPriceExplanation::forBasket($basket, $this->storeModel($store));

        $tax = $this->amountFor($breakdown, ShopperPriceExplanation::ROW_TAX);
        $this->assertNotNull($tax, 'the shopper is owed the tax figure. Payload: ' . json_encode($breakdown));
        $this->assertSame(round((float) $basket['total_tax_price'], 2), $tax,
            'the tax row must be the server\'s own disclosed applicable tax.');

        foreach ($breakdown['rows'] as $row) {
            if ($row['code'] === ShopperPriceExplanation::ROW_TAX) {
                $this->assertSame(ShopperPriceExplanation::KIND_DISCLOSURE, $row['kind'],
                    'GAP-143 (a): the band is already inside the basket\'s merchandise figure, so '
                    . 'adding the stated tax again would overstate the total by exactly the band.');
            }
        }

        $this->assertRowsAddUp($breakdown);
    }

    public function test_shipping_is_a_row_when_the_server_has_resolved_it_and_a_note_when_it_has_not(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $basket = $this->basketPayload($store, $shopper);
        $storeModel = $this->storeModel($store);

        $unresolved = ShopperPriceExplanation::forBasket($basket, $storeModel);
        $this->assertNull($this->amountFor($unresolved, ShopperPriceExplanation::ROW_SHIPPING));
        $this->assertContains('shipping_calculated_at_checkout', $unresolved['notes'],
            'a shopper must be told the total does not yet include delivery.');
        $this->assertRowsAddUp($unresolved);

        $resolved = ShopperPriceExplanation::forBasket(
            $basket, $storeModel, 15.00, round((float) $basket['total_sub_price'], 2) + 15.00
        );
        $this->assertSame(15.00, $this->amountFor($resolved, ShopperPriceExplanation::ROW_SHIPPING));
        $this->assertNotContains('shipping_calculated_at_checkout', $resolved['notes']);
        $this->assertRowsAddUp($resolved);
    }

    public function test_a_basket_breakdown_is_withdrawn_when_it_disagrees_with_the_payable(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $basket = $this->basketPayload($store, $shopper);
        $storeModel = $this->storeModel($store);

        $this->assertTrue(ShopperPriceExplanation::forBasket($basket, $storeModel)['reconciled'],
            'premise: the untouched basket reconciles.');

        // The surface is about to charge something the rows do not account for.
        $breakdown = ShopperPriceExplanation::forBasket($basket, $storeModel, null, 999.00);

        $this->assertFalse($breakdown['reconciled'], sprintf(
            'the projection presented rows that do not add up to the amount being charged. '
            . 'Payload: %s', json_encode($breakdown)
        ));
        $this->assertSame([], $breakdown['rows']);
    }

    /*
    |--------------------------------------------------------------------------
    | (d) BILINGUAL — a missing entry renders perfectly in the wrong language
    |--------------------------------------------------------------------------
    */

    public function test_every_shopper_facing_string_has_a_real_arabic_entry(): void
    {
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);
        $this->assertIsArray($arabic, 'premise: the Arabic catalogue parsed.');

        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->taxBand($store, $product, 10.0);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 2);
        $this->coupon($store);

        $strings = array_values(ShopperPriceExplanation::noteText());

        $basket = $this->basketPayload($store, $shopper, ['coupon_code' => 'SHOP10']);

        $breakdowns = [
            ShopperPriceExplanation::forProductLine($this->storeModel($store), $product),
            ShopperPriceExplanation::forBasket(
                $basket, $this->storeModel($store), 10.00,
                round((float) $basket['total_sub_price'], 2) + 10.00
            ),
        ];

        foreach ($breakdowns as $breakdown) {
            $this->assertTrue($breakdown['reconciled'], sprintf(
                'premise: this case must drive a REAL breakdown, or it asserts the Arabic entries '
                . 'of an empty row list. Payload: %s', json_encode($breakdown)
            ));

            foreach ($breakdown['rows'] as $row) {
                $strings[] = $row['label'];
            }
        }

        foreach (array_unique($strings) as $string) {
            $this->assertArrayHasKey($string, $arabic, sprintf(
                'the shopper-facing string "%s" has no Arabic entry, so the Arabic storefront '
                . 'renders it in English — perfectly, in the right direction, with HTTP 200 and no '
                . 'log line.', $string
            ));

            $this->assertNotSame('', trim((string) $arabic[$string]), sprintf(
                'the Arabic entry for "%s" is empty.', $string
            ));

            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $arabic[$string], sprintf(
                'the Arabic entry for "%s" contains no Arabic script, so it is a placeholder.',
                $string
            ));
        }
    }
}
