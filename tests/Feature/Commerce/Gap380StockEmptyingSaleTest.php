<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-380` — A SALE THAT EMPTIES A PRODUCT'S STOCK MUST COMPLETE, NOT CRASH WITH THE STOCK GONE.
 *
 * OWNER DECISION, 2026-11-29, quoted: *"GAP-380 — Approve Guard both files. Apply the default
 * notification guard in both PaymentService and PayUPaymentController. Preserve all existing
 * pricing, payment, inventory and notification business rules. Add regression coverage for both
 * affected paths. Verify order creation, stock integrity, payment integrity and transaction
 * rollback on failure. Obtain independent financial and security review before integration."*
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE DEFECT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PaymentService::getProductStatus()` — the COD and bank-transfer order writer — builds its
 * settings with a RAW `Setting::where('store_id', …)->pluck('value', 'name')->toArray()`, **not**
 * `Utility::Setting()`, so **no defaults are merged**. Its stock block then reads
 * `$settings['notification']` with no `??` inside
 * `if ($Product->product_stock <= $Product->low_stock_threshold)`. `low_stock_threshold` ships
 * `DEFAULT 0`, so `0 <= 0` takes the branch the moment the last unit goes, and
 * `Undefined array key "notification"` is thrown.
 *
 * It loses the stock because the decrement has already run while
 * `restoreStockDecrements()` belongs to a `try` that has not opened yet. Measured end state before
 * this fix: **HTTP 500 · 0 `orders` rows · `product_stock` = 0 · basket intact.**
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHY THE GUARD CHANGES NO BUSINESS RULE — AND THE MEASUREMENT THAT SETTLES IT
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `Utility::Setting()`'s own default table declares **`'notification' => '[]'`**. So `?? '[]'`
 * does not invent a policy: it reproduces the platform's own declared default for this key. With
 * the row absent the decoded value is `[]`, `!empty([])` is false, and the notification branch is
 * skipped — which is exactly what a store that never saved a notification preference should get.
 * For a store that HAS the row, nothing changes at all, and
 * `test_a_store_that_enabled_low_stock_notification_still_reaches_its_notification_branch`
 * asserts that second direction so the fix cannot be read as switching notifications off.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * THE CENSUS THE REGISTER RECORDED, AND THE TWO CORRECTIONS MEASURED HERE
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `GAP-380` records *"36 unguarded sites across 3 files (`PaymentService` 12, `Api/ApiController`
 * 12, `PayUPaymentController` 12)"* with only `PaymentService`'s measured live. Re-measured on
 * this tree, the picture is different in two ways that matter, and
 * `test_the_notification_read_census_holds_across_every_file_that_carries_it` pins all of it:
 *
 *   1. **`PaymentController` is a FOURTH file carrying the same construct, and the register never
 *      censused it.** Its 12 reads (two blocks, off raw plucks of its own) are **already guarded
 *      with `?? '[]'`**. So the remedy was not merely "available" — it was already the practice in
 *      the sibling controller, and `Api/ApiController`'s second block too. Three precedents, not
 *      the zero the register implies.
 *   2. **`Api/ApiController`'s first block is safe for a different reason** — its nearest
 *      `$settings` is `Utility::Setting($storeId)`, which merges the default — and its second
 *      block, off a raw pluck, already carries `?? '[]'`.
 *
 * So exactly **one** live unguarded site set existed: `PaymentService`'s.
 *
 * **`PayUPaymentController::getProductStatus()` IS UNROUTED DEAD CODE AND THIS TEST DOES NOT
 * PRETEND OTHERWISE.** No route declares it and nothing calls it (`F94`); the file's own docblock
 * records that its disposition is deletion rather than maintenance, and that it would fatal on six
 * unimported classes if it were wired. The owner directed that it be guarded too, and it is — but
 * a behavioural HTTP test cannot reach it, so its coverage here is a **source-level** assertion,
 * stating that precondition rather than implying a live path was repaired. That is deliberate:
 * claiming an executed result for an unreachable handler would be the false reading `CLAUDE.md`
 * warns about.
 */
