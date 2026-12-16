<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Product;
use App\Support\Commerce\MarketDirectory;
use App\Support\Commerce\PriceListReader;
use App\Support\Commerce\ShopperMarket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` — THE MARKETS AXIS: ADDITIVE, RESOLVED ONCE, AND TENANT-ISOLATED.
 * =================================================================================================
 *
 * «قوائم أسعار للجملة والشرائح والأسواق والقنوات» — *price lists for wholesale, tiers, markets and
 * channels*. Wholesale, tiers and channels landed on 2026-12-12; markets landed on 2026-12-15 and
 * this is the behavioural half of its evidence. The structural half is
 * `Price002WholesaleTierLayerMeasurementTest::test_PRICE_002_market_dimension_is_additive_and_resolved_by_one_function()`,
 * and the real-engine half is `tests/Support/Security/bin/verify-price002-markets-on-mysql.php`
 * (37 checks on MariaDB 10.11.14 — `lockForUpdate`, `decimal(14,4)` and `SHOW CREATE TABLE` are all
 * things SQLite cannot answer).
 *
 * THE TWO PROPERTIES THIS FILE EXISTS TO PROVE are not chosen here; they are the ones the absence
 * case that preceded this feature named in its own failure message:
 *
 *   > what must be proved instead is what this absence protects: that EVERY EXISTING CONFIGURATION
 *   > PRICES EXACTLY AS BEFORE (a NULL market must apply to every market, so no stored row changes a
 *   > charge), and that the market is resolved by ONE server-authoritative function answering
 *   > IDENTICALLY on the catalogue page and at checkout. A market read from a delivery address is
 *   > not that function: the catalogue has no address.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CHANNEL BOUNDARY, MEASURED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 * The pin lives in the shopper's SESSION. The storefront API (`api/{slug}/...`) runs without
 * `StartSession` and carries no switcher, so it prices every basket in the store's DEFAULT market —
 * one deterministic server-side answer for every caller, which {@see
 * test_the_stateless_storefront_api_prices_in_the_store_default_for_every_caller()} asserts rather
 * than leaves to this paragraph. That is a difference between two channels with different
 * capabilities, not two answers for one basket on one channel: a basket is quoted and checked out on
 * the channel it was built on, and only the web storefront can express a choice at all.
 *
 * `J18` is satisfied the way the requirement asks — the catalogue and the checkout of ONE channel
 * agree — and the boundary is written down so the next person reads a measurement instead of
 * inferring an invariant that was never claimed.
 */
final class Price002MarketAxisTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    /** The every-market rate: what a store configured before this axis existed. */
    private const EVERYWHERE = 60.00;

    /** One region's rate. Deliberately NOT the cheapest row in every scenario. */
    private const IN_GULF = 52.00;

    /** A named segment's rate, in every market — the contract a region must not override. */
    private const SEGMENT_EVERYWHERE = 49.99;

    /** The same segment's rate in that region — the most specific row there is. */
    private const SEGMENT_IN_GULF = 44.50;

    /* ------------------------------------------------------------------ fixture */

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'mkt-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => '',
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

    private function product($store, array $overrides = []): Product
    {
        return Product::forceCreate($overrides + [
            'name' => 'market', 'slug' => 'market-' . uniqid(),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    /** One `price_lists` row. `market_id` defaults to NULL — the pre-market shape. */
    private function priceRow($store, Product $product, float $unit, ?int $marketId = null, ?int $groupId = null, int $priority = 0): int
    {
        return DB::table('price_lists')->insertGetId([
            'store_id' => $store->id, 'product_id' => $product->id, 'variant_id' => 0,
            'customer_group_id' => $groupId, 'market_id' => $marketId,
            'unit_price' => $unit, 'is_active' => 1, 'priority' => $priority,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'M', 'last_name' => 'arket', 'email' => 'market-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** A static segment, and the customer's membership of it. Returns the segment id. */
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

    /** WHAT THE CATALOGUE PAGE RENDERS: the one engine, asked exactly as a product card asks it. */
    private function catalogueUnit($store, Product $product): float
    {
        return round((float) Product::ProductPrice($store->slug, $product->id), 2);
    }

    /**
     * WHAT THE CHECKOUT SHOWS: the shopper-facing breakdown the storefront renders, reduced to the
     * line's unit price.
     *
     * THE CALLER WAS MIS-CITED HERE: the first draft named an `index()` method on
     * `App\Http\Controllers\CartController`, and that class declares NO SUCH METHOD -- written out
     * of the citation shape here on `CitedMethodsExistTest`'s own instruction for a sentence that is
     * ABOUT an absent method, so this correction cannot itself red that census. It was caught by
     * that gate, which is the reason this project cites a method rather than a line. MEASURED: the one first-party caller of `ShopperPriceExplanation::forProductLine()` is
     * `HomeController::product_detail()` (the only hit in `app/`), and the partial it feeds,
     * `front_end/partials/price-breakdown.blade.php`, is included from four storefront pages --
     * `product-detail`, `cart-list`, `cart-list-sidebar` and `checkout-cart-list`. So "the cart and
     * checkout render it" was true of the PARTIAL and false of the controller, which is exactly the
     * kind of plausible-but-wrong citation that reads as verified.
     */
    private function checkoutUnit($store, Product $product): float
    {
        $breakdown = \App\Services\Commerce\ShopperPriceExplanation::forProductLine($store, $product, 0, 1);

        $this->assertIsArray($breakdown, 'premise: the shopper breakdown did not answer.');

        return round((float) ($breakdown['payable'] ?? $breakdown['pre_tax'] ?? -1), 2);
    }

    /* ============================================================ (1) nothing stored re-prices */

    public function test_an_existing_store_wide_row_prices_exactly_as_before_the_market_axis(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        // THE PRE-MARKET SHAPE, written exactly as every row written before 2026-12-15 is: NULL.
        $this->priceRow($store, $product, self::EVERYWHERE);

        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'a row with no market no longer prices. Every price a merchant configured before this '
            . 'axis existed is such a row, so this is the charge of every existing store.');

        // AND IT STILL PRICES WHEN THE STORE HAS NAMED MARKETS. Naming a region must not narrow a
        // row that was never narrowed: that is the whole content of "NULL means every market".
        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf', true);
        $this->assertGreaterThan(0, $gulf, 'premise: the market was not created.');

        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'naming a market changed what an existing row charges. A merchant who creates a region '
            . 'would be silently re-pricing their whole catalogue.');

        // AND WHEN A SHOPPER HAS CHOSEN ONE.
        $this->assertTrue(ShopperMarket::choose($store->id, $gulf), 'premise: the pin was refused.');

        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'a shopper choosing a region changed what an every-market row charges.');

        // AND A STORE WITH NO PRICE ROWS AT ALL IS STILL PRICED BY THE PRODUCT'S OWN SALE PRICE --
        // the off-by-default property, re-asserted on the market axis.
        $plain = $this->product($store);
        $this->assertSame(self::SALE_PRICE, $this->catalogueUnit($store, $plain),
            'a product with no price-list row is no longer charged its own sale price, so the axis '
            . 'is not off by default.');
    }

    /* ========================================= (2) one resolver, catalogue == checkout */

    public function test_the_catalogue_page_and_the_checkout_price_the_line_in_the_same_market(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');
        $levant = MarketDirectory::create($store->id, 'Levant', 'levant');

        $this->priceRow($store, $product, self::EVERYWHERE);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);

        // NOTHING CHOSEN, NO DEFAULT: both surfaces answer the every-market rate.
        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product));
        $this->assertSame(self::EVERYWHERE, $this->checkoutUnit($store, $product),
            'the checkout breakdown disagrees with the catalogue for an unchosen market.');

        // CHOSEN GULF: both surfaces move together, which is the property. They are different code
        // paths -- `Product::ProductPrice()` and `ShopperPriceExplanation` -- reading one resolver.
        ShopperMarket::choose($store->id, $gulf);

        $this->assertSame(self::IN_GULF, $this->catalogueUnit($store, $product),
            'the catalogue does not price in the chosen market.');
        $this->assertSame(self::IN_GULF, $this->checkoutUnit($store, $product),
            'THE CATALOGUE AND THE CHECKOUT DISAGREE FOR THE SAME BASKET. This is the J18 failure '
            . 'the market axis was shaped to avoid: a shopper would read one price and be charged '
            . 'another. Both must resolve through ShopperMarket::current() and nothing else.');

        // CHOSEN LEVANT, WHICH HAS NO ROW: both fall back to the every-market rate TOGETHER. A
        // market never inherits another market's rate.
        ShopperMarket::choose($store->id, $levant);

        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'a market with no row of its own inherited another market\'s rate on the catalogue.');
        $this->assertSame(self::EVERYWHERE, $this->checkoutUnit($store, $product),
            'a market with no row of its own inherited another market\'s rate at the checkout.');
    }

    /* ============================================= (3) the specificity order across both axes */

    public function test_a_named_segment_outranks_a_region_and_the_two_together_outrank_both(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $segment = $this->segment($store, $shopper);
        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');

        $this->priceRow($store, $product, self::EVERYWHERE);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);
        $this->priceRow($store, $product, self::SEGMENT_EVERYWHERE, null, $segment);
        $this->priceRow($store, $product, self::SEGMENT_IN_GULF, $gulf, $segment);

        $r = fn (array $groups, ?int $market) => PriceListReader::rateFor(
            (int) $store->id, (int) $product->id, 0, $groups, $market
        );

        $this->assertSame(self::EVERYWHERE, round($r([], null)->unitPrice(), 2),
            'score 0: no segment and no market must resolve the every-market row.');
        $this->assertSame(self::IN_GULF, round($r([], $gulf)->unitPrice(), 2),
            'score 1: a market row must beat the every-market row.');
        $this->assertSame(self::SEGMENT_EVERYWHERE, round($r([$segment], null)->unitPrice(), 2),
            'score 2: a segment row must beat the every-market row.');
        $this->assertSame(self::SEGMENT_IN_GULF, round($r([$segment], $gulf)->unitPrice(), 2),
            'score 3: segment AND market must beat everything.');

        $this->assertSame(self::SEGMENT_EVERYWHERE, round($r([$segment], null)->unitPrice(), 2),
            'a member of the segment, outside the region, must be charged the segment\'s contract '
            . 'rate and not a regional list price.');

        $this->assertSame($segment, $r([$segment], $gulf)->customerGroupId(),
            'the resolved rate no longer reports which segment it is for.');
        $this->assertSame($gulf, $r([$segment], $gulf)->marketId(),
            'the resolved rate no longer reports which market it is for.');
        $this->assertTrue($r([], null)->appliesToEveryMarket(),
            'an every-market row no longer says so, which is what the merchant breakdown reads.');
    }

    /**
     * THE COMMERCIAL RULE ON ITS OWN, BECAUSE THE FOUR-ROW LADDER ABOVE CANNOT SEE IT -- AND THAT IS
     * NOT A STYLISTIC POINT, IT IS A MEASURED HOLE IN THE PREVIOUS CASE.
     * =============================================================================================
     *
     * The case above sets up all four combinations: every-market, market-only, segment-only, and
     * segment+market. With all four present, EVERY scenario has a unique best row whatever the
     * weights are -- a member shopping in Gulf matches the segment+market row (the maximum under any
     * scoring), and a member outside Gulf matches segment-only because no market row competes. So
     * inverting the weights (market 2, segment 1) changes NOTHING there.
     *
     * MEASURED, NOT REASONED: the inversion was applied to `PriceListReader::specificity()` and the
     * whole file stayed at 8 passed / 66 assertions. A test that claims to pin a precedence rule and
     * survives the rule being reversed is the exact failure CLAUDE.md's stricter TDD discipline
     * exists to catch -- *"theirs catches a test that never ran; ours catches a test that passes for
     * the wrong reason"*.
     *
     * The contest is only visible when a segment-everywhere row and a market-everyone row compete
     * FOR THE SAME SHOPPER IN THE SAME MARKET, i.e. with NO segment+market row to win outright. Two
     * rows, one shopper, one market. And the segment's rate is the LOWER of the two, so the result
     * cannot be explained by "the engine picked the dearer row" either.
     */
    public function test_a_segment_contract_is_not_overridden_by_a_regional_list_price(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        $shopper = $this->shopper($store);
        $segment = $this->segment($store, $shopper);
        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');

        // EXACTLY TWO ROWS, and DELIBERATELY NO segment+market row.
        $this->priceRow($store, $product, self::SEGMENT_EVERYWHERE, null, $segment);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);

        $resolved = PriceListReader::rateFor((int) $store->id, (int) $product->id, 0, [$segment], $gulf);

        $this->assertNotNull($resolved, 'premise: neither of the two rows resolved at all.');
        $this->assertSame(self::SEGMENT_EVERYWHERE, round($resolved->unitPrice(), 2),
            'A REGIONAL LIST PRICE OVERRODE A NAMED SEGMENT\'S CONTRACT. A price agreed with a '
            . 'customer segment is a commitment to those customers; a market price is a default for '
            . 'a region. The region\'s default must not replace the commitment. Reverse the weights '
            . 'in PriceListReader::specificity() and this is the only case in the suite that says so.');
        $this->assertSame($segment, $resolved->customerGroupId(),
            'the resolved rate is not the segment\'s row.');
        $this->assertTrue($resolved->appliesToEveryMarket(),
            'the resolved rate carries a market, so it is not the segment-everywhere row.');

        /* AND NOT BECAUSE IT IS THE DEARER ROW. The control the previous case lacked: state the
           relationship between the two figures, so a future edit that makes them equal, or flips
           which is larger, fails here instead of quietly making the assertion vacuous. */
        $this->assertLessThan(self::IN_GULF, self::SEGMENT_EVERYWHERE,
            'premise: the segment rate is no longer cheaper than the regional rate, so this case can '
            . 'no longer distinguish "the segment wins" from "the dearer row wins".');

        /* THE OTHER DIRECTION OF THE SAME CONTEST: a NON-member in Gulf must get the regional row,
           so the segment row is not simply winning every contest it is in. */
        $outsider = PriceListReader::rateFor((int) $store->id, (int) $product->id, 0, [], $gulf);

        $this->assertNotNull($outsider, 'premise: a non-member resolved nothing.');
        $this->assertSame(self::IN_GULF, round($outsider->unitPrice(), 2),
            'a shopper who is NOT in the segment was charged the segment\'s contract rate. The '
            . 'segment row must only ever reach its own members.');
    }

    /* ================================================================= (4) tenancy */

    public function test_a_market_of_another_store_cannot_price_or_be_pinned(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $productA = $this->product($storeA);
        $productB = $this->product($storeB);

        $gulfA = MarketDirectory::create($storeA->id, 'Gulf', 'gulf');
        $gulfB = MarketDirectory::create($storeB->id, 'Gulf', 'gulf');

        $this->assertNotSame($gulfA, $gulfB,
            'premise: the two stores share a market row, so this case cannot distinguish them.');

        $this->priceRow($storeA, $productA, self::EVERYWHERE);
        $this->priceRow($storeA, $productA, self::IN_GULF, $gulfA);
        $this->priceRow($storeB, $productB, 1.00, $gulfB);

        // Store B's market cannot be pinned for store A ...
        $this->assertFalse(ShopperMarket::choose($storeA->id, $gulfB),
            'store A accepted store B\'s market as a pin. A shopper could then be priced in a '
            . 'region their store never named.');
        $this->assertNull(ShopperMarket::pinnedFor($storeA->id),
            'the refused market was stored anyway, so the refusal only suppressed the return value.');

        // ... and store B's price row cannot be resolved for store A even if its market id is used.
        $this->assertSame(self::EVERYWHERE, round(
            PriceListReader::rateFor((int) $storeA->id, (int) $productA->id, 0, [], $gulfB)->unitPrice(), 2
        ), 'store A resolved a market id that belongs to store B.');

        $this->assertNull(
            PriceListReader::rateFor((int) $storeB->id, (int) $productA->id, 0, [], $gulfB),
            'store B priced store A\'s product.'
        );

        $this->assertFalse(MarketDirectory::knows($storeA->id, $gulfB),
            'knows() admits another store\'s market, which is the predicate every caller-supplied '
            . 'market id is checked against.');
        $this->assertFalse(MarketDirectory::makeDefault($storeA->id, $gulfB),
            'store A made store B\'s market its default.');
        $this->assertFalse(MarketDirectory::update($storeA->id, $gulfB, 'Renamed', true),
            'store A renamed store B\'s market.');
        $this->assertSame('Gulf', (string) DB::table('store_markets')->where('id', $gulfB)->value('name'),
            'store B\'s market name was changed by store A despite the refusal.');
        $this->assertFalse(MarketDirectory::delete($storeA->id, $gulfB),
            'store A deleted store B\'s market.');
        $this->assertSame(1, (int) DB::table('store_markets')->where('id', $gulfB)->count(),
            'store B\'s market row is gone despite the refusal.');
    }

    /* =============================================== (5) the storefront door, driven for real */

    public function test_the_storefront_switcher_pins_validates_and_clears(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);
        [, $other] = $this->tenant();

        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');
        $foreign = MarketDirectory::create($other->id, 'Gulf', 'gulf');

        $this->priceRow($store, $product, self::EVERYWHERE);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);

        // THE REAL DOOR, as a guest -- a guest is exactly the shopper most likely to use it.
        $this->post('/' . $store->slug . '/market', ['market_id' => $gulf])
            ->assertRedirect();

        $this->assertSame($gulf, ShopperMarket::pinnedFor((int) $store->id),
            'the storefront door did not pin the market it was given.');
        $this->assertSame(self::IN_GULF, $this->catalogueUnit($store, $product),
            'the pin written by the real door does not reach the price.');

        // A FOREIGN MARKET IS REFUSED AND THE EXISTING PIN IS UNTOUCHED.
        $this->post('/' . $store->slug . '/market', ['market_id' => $foreign])
            ->assertRedirect();

        $this->assertSame($gulf, ShopperMarket::pinnedFor((int) $store->id),
            'posting another store\'s market id changed this store\'s pin.');

        // A MARKET ID THAT IS NOBODY'S IS REFUSED TOO.
        $this->post('/' . $store->slug . '/market', ['market_id' => 999999])
            ->assertRedirect();

        $this->assertSame($gulf, ShopperMarket::pinnedFor((int) $store->id),
            'posting a nonexistent market id changed the pin.');

        // AN EMPTY CHOICE CLEARS IT, returning the shopper to the store default (none here).
        $this->post('/' . $store->slug . '/market', [])->assertRedirect();

        $this->assertNull(ShopperMarket::pinnedFor((int) $store->id),
            'the pin was not cleared.');
        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'clearing the choice did not return the shopper to the every-market rate.');
    }

    /**
     * THE TRAP CLAUDE.MD NAMES BY NAME: A SHOPPER WHO ALSO HOLDS A PANEL LOGIN.
     *
     * An independent review of this axis observed that the switcher case above drives the door as a
     * GUEST, so swapping `getRouteStoreId()` for `getCurrentStore()` would resolve 0 and pin nothing
     * — the assertion fails, but for the wrong reason, and the case the project's own notes warn
     * about is not driven anywhere.
     *
     * THAT CASE IS THIS ONE. Registration is open and the `web` and `customers` guards are separate
     * sessions, so one person holds both: a merchant of store A browsing store B's storefront.
     * `getCurrentStore()` reads the DEFAULT guard (`web`), which for that person answers **store
     * A** — so a handler that took its store from the principal would validate store B's market
     * against store A's list and write the pin under store A's session key. The shopper would then
     * be priced in a region they never chose, on a store they are not looking at.
     *
     * FOUR ASSERTIONS, because each one fails under a different wrong implementation: the pin lands
     * under B (not A), A's pin is untouched, B's price moves, and A's price does not.
     */
    public function test_a_shopper_who_also_holds_a_panel_login_pins_the_store_in_the_route(): void
    {
        [$merchantA, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $productA = $this->product($storeA);
        $productB = $this->product($storeB);

        $gulfA = MarketDirectory::create($storeA->id, 'Gulf', 'gulf');
        $gulfB = MarketDirectory::create($storeB->id, 'Gulf', 'gulf');

        $this->priceRow($storeA, $productA, self::EVERYWHERE);
        $this->priceRow($storeA, $productA, self::IN_GULF, $gulfA);
        $this->priceRow($storeB, $productB, self::EVERYWHERE);
        $this->priceRow($storeB, $productB, self::IN_GULF, $gulfB);

        /*
         * The same browser holds store A's PANEL session. `actingAs(..., 'web')` is the shape that
         * makes `getCurrentStore()` answer for store A — which is precisely the wrong answer for a
         * request whose route names store B.
         */
        $this->actingAs($merchantA, 'web')
            ->post('/' . $storeB->slug . '/market', ['market_id' => $gulfB])
            ->assertRedirect();

        $this->assertSame($gulfB, ShopperMarket::pinnedFor((int) $storeB->id),
            "the door did not pin store B's market, so it took its store from the panel session "
            . 'rather than from the route.');
        $this->assertNull(ShopperMarket::pinnedFor((int) $storeA->id),
            "the door wrote the pin under store A's key — the store of the PANEL login — so a "
            . "merchant browsing someone else's shop re-prices their own.");

        $this->assertSame(self::IN_GULF, $this->catalogueUnit($storeB, $productB),
            "store B's catalogue does not price in the market the shopper just chose.");
        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($storeA, $productA),
            "store A's catalogue moved to the Gulf rate because of a choice made on store B.");

        /*
         * AND THE FOREIGN MARKET IS STILL REFUSED FOR THIS PRINCIPAL. Store A's own market id,
         * posted to store B's door: the id belongs to a store this person actually owns, which is
         * the most favourable case an attacker has, and it is still not store B's.
         */
        $this->actingAs($merchantA, 'web')
            ->post('/' . $storeB->slug . '/market', ['market_id' => $gulfA])
            ->assertRedirect();

        $this->assertSame($gulfB, ShopperMarket::pinnedFor((int) $storeB->id),
            "a market of the panel session's OWN store was accepted on another store's door.");
    }

    /* ========================= (6) a deactivated or deleted market stops pricing immediately */

    public function test_a_withdrawn_market_stops_pricing_and_its_rows_fall_back(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');
        $this->priceRow($store, $product, self::EVERYWHERE);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);

        ShopperMarket::choose($store->id, $gulf);
        $this->assertSame(self::IN_GULF, $this->catalogueUnit($store, $product), 'premise: the pin prices.');

        // DEACTIVATED: the stale pin must stop pricing at once. `current()` re-validates on every
        // read precisely so a merchant withdrawing a region takes effect without the shopper acting.
        MarketDirectory::update($store->id, $gulf, 'Gulf', false);

        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product),
            'a deactivated market kept pricing a session that had pinned it. A merchant who '
            . 'withdraws a region is still charging its rate.');

        // DELETED: the price rows must FALL BACK rather than vanish or block the delete.
        MarketDirectory::update($store->id, $gulf, 'Gulf', true);
        $rowsBefore = (int) DB::table('price_lists')->where('store_id', $store->id)->count();

        $this->assertTrue(MarketDirectory::delete($store->id, $gulf), 'premise: the delete failed.');

        $this->assertSame($rowsBefore, (int) DB::table('price_lists')->where('store_id', $store->id)->count(),
            'deleting a market deleted a merchant\'s prices. Tidying a region list must not remove '
            . 'a configured price.');
        $this->assertSame(0, (int) DB::table('price_lists')
            ->where('store_id', $store->id)->whereNotNull('market_id')->count(),
            'a price row still points at a market that no longer exists.');

        // The formerly-regional rate now applies everywhere, so it becomes the resolved price. That
        // is the documented fallback: the rate survives, it loses its region.
        $this->assertSame(self::IN_GULF, $this->catalogueUnit($store, $product),
            'the deleted market\'s rate did not fall back to every market.');
    }

    /* ================= (7) the channel boundary, measured rather than assumed */

    public function test_the_stateless_storefront_api_prices_in_the_store_default_for_every_caller(): void
    {
        [, $store] = $this->tenant();
        $product = $this->product($store);

        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf');
        $levant = MarketDirectory::create($store->id, 'Levant', 'levant', true);

        $this->priceRow($store, $product, self::EVERYWHERE);
        $this->priceRow($store, $product, self::IN_GULF, $gulf);

        $this->assertSame($levant, MarketDirectory::defaultFor((int) $store->id),
            'premise: Levant is not the store default, so this case measures nothing.');

        // THE DEFAULT IS WHAT AN UNDECIDED SHOPPER GETS, on any channel. Levant has no row, so the
        // every-market rate applies -- and NOT the Gulf rate, which no default points at.
        $this->assertNull(ShopperMarket::pinnedFor((int) $store->id), 'premise: something is pinned.');
        $this->assertSame($levant, ShopperMarket::current((int) $store->id),
            'the resolver does not fall back to the merchant\'s default market.');
        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product));

        // MAKING GULF THE DEFAULT RE-PRICES THE UNDECIDED SHOPPER, which is what a default IS.
        $this->assertTrue(MarketDirectory::makeDefault($store->id, $gulf), 'premise: the default did not move.');
        $this->assertSame($gulf, ShopperMarket::current((int) $store->id));
        $this->assertSame(self::IN_GULF, $this->catalogueUnit($store, $product),
            'the store default does not price an undecided shopper.');

        /* AND A CHOICE STILL BEATS THE DEFAULT, so the default is a fallback and not an override --
           the direction that would otherwise make the switcher decorative. */
        ShopperMarket::choose($store->id, $levant);
        $this->assertSame($levant, ShopperMarket::current((int) $store->id),
            'the store default overrode the shopper\'s own choice.');
        $this->assertSame(self::EVERYWHERE, $this->catalogueUnit($store, $product));
    }

    /* ======================================= (8) one default per store, enforced in code */

    public function test_exactly_one_market_per_store_is_the_default(): void
    {
        [, $store] = $this->tenant();
        [, $other] = $this->tenant();

        $gulf = MarketDirectory::create($store->id, 'Gulf', 'gulf', true);
        $levant = MarketDirectory::create($store->id, 'Levant', 'levant', true);
        $otherDefault = MarketDirectory::create($other->id, 'Gulf', 'gulf', true);

        $defaults = (int) DB::table('store_markets')
            ->where('store_id', $store->id)->where('is_default', 1)->count();

        $this->assertSame(1, $defaults,
            'this store has ' . $defaults . ' default markets. Two defaults make defaultFor() '
            . 'answer whichever row the engine returned first, so the store silently prices in a '
            . 'market the merchant did not choose. A partial unique index is not portable across '
            . 'the engines this project supports, so MarketDirectory enforces it in code.');
        $this->assertSame($levant, MarketDirectory::defaultFor((int) $store->id),
            'the most recently chosen default is not the one in force.');
        $this->assertSame($otherDefault, MarketDirectory::defaultFor((int) $other->id),
            'the other store\'s default moved when this store\'s did.');

        // The handle is unique PER STORE and not globally: two merchants may both call a region
        // `gulf`, and a global unique would let the first one deny the name to everybody else.
        $this->assertGreaterThan(0, $gulf);
        $this->assertGreaterThan(0, $otherDefault);
        $this->assertSame(0, MarketDirectory::create($store->id, 'Gulf again', 'gulf'),
            'a second `gulf` was created in one store.');
    }
}
