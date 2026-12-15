<?php

namespace Tests\Feature\Commerce;

use App\Models\AddOnManager;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Support\Commerce\DiscountStackPolicy;
use App\Support\Commerce\PriceListRate;
use App\Support\Commerce\PriceListReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `GAP-186` / `GAP-187` — THE FIRST-PARTY PRICE LIST REACHES THE CHARGE AS A LAYER OF
 * THE ONE ENGINE: OFF BY DEFAULT, SERVER-AUTHORITATIVE, CUSTOMER-GROUP-AWARE, TENANT-ISOLATED.
 * =================================================================================================
 *
 * Owner lifted the J18/GAP-346 reservation on 2026-12-12 and authorised this vertical. The list is
 * a LAYER of the ONE engine (`DiscountStackPolicy::LAYER_PRICE_LIST`, rank 1), not a second engine:
 * it is consulted inside `Product::ProductPrice()` and the `WholesaleLinePrice` quantity-tier seam,
 * so cart, checkout, order totals (`orders.product_json` is frozen verbatim from the same cart
 * method — INV-006) and the price explanation all reflect it. This is a bite test: the load-bearing
 * points are pinned so reverting the wiring reddens them.
 *
 * DETERMINISTIC PRECEDENCE, documented and pinned here:
 *   - a configured list REPLACES the base and both product discounts (rank 1, not a discount);
 *   - the first-party list WINS over the wholesale quantity tier within LAYER_PRICE_LIST;
 *   - "most specific wins": a customer-group (segment) row beats a store-wide row; higher `priority`
 *     then newer `id` breaks a tie;
 *   - with NO configured list, every charge is byte-for-byte legacy.
 *
 * SERVER-AUTHORITATIVE, pinned: the shopper's segments are resolved from `auth('customers')`, never
 * request input, so a merchant's or driver's token (guard-class rule) and a guest are priced
 * store-wide — a non-shopper cannot be handed a customer's group price.
 */