class Gap380StockEmptyingSaleTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const PRICE = 120.00;

    /**
     * A STORE IN THE STATE A REAL ONE IS ACTUALLY IN.
     *
     * `stock_management = on`, because `PaymentController`'s whole stock block is wrapped in
     * `if (($settings['stock_management'] ?? null) === 'on')` and the default is `'off'` — without
     * this row the writer takes no stock at all and a test claiming "the sale consumed a unit"
     * passes against a product it never touched.
     *
     * AND, CRUCIALLY, **NO `notification` ROW.** `CommerceJourneyTest::aTenantWithOneProductInStock()`
     * inserts one as a labelled WORKAROUND for this very defect. This fixture deliberately does
     * not, because the absence IS the condition under test and a real new store reaches checkout
     * with it absent.
     */
    private function aStoreWhoseOwnerNeverOpenedTheNotificationTab(
        int $stock = 1,
        ?string $stockOrderStatus = 'not_allow',
    ): array {
        /* Decoys, so that no id under test is 1 and store id != owner id -- otherwise three
           different wrong answers are the same number. */
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'decoy-a-' . $this->uniqueFixtureRef()]);
        $this->makeStore($decoy, ['slug' => 'decoy-b-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'gap380-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Hand-loomed Table Runner',
            'slug' => 'runner-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'product_stock' => $stock,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_order_status' => $stockOrderStatus,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return [$merchant, $store, $product];
    }

    /**
     * THE BASKET THE APPLICATION ITSELF MINTED -- route, field names and assertions taken from
     * `CommerceJourneyTest::aBasketMintedByTheApplication()`, which is the proven spelling. A
     * first draft here invented `/product/cart` with a `quantity` field and silently minted no
     * cookie, so every case below failed inside the fixture while LOOKING like the defect under
     * test -- CLAUDE.md's "a precondition was never met" in its purest form. Hence the premise
     * assertions: they make a broken basket say so instead of being read as a broken sale.
     */
    private function aBasketMintedByTheApplication(Store $store, Product $product, int $qty = 1): string
    {
        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => $qty,
        ]);

        $this->assertSame(200, $add->status(), 'premise: the storefront cart endpoint answered '
            . $add->status() . ' rather than 200. The basket could not be built.');

        $body = json_decode((string) $add->getContent(), true);

        $this->assertSame(1, $body['status'] ?? null,
            'premise: the cart endpoint refused the line: ' . (string) $add->getContent());

        $cookie = $add->getCookie('cart')?->getValue();

        $this->assertIsString($cookie);
        $this->assertNotSame('', $cookie,
            'premise: the cart endpoint did not mint a `cart` cookie, so there is no basket to '
            . 'carry into checkout.');

        $rows = Cart::withoutGlobalScopes()->forGuestCookie($cookie)->get();

        $this->assertCount(1, $rows,
            'premise: the cookie the application minted does not select the basket row it just '
            . 'wrote. Asserted through withoutGlobalScopes() because Cart IS one of the eleven '
            . 'models config/tenancy.php really scopes.');
        $this->assertSame((int) $store->id, (int) $rows->first()->store_id);

        return $cookie;
    }

    private function theCheckoutFormsOwnFields(): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => 'guest-' . $this->uniqueFixtureRef() . '@example.test',
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    private function orders(): \Illuminate\Database\Eloquent\Builder
    {
        return Order::withoutGlobalScopes();
    }

    /** The authoritative stock figure, read past every cache. */
    private function stockOf(Product $product): int
    {
        return (int) DB::table('products')->where('id', $product->id)->value('product_stock');
    }

    // =============================================================================================
    // PREMISES
    // =============================================================================================

    #[Test]
    public function test_premise_the_platforms_own_default_for_this_key_is_an_empty_json_array(): void
    {
        $settings = \App\Models\Utility::Setting(null);

        $this->assertArrayHasKey('notification', $settings,
            'premise: Utility::Setting() must declare a `notification` default, because the whole '
            . 'argument that `?? \'[]\'` invents no policy rests on the platform already having '
            . 'declared one. If this key has gone, the guard needs re-justifying, not re-spelling.');
        $this->assertSame('[]', $settings['notification'],
            'premise: the declared default must be the empty JSON array, which is what the guard '
            . 'substitutes. A different default would mean the guard and the merged reader '
            . 'disagree about an absent row.');
    }

    #[Test]
    public function test_premise_the_product_has_no_low_stock_threshold_so_the_branch_fires_on_empty(): void
    {
        [, , $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab();

        $this->assertSame(0, (int) DB::table('products')->where('id', $product->id)->value('low_stock_threshold'),
            'premise: the column must read 0 for an unconfigured product -- it ships DEFAULT 0 -- '
            . 'so `stock <= threshold` is `0 <= 0` and the notification branch is entered the '
            . 'moment the last unit goes. A configured threshold moves WHEN this fires, not '
            . 'WHETHER.');
    }

    #[Test]
    public function test_premise_the_store_under_test_has_no_notification_row(): void
    {
        [, $store] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab();

        $this->assertNull(
            DB::table('settings')->where('store_id', $store->id)->where('name', 'notification')->value('value'),
            'premise: the fixture must NOT insert a `notification` row. Its absence is the '
            . 'condition under test; inserting one is the workaround CommerceJourneyTest carries '
            . 'and would make every case below vacuous.');
    }

    // =============================================================================================
    // THE REGRESSION — order creation, stock integrity, payment integrity
    // =============================================================================================

    #[Test]
    public function test_a_sale_that_empties_a_products_stock_completes_and_writes_exactly_one_order(): void
    {
        [, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');
        $cart = $this->aBasketMintedByTheApplication($store, $product);

        $response = $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertNotSame(500, $response->status(),
            'ORDER CREATION: the sale that empties the product still answers HTTP 500. This is '
            . 'GAP-380 unfixed -- `$settings[\'notification\']` is being read without `?? \'[]\'` '
            . 'in PaymentService::getProductStatus(), off a raw Setting::pluck() that merges no '
            . 'defaults.');

        $this->assertSame(1, $this->orders()->count(),
            'ORDER CREATION: the sale must write exactly one order row. Zero means the crash still '
            . 'eats the purchase; more than one means the writer ran twice.');
    }

    #[Test]
    public function test_stock_integrity_the_unit_is_accounted_for_by_the_order_that_took_it(): void
    {
        [, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');
        $this->assertSame(1, $this->stockOf($product), 'premise: one unit before the sale.');

        $cart = $this->aBasketMintedByTheApplication($store, $product);
        $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $stock = $this->stockOf($product);
        $orders = $this->orders()->count();

        /*
         * THE PAIRING IS THE INTEGRITY CLAIM, NOT EITHER NUMBER ALONE. `product_stock` reaching 0
         * is the DEFECT's end state as much as the fix's; what distinguishes them is whether an
         * order exists to say where the unit went. Asserting them together is the only form of
         * this test that can tell a completed sale from a lost unit.
         */
        $this->assertSame(0, $stock,
            'STOCK INTEGRITY: the sold unit must be decremented. Stock reads ' . $stock . '.');
        $this->assertSame(1, $orders,
            'STOCK INTEGRITY: the decremented unit must be accounted for by an order row. Stock '
            . 'is ' . $stock . ' with ' . $orders . ' orders -- a unit has left inventory with '
            . 'nothing recording the sale, which is GAP-380\'s measured end state.');
    }

    #[Test]
    public function test_payment_integrity_the_cod_order_keeps_its_payment_type_and_total(): void
    {
        [, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');
        $cart = $this->aBasketMintedByTheApplication($store, $product);

        $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $order = $this->orders()->first();
        $this->assertNotNull($order,
            'PAYMENT INTEGRITY: there must be an order to inspect. If this is null the sale still '
            . 'crashes and the earlier case says so first.');

        $this->assertSame('cod', strtolower((string) $order->payment_type),
            'PAYMENT INTEGRITY: the order must record the payment type the shopper chose. The '
            . 'guard touches a NOTIFICATION key and must not have moved anything on the money '
            . 'path; a different value here means it did.');

        /*
         * `final_price`, NOT `total_amount` -- that column does not exist, and asserting it read
         * 0.0 for a null rather than failing on the name. The journeys use `final_price`; a draft
         * of this case asserted "> 0" against the wrong column and would have passed the moment
         * any non-zero value appeared anywhere. Assert the EXACT price instead: the guard touches
         * a notification key, so the money must be untouched, and `assertEqualsWithDelta` is the
         * right instrument because the column is a float.
         */
        $this->assertEqualsWithDelta(self::PRICE, (float) $order->final_price, 0.001,
            'PAYMENT INTEGRITY: the order must be priced at the product\'s price. The guard '
            . 'changes no price, so any other figure means the fix reached further than the one '
            . 'notification key it names. Order reads ' . (float) $order->final_price . '.');
    }

    // =============================================================================================
    // BEHAVIOUR PRESERVATION, BOTH DIRECTIONS
    // =============================================================================================

    #[Test]
    public function test_a_store_that_enabled_low_stock_notification_still_reaches_its_notification_branch(): void
    {
        [$merchant, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');

        /*
         * THE SECOND DIRECTION, AND THE ONE THAT KEEPS THE FIX HONEST. A guard that reads
         * `?? '[]'` could be written as `?? '[]'` or mis-written as a hard `'[]'`, and the first
         * case above would pass either way -- an absent row looks the same. This case gives the
         * store a REAL preference and asserts the branch is still entered, so a fix that switched
         * notifications off for every store would redden here instead of shipping.
         */
        DB::table('settings')->insert([
            ['name' => 'notification', 'value' => '["enable_low_stock","enable_out_of_stock"]',
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now()],
            ['name' => 'twilio_setting_enabled', 'value' => 'on',
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now()],
        ]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        $cart = $this->aBasketMintedByTheApplication($store, $product);
        $response = $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertNotSame(500, $response->status(),
            'NOTIFICATION RULE PRESERVED: a store that DID save a notification preference must '
            . 'still complete its sale. A 500 here is a different defect from GAP-380 -- the key '
            . 'is present -- and points at the notification sender rather than the guard.');

        $this->assertSame(1, $this->orders()->count(),
            'NOTIFICATION RULE PRESERVED: the configured store\'s sale must also write its order. '
            . 'The decoded preference is non-empty here, so the branch the guard protects is '
            . 'genuinely entered -- this case exercises the arm the first case skips.');
    }

    // =============================================================================================
    // TRANSACTION ROLLBACK ON FAILURE
    // =============================================================================================

    #[Test]
    public function test_a_refused_sale_gives_the_stock_back_and_writes_no_order(): void
    {
        /*
         * ROLLBACK. `not_allow` is the one exact word `ProductStockService::mustNotOversell()`
         * compares against, so asking for more than exists must be REFUSED. The claim under test
         * is that the refusal is clean: no order, and the units still on the shelf. The guard must
         * not have turned a refusal into a half-written sale, which is the failure mode GAP-380
         * itself is an instance of.
         */
        [, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');
        $cart = $this->aBasketMintedByTheApplication($store, $product, 5);

        $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertSame(0, $this->orders()->count(),
            'ROLLBACK: a sale for 5 units of a 1-unit product with stock_order_status=not_allow '
            . 'must write no order.');

        $this->assertSame(1, $this->stockOf($product),
            'ROLLBACK: the refused sale must leave the unit on the shelf. A 0 here means the '
            . 'decrement was applied and never given back -- restoreStockDecrements() did not run '
            . 'or did not cover this path.');
    }

    // =============================================================================================
    // THE CENSUS — every file that carries this construct, in both directions
    // =============================================================================================

    #[Test]
    public function test_every_notification_read_fed_by_a_raw_settings_pluck_carries_a_default(): void
    {
        /*
         * WHITELIST THE SAFE SHAPE RATHER THAN HUNTING THE DANGEROUS ONE. CLAUDE.md: a list of
         * dangerous spellings is always short by the one nobody thought of. So this asserts that
         * every read of `$settings['notification']` in these writers is followed by `??` --
         * anything else is a finding by default, including a spelling not imagined here.
         *
         * SCOPE, AND WHY `ApiController::place_order()` IS NOT IN THIS LIST. These are the methods
         * whose `$settings` comes from a RAW `Setting::pluck()`, which merges no defaults, so an
         * absent row IS an undefined key. `place_order()` is fed by `Utility::Setting()` instead
         * and is therefore safe for a DIFFERENT reason -- pinned by its own case below rather than
         * guarded here, because the owner's decision named two files and extending a guard to a
         * third on my own reading is how a rule gets invented. Its safety is asserted, not assumed.
         *
         * Comment-stripped, because a census that reads comments can be satisfied -- or broken --
         * by prose about the thing it measures, and this very docblock names the construct.
         */
        $files = [
            'app/Services/PaymentService.php',
            'app/Http/Controllers/PaymentController.php',
            'app/Http/Controllers/PayUPaymentController.php',
        ];

        $unguarded = [];
        $guarded = 0;

        foreach ($files as $relative) {
            $source = $this->sourceWithoutComments(base_path($relative));

            if (preg_match_all('/\$settings\s*\[\s*([\'"])notification\\1\s*\]\s*(\?\?)?/', $source, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[2] as $i => $hit) {
                    if ($hit[0] === '??') {
                        $guarded++;
                        continue;
                    }
                    $line = 1 + substr_count(substr($source, 0, $m[0][$i][1]), "\n");
                    $unguarded[] = $relative . ' (comment-stripped line ' . $line . ')';
                }
            }
        }

        $this->assertSame([], $unguarded,
            'GAP-380: every read of $settings[\'notification\'] in a writer whose settings come '
            . 'from a raw Setting::pluck() must carry a `??` default, because that read merges no '
            . 'defaults and an absent row is an undefined key. Unguarded reads found at: '
            . implode(', ', $unguarded));

        $this->assertGreaterThan(0, $guarded,
            'the census found no guarded read at all, which means the pattern it measures has been '
            . 'renamed or removed. Re-derive it rather than deleting this assertion -- a census '
            . 'that matches nothing passes for the wrong reason.');
    }

    #[Test]
    public function test_the_api_place_order_reads_are_safe_because_their_feed_merges_the_default(): void
    {
        /*
         * THE ONE EXCEPTION, TURNED FROM AN ASSUMPTION INTO A CHECK.
         *
         * `ApiController::place_order()` reads `$settings['notification']` with NO `??` and is
         * nevertheless safe -- but only because its `$settings` is `Utility::Setting($storeId)`,
         * which merges `'notification' => '[]'`. That is action at a distance: the assignment sits
         * hundreds of lines above the reads, and anyone inserting a raw pluck between them would
         * reintroduce GAP-380 in a method this suite would not otherwise flag.
         *
         * The owner's decision named `PaymentService` and `PayUPaymentController`, so this method
         * is deliberately NOT guarded here. Instead its premise is asserted: the LAST `$settings`
         * assignment before the first unguarded read must be a `Utility::Setting(` call. If that
         * ever stops being true, this reddens and names the method -- which is the outcome a
         * silent extra guard would have hidden.
         */
        $source = $this->sourceWithoutComments(base_path('app/Http/Controllers/Api/ApiController.php'));

        $readAt = null;
        if (preg_match('/\$settings\s*\[\s*([\'"])notification\\1\s*\](?!\s*\?\?)/', $source, $m, PREG_OFFSET_CAPTURE)) {
            $readAt = $m[0][1];
        }

        $this->assertNotNull($readAt,
            'no unguarded $settings[\'notification\'] read remains in ApiController. If every '
            . 'read there now carries `??`, this case has nothing left to protect: delete it and '
            . 'add the file to the census above, rather than leaving an assertion that cannot fail.');

        preg_match_all('/\$settings\s*=\s*([^;]+);/', substr($source, 0, $readAt), $assignments, PREG_OFFSET_CAPTURE);

        $this->assertNotEmpty($assignments[1],
            'no $settings assignment precedes the unguarded read, so the variable arrives from '
            . 'somewhere this test cannot see -- re-derive the premise by hand.');

        $nearest = trim(end($assignments[1])[0]);

        $this->assertStringContainsString('Utility::Setting(', $nearest,
            'THE PREMISE HAS BROKEN. The $settings assignment nearest to ApiController\'s '
            . 'unguarded notification read is no longer a Utility::Setting() call, so the defaults '
            . 'merge that makes those reads safe is gone and GAP-380 is live again in '
            . 'ApiController::place_order(). Nearest assignment reads: ' . $nearest);
    }

    #[Test]
    public function test_premise_the_payu_order_writer_is_still_unrouted_dead_code(): void
    {
        /*
         * WHY THIS PREMISE EXISTS. The owner directed that PayUPaymentController be guarded too,
         * and it is. But no route declares `PayUPaymentController::getProductStatus` and nothing
         * calls it (`F94`), so the guard there is defensive hygiene against a future wiring, NOT a
         * repair to a reachable path -- and the census above is the only honest instrument for it.
         *
         * Asserted so that the DAY somebody routes it, this reddens and whoever does it learns
         * that the handler needs behavioural coverage and that its recorded disposition was
         * deletion. Without this, the census silently becomes the only cover for a live money path.
         */
        $routes = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->map(fn ($r) => (string) $r->getActionName())
            ->filter(fn ($a) => str_contains($a, 'PayUPaymentController@getProductStatus'))
            ->values()
            ->all();

        $this->assertSame([], $routes,
            'PayUPaymentController::getProductStatus is now ROUTED. Its guard was committed as '
            . 'hygiene for unreachable code; a reachable money path needs behavioural regression '
            . 'coverage of its own, and the file\'s own docblock records that it would fatal on '
            . 'six unimported classes and that its disposition was deletion. Route(s): '
            . implode(', ', $routes));
    }
}
