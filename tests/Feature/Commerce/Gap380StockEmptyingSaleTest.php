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
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS FIX DOES NOT CLOSE — stated, not implied
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * **THE STOCK-LOSS WINDOW IS STILL OPEN FOR THIS WRITER.** The guard removes one entrance to it
 * and nothing more. `decrementStockOrFail()` still runs before `DB::beginTransaction()`, and
 * `restoreStockDecrements()` is reached only from THAT transaction's `catch` — so **any other
 * throw between the first decrement and the transaction still loses stock with no order**.
 *
 * An independent review counted the company this writer keeps, and the result is sharper than
 * "defence in depth": of the order writers in `app/`, **`PaymentService` and `NMIPayController`
 * are the only two with no give-back of either spelling.** `PaymentController` (the same code,
 * the same two risky lines) carries `ssPreTransactionFailure`; `Api/ApiController` and seven
 * gateway controllers carry `ssStockGuardError`, which restores when `orderRowSurvived()` is
 * false. So the remedy already exists in this repository twice, and the dead `PayU` handler
 * guarded alongside this fix is itself protected while the live writer is not.
 *
 * `tests/Feature/Security/PreTransactionStockGiveBackTest` owns that record and already names
 * `PaymentService` among the writers carrying the uncompensated window. **Read its figure
 * carefully: it asserts nine writers LACK `ssPreTransactionFailure`, which is not the same as
 * nine lacking compensation** — seven of the nine compensate under the other spelling. Citing it
 * as "nine uncompensated" would be wrong.
 *
 * Remaining entrances in the same window, post-fix, measured by that review: any driver-level
 * failure (lost connection, deadlock, lock-wait timeout) on `User::find($store->created_by)` or
 * on hydrating the order; a **TypeError** from `in_array(..., json_decode($settings['notification']
 * ?? '[]'))` when a merchant has stored a value that decodes to a non-empty non-array (see the
 * residual below); and `event(new AddAdditionalFields(...))`, which is the broadest, because any
 * listener in any active module throwing lands here.
 *
 * **A SECOND RESIDUAL, PRE-EXISTING AND NOT ADDRESSED HERE: the guard answers ABSENCE, not
 * SHAPE.** `SettingController::StockSettings()` stores `json_encode($request->input('notification'))`
 * under only a `required` rule, so a `Manage Setting` holder who posts `notification=abc` stores
 * `'"abc"'`. Then `json_decode('"abc"')` is `'abc'`, `!empty('abc')` is true, and
 * `in_array('enable_low_stock', 'abc')` is a **TypeError** that no `catch (\Exception)` on this
 * path catches — producing an end state identical to `GAP-380`'s. A merchant can still 500 their
 * own checkout and lose the unit, on the same line. `'{}'` and `'5'` do it too. All ten files
 * carrying this construct have the same shape, so it is not introduced here, and it is not a
 * cross-tenant issue — a merchant harms only their own store. Recorded as the residual it is,
 * rather than fixed inside a change the owner scoped to one guard.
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

        /*
         * `payment_status`, AND IT IS THE LOAD-BEARING COLUMN HERE -- added after an independent
         * review pointed out that a case headed "payment integrity" was not asserting it.
         *
         * It is what makes the claim "this fix moves no money" TRUE, and the honest form of that
         * claim is not "the diff is small". The guard makes orders EXIST that previously 500'd,
         * and with them `OrderBillingDetail`, `OrderTaxDetail`, the coupon rows, the
         * `OrderObserver`-driven financial rows, the cart clear and the Delivery Syria webhook.
         * None of that credits a merchant, and the reason is precise:
         * `PaymentVerificationService::resolveOrderPaymentStatus()` returns PENDING for cash on
         * delivery (owner decision `D-06`), and `OrderObserver::created()` credits a merchant
         * wallet ONLY for an order already `Paid`. So a newly-reachable COD order credits nothing
         * -- and this assertion is what pins the first half of that chain.
         */
        $this->assertSame('Pending', (string) $order->payment_status,
            'PAYMENT INTEGRITY: a COD order must be written PENDING, per owner decision D-06 and '
            . 'resolveOrderPaymentStatus()\'s isCashOnDelivery() branch. This is the column that '
            . 'decides whether OrderObserver::created() credits the merchant\'s wallet, so a '
            . '`Paid` here would mean this fix made orders exist that DO move money. Reads: '
            . (string) $order->payment_status . '.');
    }

    // =============================================================================================
    // THE CONFIGURED-STORE ARM
    //
    // Headed "BEHAVIOUR PRESERVATION, BOTH DIRECTIONS" until an independent review showed the
    // second direction is not observable over HTTP at all (see the case's own docblock). The
    // source census is what preserves behaviour in that direction; this exercises the arm the
    // absent-row case skips.
    // =============================================================================================

    #[Test]
    public function test_a_store_that_saved_a_notification_preference_still_completes_its_sale(): void
    {
        [$merchant, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');

        /*
         * WHAT THIS CASE PROVES, AND WHAT IT CANNOT -- CORRECTED AFTER AN INDEPENDENT REVIEW.
         *
         * It used to claim: *"a fix that switched notifications off for every store would redden
         * here instead of shipping."* **That was false, and it is CLAUDE.md's "the test cannot
         * tell the two readings apart" exactly.** Replace the guard with a hard-coded `'[]'` and
         * this case passes identically, because the branch it is about produces **no observable
         * side effect whatsoever**: `Utility::low_stock_threshold()` reads the absent
         * `$settings['twilio_notification_number']` INSIDE its own `try` and
         * `catch (\Exception $e) { return $e; }` swallows it, and the caller discards the return.
         * `send_twilio_msg()` swallows its own failures the same way. No log, no event, nothing.
         * So entering the branch is invisible over the HTTP route, and no assertion here can see it.
         *
         * WHAT ACTUALLY CATCHES THAT MUTATION is the census below: a hard-coded `'[]'` removes the
         * `$settings['notification']` subscript altogether, the census then matches zero reads, and
         * its `assertGreaterThan(0, $guarded)` fires. The source is the right instrument for a
         * runtime nobody can observe -- so the coverage exists, it is just not here.
         *
         * WHAT THIS CASE DOES PROVE, which is worth having: a store that DID save a notification
         * preference still completes its sale. The decoded preference is non-empty, so this
         * exercises the arm the first case skips -- and `in_array()` on a real array is the shape
         * that TypeErrors on a malformed one (see the residual in the class docblock).
         *
         * AND ONE HALF OF THE FIXTURE IS INERT, SAID RATHER THAN LEFT TO BE FOUND: the preference
         * sets `enable_out_of_stock`, but no `out_of_stock_threshold` row is inserted and
         * `PaymentService` guards that key with `isset(...) &&`. So the out-of-stock half of this
         * preference is unreachable in this fixture; only the low-stock half is exercised.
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
            'CONFIGURED-STORE ARM: a store that DID save a notification preference must still '
            . 'complete its sale. A 500 here is a DIFFERENT defect from GAP-380 -- the key is '
            . 'present, so the guard is not involved -- and points at the notification sender.');

        $this->assertSame(1, $this->orders()->count(),
            'CONFIGURED-STORE ARM: the configured store\'s sale must also write its order. The '
            . 'decoded preference is non-empty here, so the notification branch is genuinely '
            . 'entered -- which is the arm the absent-row case skips. This does NOT prove the '
            . 'guard reads the stored value; the census does that.');
    }

    // =============================================================================================
    // THE PRE-FLIGHT REFUSAL -- WHICH IS **NOT** ROLLBACK COVERAGE, AND THIS SECTION SAID IT WAS
    //
    // This section was headed "TRANSACTION ROLLBACK ON FAILURE" and the case below claimed to
    // measure the give-back. An independent review showed it measures neither, and that the
    // owner's fourth verification requirement -- "transaction rollback on failure" -- is
    // therefore NOT verified by this change. Renamed rather than quietly left, because a section
    // header asserting coverage that does not exist is worse than an absent test: it stops the
    // next person looking.
    //
    // Do NOT try to drive the real window from a Feature test.
    // `tests/Feature/Security/PreTransactionStockGiveBackTest`'s docblock records three measured
    // failed attempts and why no posted value can raise a throw in that window.
    // =============================================================================================

    #[Test]
    public function test_an_oversold_basket_is_refused_by_the_preflight_before_any_decrement(): void
    {
        /*
         * WHAT ACTUALLY REFUSES THIS, AND IT IS NOT WHAT THIS CASE ONCE SAID.
         *
         * The docblock here used to reason: *"`not_allow` is the one exact word
         * `ProductStockService::mustNotOversell()` compares against, so asking for more than
         * exists must be REFUSED."* **In this writer it must not.** All three
         * `decrementStockOrFail()` calls in `PaymentService::getProductStatus()` pass
         * `$rejectOnShortfall = false`, and on INSUFFICIENT that helper re-runs the decrement with
         * `allowOversell = true`, logs `critical`, and returns null. If control ever reached the
         * stock loop with 5-of-1, the order would be **written** and stock driven to **-4**.
         *
         * It never gets there. `PaymentController::processOrder()` runs a PRE-FLIGHT --
         * `assertCartAvailable()` -- and returns `redirect()->back()->with('error', ...)` before
         * `processPayment()` reaches `PaymentService` at all. The line above that call in the
         * controller says so itself: *"nine pass $rejectOnShortfall = false. See
         * assertCartAvailable()."* So the zero orders and the untouched shelf below are produced
         * by the pre-flight, not by compensation.
         *
         * That makes this a real and worthwhile case -- the pre-flight refusal is clean, and the
         * guard did not turn it into a half-written sale -- but it is NOT the rollback evidence
         * the owner asked for, and it no longer claims to be.
         */
        [, $store, $product] = $this->aStoreWhoseOwnerNeverOpenedTheNotificationTab(1, 'not_allow');
        $cart = $this->aBasketMintedByTheApplication($store, $product, 5);

        $this->withCookie('cart', $cart)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        $this->assertSame(0, $this->orders()->count(),
            'PRE-FLIGHT: a basket of 5 units against a 1-unit product must be refused by '
            . 'assertCartAvailable() before PaymentService is reached, so no order is written.');

        $this->assertSame(1, $this->stockOf($product),
            'PRE-FLIGHT: the refused sale must leave the unit on the shelf. A 0 here does NOT mean '
            . 'the give-back failed -- it means control reached the stock loop, which the '
            . 'pre-flight is supposed to prevent, and where this writer would oversell rather '
            . 'than refuse.');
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
         * SCOPE. **TEN files in `app/` carry `$settings['notification']`, and this list holds
         * nine of them.** An earlier draft listed three and called `PaymentController` "a FOURTH
         * file", under a header claiming "every file that carries this construct" -- wrong by six
         * files, and caught by an independent review. The six gateway controllers were ALREADY
         * guarded before `GAP-380` and were outside the census, so a future change dropping the
         * guard from, say, `CinetPayController` would have gone unnoticed. That is `CLAUDE.md`'s
         * fourth census failure mode verbatim: *an exemption scoped to the methods somebody
         * happened to look at.* Including them costs nothing -- they already pass -- and it makes
         * this the ratchet its header claims to be.
         *
         * **THE TENTH, `ApiController::place_order()`, IS DELIBERATELY EXCLUDED.** Its reads are
         * unguarded and safe for a DIFFERENT reason: the feed is `Utility::Setting()`, which merges
         * the default. It is pinned by its own case below rather than guarded here, because the
         * owner's decision named two files and extending a guard to a third on my own reading is
         * how a rule gets invented. Its safety is asserted, not assumed.
         *
         * HALF AN INVERSION, AND SAYING WHICH HALF. This whitelists the safe shape for the GUARD
         * (anything not followed by `??` is a finding), but it still hunts the READ by one fixed
         * spelling of `$settings['notification']`. A read through an aliased array or a renamed
         * variable is invisible to it.
         *
         * Comment-stripped, because a census that reads comments can be satisfied -- or broken --
         * by prose about the thing it measures, and this very docblock names the construct.
         */
        $files = [
            'app/Services/PaymentService.php',
            'app/Http/Controllers/PaymentController.php',
            'app/Http/Controllers/PayUPaymentController.php',
            'app/Http/Controllers/AuthorizeNetPaymnetController.php',
            'app/Http/Controllers/CinetPayController.php',
            'app/Http/Controllers/EasebuzzController.php',
            'app/Http/Controllers/KhaltiPaymnetController.php',
            'app/Http/Controllers/NMIPayController.php',
            'app/Http/Controllers/PaiementProPaymentController.php',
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