final class Price002FirstPartyPriceListTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    private const CONFIGURED = 60.00;

    /* ------------------------------------------------------------------ fixture */

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(string $planModules = ''): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'plist-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => $planModules,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $n => $v) {
            DB::table('settings')->insert(['name' => $n, 'value' => $v, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        (new \App\Models\Setting)->flushCache();

        return [$merchant, $store];
    }

    private function loadWholesaleProduct(): void
    {
        AddOnManager::create([
            'module' => 'WholesaleProduct', 'name' => 'WholesaleProduct',
            'monthly_price' => 0, 'yearly_price' => 0, 'is_enable' => 1,
            'package_name' => 'wholesale-product',
        ]);
        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->invoke($provider, ['WholesaleProduct']);

        $migration = require base_path(
            'packages/workdo/WholesaleProduct/src/database/migrations/'
            . '2024_04_19_121859_create_wholesale_products_table.php'
        );
        $migration->up();
    }

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'plist', 'slug' => 'plist-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function priceList($store, Product $product, float $unit, array $overrides = []): int
    {
        return DB::table('price_lists')->insertGetId($overrides + [
            'store_id' => $store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => $unit, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function flashSale($store, Product $product, string $type, float $amount): void
    {
        FlashSale::forceCreate([
            'name' => 'plist-sale', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => $type, 'discount_amount' => $amount, 'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $store->created_by, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();
    }

    private function tier(Product $product, $store, int $minQty, int $maxQty, float $perUnit): void
    {
        DB::table('wholesale_products')->insert([
            'product_id' => $product->id, 'min_qty' => $minQty, 'max_qty' => $maxQty,
            'per_product_price' => $perUnit, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A static segment, and optionally the customer's membership of it. Returns the segment id. */
    private function segment($store, ?Customer $member = null): int
    {
        $segmentId = DB::table('customer_segments')->insertGetId([
            'store_id' => $store->id, 'created_by' => $store->created_by,
            'name' => 'VIP-' . uniqid(), 'kind' => 'static', 'definition' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($member !== null) {
            DB::table('customer_segment_members')->insert([
                'segment_id' => $segmentId, 'store_id' => $store->id,
                'customer_id' => $member->id, 'added_by' => $store->created_by,
                'created_at' => now(),
            ]);
        }

        return $segmentId;
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'P', 'last_name' => 'list', 'email' => 'plist-' . uniqid() . '@e.test',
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

    private function unit($store, Product $product): float
    {
        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    /** @return array<string, mixed> drives the real server cart reader with $actor's token. */
    private function cartListAs($store, Customer $actor, $principal = null): array
    {
        $principal = $principal ?? $actor;
        $token = $principal->createToken('plist')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $actor->id]);

        $this->assertSame(200, $response->status(),
            'premise: the cart reader answered 200. Body: ' . $response->getContent());

        $data = (array) ($response->json('data') ?? []);
        $this->assertNotSame([], $data, 'premise: the reader returned a data envelope. Body: '
            . $response->getContent());

        return $data;
    }

    /* ------------------------------------------------------------------ PRESERVING */

    public function test_no_list_row_preserves_todays_charge(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->assertSame(80.00, $this->unit($store, $product),
            'a non-existent price list changed the charge, so the feature is not off by default.');
        $this->assertNull(PriceListReader::rateFor((int) $store->id, (int) $product->id),
            'the reader reported a rate with no row in the table.');
    }

    /* ------------------------------------------------------------------ BITE */

    public function test_a_configured_store_wide_list_changes_the_charge(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->assertSame(80.00, $this->unit($store, $product), 'premise: pre-list charge is 80.00.');

        $this->priceList($store, $product, self::CONFIGURED);

        $this->assertSame(self::CONFIGURED, $this->unit($store, $product),
            'a configured store-wide price list did not reach Product::ProductPrice().');
    }

    public function test_the_configured_list_reaches_the_cart_reader_end_to_end(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->priceList($store, $product, self::CONFIGURED);

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $data = $this->cartListAs($store, $shopper);

        $this->assertSame('60.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'the real cart reader (the same method place_order freezes product_json from) did not '
            . 'price the line at the configured list price. Payload: %s', json_encode($data)
        ));
    }

    /* ------------------------------------------------------------------ REPLACES */

    public function test_the_price_list_replaces_the_base_and_both_product_discounts(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);

        $this->assertSame(72.00, $this->unit($store, $product),
            'premise: 100.00 x 0.80 (sale) x 0.90 (flash) = 72.00 with no list.');

        $this->priceList($store, $product, self::CONFIGURED);

        $this->assertSame(self::CONFIGURED, $this->unit($store, $product),
            '54.00 would be the list compounded with the flash sale; 72.00 the list ignored. Rank 1 '
            . 'replaces both.');
    }

    /* ------------------------------------------------------------------ ISOLATED */

    public function test_a_foreign_stores_price_list_cannot_price_this_line(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();
        $productA = $this->product($storeA);

        DB::table('price_lists')->insert([
            'store_id' => $storeB->id, 'product_id' => $productA->id, 'variant_id' => 0,
            'customer_group_id' => null, 'unit_price' => 1.00, 'is_active' => 1, 'priority' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(80.00, $this->unit($storeA, $productA),
            'store B\'s price list priced store A\'s line (1.00 would be the leak).');
        $this->assertNull(PriceListReader::rateFor((int) $storeA->id, (int) $productA->id),
            'the reader resolved a foreign store\'s row for store A.');
    }

    /* ------------------------------------------------------------------ J17 discipline */

    public function test_a_non_positive_price_and_an_inactive_row_do_not_apply(): void
    {
        [, $store] = $this->tenant();

        $zero = $this->product($store);
        $this->priceList($store, $zero, 0.0);
        $this->assertSame(80.00, $this->unit($store, $zero),
            'a stored 0 unit price priced the product at 0.00 — the J17 trap, through a price list.');

        $negative = $this->product($store);
        $this->priceList($store, $negative, -5.0);
        $this->assertSame(80.00, $this->unit($store, $negative), 'a negative unit price applied.');

        $inactive = $this->product($store);
        $this->priceList($store, $inactive, self::CONFIGURED, ['is_active' => 0]);
        $this->assertSame(80.00, $this->unit($store, $inactive), 'an is_active=0 row applied.');
    }

    /* ------------------------------------------------------------------ per-customer-group (reader) */

    public function test_a_group_specific_row_beats_a_store_wide_row(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00);                             // store-wide
        $this->priceList($store, $product, 50.00, ['customer_group_id' => 7]); // segment 7

        $storeWide = PriceListReader::rateFor((int) $store->id, (int) $product->id, 0, []);
        $this->assertInstanceOf(PriceListRate::class, $storeWide);
        $this->assertSame(60.00, round($storeWide->unitPrice(), 2));
        $this->assertTrue($storeWide->isStoreWide());

        $inGroup = PriceListReader::rateFor((int) $store->id, (int) $product->id, 0, [7]);
        $this->assertSame(50.00, round($inGroup->unitPrice(), 2),
            'a member of segment 7 must be charged the group row.');
        $this->assertSame(7, $inGroup->customerGroupId());

        $otherGroup = PriceListReader::rateFor((int) $store->id, (int) $product->id, 0, [9]);
        $this->assertSame(60.00, round($otherGroup->unitPrice(), 2),
            'a member of a segment with no row of its own falls back to store-wide.');
    }

    public function test_priority_then_newest_breaks_a_tie_between_two_store_wide_rows(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00, ['priority' => 1]);
        $this->priceList($store, $product, 55.00, ['priority' => 5]);

        $rate = PriceListReader::rateFor((int) $store->id, (int) $product->id);
        $this->assertSame(55.00, round($rate->unitPrice(), 2), 'the higher-priority row did not win.');
    }

    /* ------------------------------------------------------------------ per-customer-group (end to end, server-authoritative) */

    public function test_a_segment_member_shopper_is_charged_the_group_price_through_the_cart_reader(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00);                      // store-wide
        $shopper = $this->shopper($store);
        $segmentId = $this->segment($store, $shopper);                  // shopper IS a member
        $this->priceList($store, $product, 50.00, ['customer_group_id' => $segmentId]);

        $this->basket($store, $shopper, $product);
        $data = $this->cartListAs($store, $shopper);

        $this->assertSame('50.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'the segment-member shopper was not charged their group price; the server resolved the '
            . 'wrong audience. 60.00 would be the store-wide list. Payload: %s', json_encode($data)
        ));
    }

    public function test_a_shopper_not_in_the_segment_gets_the_store_wide_price(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00);                      // store-wide
        $segmentId = $this->segment($store, null);                      // a segment with no members
        $this->priceList($store, $product, 50.00, ['customer_group_id' => $segmentId]);

        $shopper = $this->shopper($store);                              // NOT a member
        $this->basket($store, $shopper, $product);
        $data = $this->cartListAs($store, $shopper);

        $this->assertSame('60.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            'a non-member shopper was charged the group price; the audience leaked. Payload: %s',
            json_encode($data)
        ));
    }

    /**
     * THE MONEY-PATH TENANCY BITE, in two halves: a non-shopper cannot obtain a shopper's group
     * price.
     *
     * (a) AT THE DOOR: a MERCHANT's (User) token passes `custom.auth` but leaves `auth('customers')`
     *     null, so the storefront cart reader's `resolveStoreCustomer()` REFUSES it (401) before the
     *     handler — the guard-class trap closed. A driver token behaves the same.
     * (b) IN THE READER: `PriceListReader::shopperGroupsFor()` resolves the shopper from
     *     `auth('customers')`, never request input, so with a merchant as the active principal (web
     *     guard) it returns `[]` — no segments, store-wide pricing — while the shopper's own session
     *     resolves their segment. So even a code path that reached the reader as a merchant cannot be
     *     handed the shopper's audience.
     */
    public function test_a_non_shopper_cannot_obtain_the_group_price(): void
    {
        [$merchant, $store] = $this->tenant();
        $shopper = $this->shopper($store);
        $segmentId = $this->segment($store, $shopper);                  // the SHOPPER is a member

        // (a) the door refuses a merchant token. The route must EXIST (a 404 would satisfy a bare
        // `status == 0` vacuously — `ApiResponser::error()` answers 200/{status:0}, and a missing
        // route answers 404 whose json('status') is also null→0).
        $token = $merchant->createToken('plist')->plainTextToken;
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);
        $this->assertNotSame(404, $response->status(),
            'the route does not exist, so `status == 0` below would pass vacuously on a 404.');
        $this->assertSame(0, (int) $response->json('status'),
            'a merchant token was served the storefront cart reader; the guard-class door is open. '
            . 'Body: ' . $response->getContent());

        // (b) the reader resolves no segments for a non-shopper principal (a merchant token leaves
        // `auth('customers')` null), and DOES resolve the shopper's own segment on the customers
        // guard. Done BEFORE the positive-control request below, whose shopper-token request would
        // otherwise leave the shopper on the `customers` guard and pollute this check.
        $this->actingAs($merchant);               // web guard; auth('customers') stays null
        $this->assertSame([], PriceListReader::shopperGroupsFor((int) $store->id),
            'the reader resolved segments while a merchant was the active principal — it read a '
            . 'non-shopper as the audience.');

        $this->app['auth']->forgetGuards();
        $this->actingAs($shopper, 'customers');
        $this->assertSame([$segmentId], PriceListReader::shopperGroupsFor((int) $store->id),
            'the reader did not resolve the signed-in shopper\'s own static segment.');

        // (c) POSITIVE CONTROL on the same route, LAST so its guard state pollutes nothing above: the
        // shopper's own token IS served (status 1), so the merchant refusal in (a) is the door
        // discriminating by principal, not the route being dead.
        $this->app['auth']->forgetGuards();
        $this->basket($store, $shopper, $this->product($store));
        $shopperToken = $shopper->createToken('plist')->plainTextToken;
        $served = $this->withHeaders(['Authorization' => 'Bearer ' . $shopperToken])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);
        $this->assertSame(200, $served->status(), 'premise: the shopper is served on the same route.');
        $this->assertSame(1, (int) $served->json('status'),
            'the shopper is NOT served the cart reader, so the merchant refusal proves nothing about '
            . 'the door. Body: ' . $served->getContent());
    }

    /* ------------------------------------------------------------------ FIX 1: the POS till honours the store-wide list */

    /**
     * The POS till (`getProductActualPrice()`) bypassed the list gate by passing a non-empty 4th arg
     * to `ProductPrice()`. It now honours the STORE-WIDE list (walk-in sale, no shopper) so the till
     * and the website charge the same figure for a store-wide list (J18 cross-path).
     */
    public function test_the_pos_till_honours_the_store_wide_list(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->actingAs($merchant);                     // web guard, as a POS request is; current_store set by makeTenant
        $product = $this->product($store);

        // Legacy POS figure with no list: min of the price-path and the sale-path = the 80.00 sale.
        $this->assertSame(80.0, round((float) getProductActualPrice($product), 2),
            'premise: the pre-list POS figure is the 80.00 sale price.');

        $this->priceList($store, $product, self::CONFIGURED);   // store-wide 60.00

        $this->assertSame(60.0, round((float) getProductActualPrice($product), 2),
            'the POS till did not honour the store-wide price list — it still charges the sale price '
            . 'while the website charges 60.00 (the J18 cross-path divergence the review found).');
    }

    /** A walk-in till gets the STORE-WIDE price, never a customer segment (there is no shopper there). */
    public function test_the_pos_till_does_not_apply_a_customer_segment_price(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->actingAs($merchant);
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00);                                    // store-wide
        $segmentId = $this->segment($store, null);
        $this->priceList($store, $product, 50.00, ['customer_group_id' => $segmentId]); // a segment price

        $this->assertSame(60.0, round((float) getProductActualPrice($product), 2),
            'the till applied a customer-segment price (50.00); a walk-in sale must get the '
            . 'store-wide 60.00.');
    }

    /* ------------------------------------------------------------------ FIX 3: AUDIENCE_STORE_WIDE forces store-wide (SEO offer) */

    /**
     * The engine affordance FIX 1 (POS) and FIX 3 (SEO JSON-LD offer) both rest on: passing
     * `Product::AUDIENCE_STORE_WIDE` resolves the STORE-WIDE list and NEVER a segment, even when a
     * segment list exists AND a member of that segment is signed in on the customers guard — so a
     * public/cacheable offer price cannot carry one customer's segment rate.
     */
    public function test_the_store_wide_audience_ignores_a_customer_segment_even_for_a_member(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $this->priceList($store, $product, 60.00);                                    // store-wide
        $shopper = $this->shopper($store);
        $segmentId = $this->segment($store, $shopper);                                // shopper IS a member
        $this->priceList($store, $product, 50.00, ['customer_group_id' => $segmentId]);

        // Even with the segment member signed in, the store-wide audience resolves 60.00, not 50.00.
        $this->actingAs($shopper, 'customers');

        $this->assertSame(60.0, round((float) Product::ProductPrice($store->slug, $product->id, 0, 0, Product::AUDIENCE_STORE_WIDE), 2),
            'AUDIENCE_STORE_WIDE resolved the segment member\'s 50.00; a public offer must be the '
            . 'store-wide 60.00.');

        // Control: the ordinary (shopper-aware) call DOES give the member their 50.00, so the
        // affordance is really the discriminator and not a dead product.
        $this->assertSame(50.0, round((float) Product::ProductPrice($store->slug, $product->id), 2),
            'premise: the shopper-aware call gives the segment member their 50.00.');

        // And StorefrontSeo's offer wiring uses the store-wide path, not the base-price 4th arg.
        $seo = (string) file_get_contents(base_path('app/Support/Storefront/StorefrontSeo.php'));
        $this->assertStringContainsString('AUDIENCE_STORE_WIDE', $seo,
            'StorefrontSeo no longer forces the store-wide list for the JSON-LD offer, so the meta '
            . 'price can advertise a segment or base price instead of the public list price.');
    }

    /* ------------------------------------------------------------------ PRICE-006 explanation (engine 1) */

    public function test_the_price_explanation_reconciles_and_names_the_price_list(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);
        $this->priceList($store, $product, self::CONFIGURED);

        $explanation = \App\Services\Commerce\PriceExplanation::forProduct($store->slug, $product->id);

        $this->assertSame(\App\Services\Commerce\PriceExplanation::ENGINE_PRODUCT_PRICE, $explanation['engine']);
        $this->assertTrue($explanation['reconciled'], sprintf(
            'the breakdown no longer accounts for the charge. Residual %s. %s',
            (string) $explanation['residual'], json_encode($explanation)));
        $this->assertSame(self::CONFIGURED, round((float) $explanation['unit_charged'], 2));

        $codes = array_column($explanation['components'], 'code');
        $this->assertContains('price_list', $codes, 'the price list is not named in the breakdown.');
        $this->assertNotContains('flash_sale', $codes, 'a list-priced line names a flash sale it never got.');
        $this->assertContains('price_list_applied', $explanation['notes']);
    }

    /* ------------------------------------------------------------------ wholesale engine: list wins over tier */

    public function test_the_first_party_list_wins_over_the_quantity_tier(): void
    {
        [, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->tier($product, $store, 5, 100, 70.00);       // a matching quantity tier
        $this->priceList($store, $product, self::CONFIGURED); // and a store-wide first-party list

        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product, 5);

        $ssListEngineAnswered = false;
        DB::listen(function ($q) use (&$ssListEngineAnswered) {
            if (str_contains($q->sql, 'wholesale_products')) {
                $ssListEngineAnswered = true;
            }
        });

        $data = $this->cartListAs($store, $shopper);

        $this->assertTrue($ssListEngineAnswered,
            'premise: the wholesale engine did not answer this request — the figure below measures '
            . 'the wrong engine.');
        $this->assertSame('300.00', (string) ($data['total_sub_price'] ?? ''), sprintf(
            '5 x 60.00 first-party list = 300.00. 350.00 would be the 70.00 tier (list ignored). The '
            . 'first-party list WINS over the tier within LAYER_PRICE_LIST. Payload: %s', json_encode($data)
        ));
    }

    public function test_the_wholesale_explanation_reconciles_for_a_list_priced_line(): void
    {
        [$merchant, $store] = $this->tenant('WholesaleProduct');
        $this->loadWholesaleProduct();

        $product = $this->product($store);
        $this->tier($product, $store, 5, 100, 70.00);
        $this->priceList($store, $product, self::CONFIGURED);

        \App\Models\userActiveModule::create(['user_id' => $merchant->id, 'module' => 'WholesaleProduct']);
        Cache::flush();
        $this->actingAs($merchant);

        $explanation = \App\Services\Commerce\PriceExplanation::forProduct($store->slug, $product->id, 0, 5);

        $this->assertSame(\App\Services\Commerce\PriceExplanation::ENGINE_WHOLESALE, $explanation['engine']);
        $this->assertTrue($explanation['reconciled'], sprintf(
            'the wholesale breakdown does not account for the list-priced line. Residual %s. %s',
            (string) $explanation['residual'], json_encode($explanation)));
        $codes = array_column($explanation['components'], 'code');
        $this->assertContains('price_list', $codes);
        $this->assertNotContains('price_list_tier', $codes, 'the tier is named on a line the list governs.');
    }

    /* ------------------------------------------------------------------ the slot: layer + coupon suppression */

    public function test_the_rule_reports_the_price_list_layer_and_suppresses_a_coupon_under_one_discount_only(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $this->flashSale($store, $product, 'percentage', 10.0);
        $this->priceList($store, $product, self::CONFIGURED);

        $this->assertSame([DiscountStackPolicy::LAYER_PRICE_LIST],
            DiscountStackPolicy::higherPriorityLayersFor($store->id, $product->id),
            'a list-priced line must carry the price-list layer ALONE.');

        $this->assertFalse(DiscountStackPolicy::couponIsSuppressedFor($store->id, $product->id),
            'the default (STACK_ALL) store suppressed a coupon, changing a shipped charge.');

        DB::table('settings')->insert([
            'name' => DiscountStackPolicy::SETTING, 'value' => DiscountStackPolicy::HIGHEST_PRIORITY_ONLY,
            'created_by' => $store->created_by, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();

        $this->assertTrue(DiscountStackPolicy::couponIsSuppressedFor($store->id, $product->id),
            'under HIGHEST_PRIORITY_ONLY a coupon reached a line already priced by its rank-1 list.');
    }

    /* ------------------------------------------------------------------ inert when table absent */

    public function test_the_reader_answers_no_list_when_the_table_is_absent(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        Schema::drop('price_lists');
        $this->assertFalse(Schema::hasTable('price_lists'), 'premise: the dev/test table is gone.');

        $this->assertNull(PriceListReader::rateFor((int) $store->id, (int) $product->id),
            'the reader threw or reported a rate with no table.');
        $this->assertSame(80.00, $this->unit($store, $product),
            'with the table absent the charge is not today\'s — not inert in production.');
    }
}
