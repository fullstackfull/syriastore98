<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\TaxOption;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F079` — `POST api/{slug}/tax-guest` RETURNED ZERO TAX FOR EVERY STORE, PRODUCT AND BASKET.
 * =================================================================================================
 *
 * `Api\ApiController::tax_guest()` built `Tax::TaxCount()`'s argument as exactly
 * `['slug', 'store_id', 'sub_total']`. `TaxCount()` opens with
 * `$product_tax_id = !empty($data['product_tax_id']) ? … : 0;` and then `Tax::find(0)`, which is
 * null — so the whole computation was gated off and the endpoint answered `total_tax_price` 0.00
 * and `final_price` equal to the subtotal, whatever the store had configured.
 *
 * AND A CLIENT COULD NOT WORK AROUND IT: the handler read **no** product or tax identifier from the
 * request at all, so there was nothing to send.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE FIX TAKES A PRODUCT RATHER THAN A TAX GROUP, WHICH IS THE WHOLE DESIGN QUESTION
 * -------------------------------------------------------------------------------------------------
 *
 * Tax on this platform is PER PRODUCT — `products.tax_id` names the group — and `taxes` carries no
 * default-group flag (its migration declares none). So there is no "the store's tax" to look up
 * from a subtotal alone, and a fix that invented one would be a new business rule.
 *
 * BOTH SIBLINGS ALREADY DERIVE IT FROM A STORE-OWNED PRODUCT, so this follows them rather than
 * inventing a shape. `Api\ApiController::variant_list()` resolves
 * `Product::where('id', …)->where('store_id', $store->id)` and passes `$product->tax_id`; the web
 * twin `CartController::get_tax_data()` takes `product_id`, resolves it against the slug's store
 * and reads `$Product->tax_id`. The guest API endpoint was the only one of the three with no way
 * to say which product it was quoting for.
 *
 * AND NO CALLER INPUT REACHES `Tax::find()`. That matters: `Tax` is absent from
 * `config/tenancy.php`'s `scoped_models` and registers no `StoreScope`, so forwarding a posted
 * `product_tax_id` straight through would feed an unscoped lookup — inert today, because
 * `Tax::tax_methods()` scopes its methods to the group's own store and a foreign group yields an
 * empty set, but wrong. Deriving the group from a store-scoped PRODUCT row means the id never comes
 * from the request, so the shared `TaxCount()` is not touched and its other ten call sites are
 * unaffected.
 *
 * A SUBTOTAL-ONLY CALL STILL ANSWERS ZERO, and that is correct rather than residual: nothing in the
 * request says which tax group applies. It is asserted below so the behaviour is deliberate and not
 * mistaken for the defect persisting.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TRAPS THIS FIXTURE WALKS AROUND, EACH ONE MEASURED SOMEWHERE IN THIS PROJECT
 * -------------------------------------------------------------------------------------------------
 *
 * `TaxMethod::$fillable` omits `store_id`, so `create([... 'store_id' => …])` drops it silently —
 * `forceCreate` throughout. `Tax` and `TaxMethod` are `Cachable`, so the fixture is written through
 * Eloquent rather than `DB::table()`. And the endpoint is driven with a MERCHANT and a DRIVER token
 * as well as a customer's, because `custom.auth` logs each into its own guard and a customer-only
 * probe could not show that the zero was unconditional rather than a guard artefact.
 */
final class GuestTaxEndpointTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const RATE_A = 15;
    private const RATE_B = 40;

    /** @return array{0: Store, 1: Product} a store with one tax group at $rate, and a product in it */
    private function storeTaxedAt(int $rate): array
    {
        [, $store] = $this->makeTenant();

        /* `created_by` is NOT NULL with no default on `tax_options`; the migration is the schema. */
        foreach (['price_type' => 'exclusive', 'shop_price' => 'excluding'] as $name => $value) {
            TaxOption::forceCreate([
                'name' => $name,
                'value' => $value,
                'store_id' => $store->id,
                'created_by' => $store->created_by,
            ]);
        }

        /*
         * DECOY GROUPS, SO `tax_id` AND `product_id` CANNOT COINCIDE — AND A MUTATION IS WHY.
         *
         * In a fresh database the first product and the first tax group are both id 1, so the
         * mutation that forwards the posted `product_id` straight through as `product_tax_id`
         * (bypassing the product row entirely, which is the one-line "fix" the finding's wording
         * invites and which feeds caller input into an unscoped `Tax::find()`) produced the RIGHT
         * answer and SURVIVED. Measured, not foreseen.
         *
         * Three throwaway groups push the real one's id away from the product's, so the two code
         * shapes answer differently and the test can tell them apart. They carry no methods, so
         * `tax_methods()` yields an empty set for them.
         *
         * AND THEY BELONG TO NO STORE, WHICH IS ALSO MUTATION-DRIVEN. On the fixture store they
         * became its FIRST group, so the OTHER mutation -- a fallback that invents "the store's
         * tax" as `Tax::where('store_id', ...)->first()` -- found a method-less decoy, quoted zero
         * and SURVIVED. With `store_id` null they are outside every store's lookup, the fixture
         * store has exactly one group, and that mutation is caught. Two mutations, two fixture
         * corrections, in opposite directions.
         */
        for ($ssDecoy = 0; $ssDecoy < 3; $ssDecoy++) {
            Tax::forceCreate(['name' => 'decoy-' . uniqid(), 'store_id' => null]);
        }

        $tax = Tax::forceCreate(['name' => 'VAT ' . $rate, 'store_id' => $store->id]);

        TaxMethod::forceCreate([
            'name' => 'band ' . $rate,
            'tax_rate' => (string) $rate,
            'tax_id' => $tax->id,
            'country_id' => null,
            'state_id' => null,
            'city_id' => null,
            'priority' => '0',
            'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => 'taxed-' . uniqid(),
            'slug' => 'taxed-' . uniqid(),
            'price' => 100,
            'sale_price' => 100,
            'tax_id' => $tax->id,
            'product_stock' => 10,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_status' => 'in_stock',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        return [$store, $product];
    }

    private function shopperTokenIn(Store $store): string
    {
        return Customer::forceCreate([
            'first_name' => 'Guest', 'last_name' => 'Quote',
            'email' => 'q' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ])->createToken('auth_token', ['storefront'])->plainTextToken;
    }

    private function quote(Store $store, string $token, array $payload)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/{$store->slug}/tax-guest", array_merge(['sub_total' => 100], $payload));
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    /**
     * THE FIXTURE'S TAX REALLY RESOLVES. `TaxMethod::$fillable` omits `store_id` and
     * `Tax::tax_methods()` admits only the top-priority band for the group's own store (or a null
     * one) — so a fixture that looked right and yielded an empty method set would make every case
     * below pass against a zero that the fixture, not the handler, had caused.
     */
    #[Test]
    public function test_premise_the_fixture_tax_group_yields_a_method_at_the_expected_rate(): void
    {
        [$store, $product] = $this->storeTaxedAt(self::RATE_A);

        $group = Tax::withoutGlobalScopes()->findOrFail($product->tax_id);

        $this->assertNotSame((int) $product->id, (int) $product->tax_id,
            'PREMISE: the fixture product\'s id equals its tax group\'s id, so a handler that '
            . 'forwarded the posted `product_id` as a TAX GROUP id would quote correctly by '
            . 'coincidence. The decoy groups exist to keep these two numbers apart; a mutation '
            . 'survived before they did.');

        $this->assertSame((int) $store->id, (int) $group->store_id,
            'PREMISE: the tax group does not belong to the fixture store, so `tax_methods()` scopes '
            . 'it away and the zero below would be the fixture\'s doing.');

        $methods = $group->tax_methods();

        $this->assertCount(1, $methods,
            'PREMISE: the group yields ' . count($methods) . ' method(s), not one. `TaxMethod` does '
            . 'not accept `store_id` through `$fillable`, so a `create()` would have dropped it.');
        $this->assertSame((float) self::RATE_A, (float) $methods[0]->tax_rate,
            'PREMISE: the band is not at the rate this file asserts.');
    }

    #[Test]
    public function test_premise_the_endpoint_refuses_a_caller_with_no_token(): void
    {
        [$store, $product] = $this->storeTaxedAt(self::RATE_A);

        $response = $this->postJson("/api/{$store->slug}/tax-guest", [
            'sub_total' => 100, 'product_id' => $product->id,
        ]);

        $this->assertSame(401, $response->getStatusCode(),
            'PREMISE: the route no longer carries `custom.auth`, so the "-guest" suffix now really '
            . 'does mean public and the reachability of this endpoint has changed.');
    }

    // =============================================================================================
    //  THE DEFECT
    // =============================================================================================

    #[Test]
    public function test_the_endpoint_quotes_the_stores_configured_tax(): void
    {
        [$store, $product] = $this->storeTaxedAt(self::RATE_A);
        $token = $this->shopperTokenIn($store);

        $response = $this->quote($store, $token, ['product_id' => $product->id]);

        $this->assertSame(1, $response->json('status'),
            'the endpoint refused the call: ' . (string) $response->getContent());

        $this->assertSame('15.00', (string) $response->json('data.total_tax_price'), sprintf(
            "P4-F079: the endpoint quoted %s tax on a store configured at %d%%.\n\n"
            . '`tax_guest()` built `TaxCount()`\'s argument without a `product_tax_id`, so '
            . '`Tax::find(0)` was null and the whole computation was gated off. A client could not '
            . 'work around it: the handler read no product or tax identifier from the request at all.',
            var_export($response->json('data.total_tax_price'), true),
            self::RATE_A
        ));

        $this->assertSame('115.00', (string) $response->json('data.final_price'),
            'the quoted total does not include the tax, so the figure a guest is shown at checkout '
            . 'is the subtotal.');
    }

    /**
     * STORE ISOLATION, which is what stops the fix reintroducing either of the two paths the
     * reviewer of this finding named: `TaxCount()` defaulting `store_id` to the literal 1, and an
     * unscoped `Tax::find()` on caller input.
     */
    #[Test]
    public function test_the_quote_uses_this_stores_rate_and_never_another_stores(): void
    {
        [$storeA, $productA] = $this->storeTaxedAt(self::RATE_A);
        [, $productB] = $this->storeTaxedAt(self::RATE_B);
        $token = $this->shopperTokenIn($storeA);

        $this->assertSame('15.00',
            (string) $this->quote($storeA, $token, ['product_id' => $productA->id])->json('data.total_tax_price'),
            'store A\'s own product did not quote store A\'s rate.');

        /* B's product named on A's slug: the product is not A's, so there is no group to apply. */
        $foreign = $this->quote($storeA, $token, ['product_id' => $productB->id]);

        $this->assertSame('0.00', (string) $foreign->json('data.total_tax_price'),
            'a FOREIGN product id quoted a tax rate on this store\'s endpoint. The product must be '
            . 'resolved with `where(\'store_id\', $store->id)`, as `variant_list()` and the web '
            . 'twin both do — otherwise the group comes from another tenant\'s catalogue.');
        $this->assertSame('100.00', (string) $foreign->json('data.final_price'),
            'the foreign product changed the quoted total.');
    }

    /**
     * A SUBTOTAL-ONLY CALL STILL ANSWERS ZERO, AND THAT IS CORRECT. Nothing in such a request says
     * which tax group applies — tax is per product and `taxes` has no default-group flag — so this
     * asserts the deliberate answer rather than leaving it to look like the defect persisting.
     */
    /**
     * **A PRODUCT DEACTIVATED BETWEEN BASKET AND QUOTE IS STILL QUOTED ITS CORRECT TAX — AND THIS
     * CASE EXISTS BECAUSE THE `P4-F079` FIX PUT THIS DOOR INTO THE UNFILTERED-READERS CENSUS
     * (`GAP-412`).**
     *
     * `SearchDoesNotOfferUnpublishedProductsTest::test_the_census_of_unfiltered_storefront_readers_is_recorded`
     * counts every storefront reader of `products` that applies no `where('status', 1)`. The
     * `P4-F079` fix added one such read here — a store-scoped lookup whose ONLY purpose is to get
     * the product's `tax_id` — so the population grew by one and the bound reddened. That is the
     * census doing its job, and it forces this question to be answered rather than absorbed.
     *
     * **THE ANSWER IS THAT THIS DOOR BELONGS IN THE POPULATION, AND IT IS MEASURED RATHER THAN
     * ARGUED.** Adding `->where('status', 1)` here does not make the door safer; it makes it quote
     * **ZERO TAX** for a deactivated product, because `$taxedProduct` is then null, no
     * `product_tax_id` reaches `Tax::TaxCount()`, and `Tax::find(0)` gates the whole computation
     * off. **That is `P4-F079` itself, reintroduced for exactly the products a shopper is most
     * likely to hit it on.** The mutation is recorded in the census entry; this case pins the
     * behaviour it protects.
     *
     * **WHAT A SHOPPER SEES, stated because it is a checkout path.** A product deactivated after
     * it was put in the basket is quoted its correct tax, so the figure at checkout matches what
     * the order writer will charge. With the predicate the quote would show no tax and the order
     * writers — `place_order`, `confirm_order`, `ordersave`, all three themselves unfiltered —
     * would still charge it, so the shopper would be shown one total and billed another. **A quote
     * that disagrees with the charge is worse than either answer.**
     *
     * **AND IT IS NOT THIS DOOR'S DECISION TO MAKE.** Whether a deactivated product may be bought
     * at all is the ORDER WRITERS' rule, and that is the open owner decision the census's own
     * docblock enumerates — *"whether a product deactivated mid-checkout can still be paid for
     * (`place_order`, `confirm_order`, `ordersave`)"*. A tax quote is a PRICING reader, not an
     * availability gate; making it the gate would decide the owner's question by side effect, in
     * the one place where the symptom is a silently wrong number.
     */
    #[Test]
    public function test_a_deactivated_product_is_still_quoted_its_correct_tax(): void
    {
        [$store, $product] = $this->storeTaxedAt(self::RATE_A);
        $token = $this->shopperTokenIn($store);

        \DB::table('products')->where('id', $product->id)->update(['status' => 0]);
        (new \App\Models\Product)->flushCache();

        $this->assertSame(0, (int) \DB::table('products')->where('id', $product->id)->value('status'),
            'premise: the product was not actually deactivated, so this case is vacuous.');

        $response = $this->quote($store, $token, ['product_id' => $product->id]);

        $this->assertSame(1, $response->json('status'),
            'the endpoint refused the call: ' . (string) $response->getContent());

        $this->assertSame('15.00', (string) $response->json('data.total_tax_price'),
            'a product deactivated between basket and quote is now quoted ZERO tax, which is '
            . 'P4-F079 reintroduced — and the order writers would still charge it, so the shopper '
            . 'is shown one total and billed another. If a status predicate was added here '
            . 'deliberately, that is the OWNER decision the unfiltered-readers census names, and '
            . 'this case must be inverted with the decision cited rather than deleted.');

        $this->assertSame('115.00', (string) $response->json('data.final_price'),
            'the quoted total no longer includes the tax for a deactivated product');
    }

    #[Test]
    public function test_a_call_naming_no_product_still_answers_zero(): void
    {
        [$store] = $this->storeTaxedAt(self::RATE_A);
        $token = $this->shopperTokenIn($store);

        $response = $this->quote($store, $token, []);

        $this->assertSame(1, $response->json('status'), 'a subtotal-only call must still be answered.');
        $this->assertSame('0.00', (string) $response->json('data.total_tax_price'),
            'a request that names no product was given a tax rate. There is no "the store\'s tax" '
            . 'to apply — `products.tax_id` names the group and `taxes` carries no default flag — '
            . 'so inventing one here would be a new business rule.');
        $this->assertSame('100.00', (string) $response->json('data.final_price'));
    }

    /** An unknown product id must not be a crash, and must not borrow a group. */
    #[Test]
    public function test_an_unknown_product_id_answers_zero_rather_than_failing(): void
    {
        [$store] = $this->storeTaxedAt(self::RATE_A);
        $token = $this->shopperTokenIn($store);

        $response = $this->quote($store, $token, ['product_id' => 99999999]);

        $this->assertSame(200, $response->getStatusCode(), 'an unknown product id was a hard error.');
        $this->assertSame('0.00', (string) $response->json('data.total_tax_price'));
    }

    // =============================================================================================
    //  THE GUARD-CLASS LEGS — a customer-token probe cannot see this on its own
    // =============================================================================================

    /**
     * `custom.auth` logs a token's owner into whichever guard matches its tokenable class, so a
     * MERCHANT's and a DRIVER's token both pass it while `auth('customers')` stays null. Driven
     * here because a customer-only probe could not show that the quote is the same for all three —
     * i.e. that the zero was the missing tax group and not a guard artefact.
     */
    #[Test]
    public function test_a_merchant_token_and_a_driver_token_get_the_same_quote(): void
    {
        [$store, $product] = $this->storeTaxedAt(self::RATE_A);

        $merchantToken = User::findOrFail($store->created_by)
            ->createToken('auth_token', ['merchant'])->plainTextToken;

        $driver = DeliveryBoy::withoutGlobalScopes()->firstOrNew(['email' => 'd' . uniqid() . '@example.test']);
        $driver->forceFill([
            'name' => 'Driver', 'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ])->save();
        $driverToken = $driver->createToken('auth_token', ['delivery'])->plainTextToken;

        foreach (['merchant' => $merchantToken, 'driver' => $driverToken] as $who => $token) {
            $response = $this->quote($store, $token, ['product_id' => $product->id]);

            $this->assertSame(1, $response->json('status'),
                "{$who}: the quote was refused — " . (string) $response->getContent());
            $this->assertSame('15.00', (string) $response->json('data.total_tax_price'),
                "{$who}: a non-customer principal got a different quote, so this endpoint's answer "
                . 'depends on which guard the bearer resolved into. The tax group comes from the '
                . 'PRODUCT and the store comes from the ROUTE, so it must not.');
        }
    }
}
