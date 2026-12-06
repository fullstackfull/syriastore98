<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Support\Commerce\CartProductSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * OWNER DECISION `J8` (`P04-P1-06`, `GAP-288`) — A CART PRODUCT-NAME SNAPSHOT, SO A DELISTED PRODUCT
 * CAN BE NAMED.
 * ==================================================================================================
 *
 * The ruling, verbatim: *"Authorize an appropriate cart product-name snapshot where necessary to
 * identify delisted products. Preserve tenant isolation and authoritative checkout validation.
 * **A snapshot is not permission to purchase an unavailable product.**"*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS HALF-DELIVERED, AND WHICH HALF.
 *
 * `GAP-241`/`GAP-281` replaced a checkout 500 with *"drop the stale line and tell the shopper WHICH
 * product went"*, on both arms. `GAP-288` then recorded the half that could not be delivered:
 *
 * > *"`carts` has no product-name column, so when the stale line is a **deleted product** rather
 * > than a deleted variant there is nothing left to name it with… **The nameless case is the COMMON
 * > one:** 'a merchant delisted a product' is precisely the scenario `GAP-241` exists for."*
 *
 * So the deleted-VARIANT case was named (the product row survives) and the deleted-PRODUCT case was
 * not. This file is the second case.
 *
 * -------------------------------------------------------------------------------------------------
 * THE THREE CONDITIONS IN THE RULING, EACH WITH ITS OWN CASES.
 *
 * **1. "Where necessary to identify delisted products"** — and nowhere wider. The snapshot is read
 * in exactly one expression on each arm, the name of a line that is being DROPPED, and only when
 * the product row is GONE. A surviving line's name still comes from the live row, so the snapshot
 * can never contradict the catalogue on a line a shopper can actually buy.
 *
 * **2. "Preserve tenant isolation."** Four halves, each asserted:
 *
 *   a. The snapshot is written only by the two LIVE cart writers, after each has resolved the
 *      product. `Api\ApiController::addtocart()` uses a HARD `store_id` match; `CartController::
 *      product_cartlist()` uses the nullable-tolerant provable-mismatch rule.
 *   b. {@see CartProductSnapshot::forWrite()} is nonetheless STRICTER than either: it requires the
 *      product's own `store_id` to EQUAL the row's store. So the web writer's accepted NULL-store
 *      residual produces NO snapshot and the nameless fallback, which is exactly today's behaviour
 *      — a new field is the one place a stricter rule costs nothing.
 *   c. The column is NOT in `Cart::$fillable`, so `Cart::create($array)` cannot write it. That
 *      matters because of `GAP-299`: `Cart::addtocart_cookie()` is a DEAD writer that takes
 *      `product_id` from a client cookie with no gate and persists through `Cart::create()`. **This
 *      snapshot is not built on top of it.** If it were ever revived, it would write a
 *      `product_id` it had no right to and NO snapshot, so the nameless message is what a forged
 *      cookie would get.
 *   d. A row written by a vendored module writer carries no snapshot, because none of them knows
 *      the column. Asserted as the NULL fallback.
 *
 * **3. "A snapshot is not permission to purchase an unavailable product."** The stale line is still
 * dropped from `product_list`, still excluded from every total, and `place_order` still refuses a
 * basket whose every line is stale. Those are the assertions that make the snapshot a MESSAGE and
 * not a product.
 *
 * -------------------------------------------------------------------------------------------------
 * AND IT IS ABSENT-SAFE, which is what makes a development-and-test-only migration honest.
 *
 * This branch is authorised for development and test, NOT for production execution — the same
 * posture as `ORD-008`'s promotion. So {@see CartProductSnapshot::available()} asks the live schema
 * and every entry point checks it first: with the column absent, the writers write nothing, the
 * readers answer `''`, and the nameless message is produced — byte-identical to the behaviour
 * `GAP-281` shipped. `test_everything_still_works_with_the_column_absent` drops the column and
 * drives both arms to prove it, rather than asserting it in a comment.
 */
class CartDelistedProductSnapshotTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    protected function setUp(): void
    {
        parent::setUp();

        CartProductSnapshot::forget();
    }

    /**
     * FORGOTTEN ON THE WAY OUT AS WELL AS ON THE WAY IN, AND THAT IS NOT SYMMETRY FOR ITS OWN SAKE.
     *
     * `CartProductSnapshot::available()` memoises per PROCESS, and
     * `test_everything_still_works_with_the_column_absent` drops the column — so without this the
     * memo would stay `false` for every later test file in the same PHPUnit process, and the cart
     * writers in those files would silently skip a column that is there. Harmless for a test that
     * does not look at the snapshot, and exactly the kind of cross-file pollution that makes one
     * later failure impossible to attribute.
     */
    protected function tearDown(): void
    {
        CartProductSnapshot::forget();

        parent::tearDown();
    }

    // ══════════════════════════════════════════════════════════════════════════════════ THE FIXTURE

    private function productIn($store, string $name, ?int $storeIdOverride = null): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'description' => 'x',
            'price' => 100.00,
            'sale_price' => 100.00,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 50,
            'low_stock_threshold' => 0,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => 'allow',
            'store_id' => $storeIdOverride === 0 ? null : ($storeIdOverride ?? $store->id),
            'created_by' => $store->created_by,
        ]);
    }

    private function shopperOf($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'A',
            'email' => 'j8-shopper-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id,
            'status' => 1, 'register_type' => 'email',
        ]);
    }

    /**
     * A basket line written RAW, the way a vendored module writer or a pre-migration row looks.
     *
     * No snapshot, deliberately: this is the fallback population, and several cases below depend on
     * it carrying none.
     */
    private function cartLine(Customer $customer, $store, Product $product, int $variantId = 0): Cart
    {
        return Cart::forceCreate([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'qty' => 1,
            'price' => 100.00,
            'store_id' => $store->id,
        ]);
    }

    /**
     * Delete a product underneath a live basket, the way a merchant's own delete does.
     *
     * `Product` is `Cachable`, and under `CACHE_STORE=array` a raw write leaves Eloquent reads —
     * the handler's own — serving the pre-delete row for the rest of the test. CLAUDE.md records
     * three measured false readings from exactly that.
     */
    private function delist(Product $product): void
    {
        DB::table('products')->where('id', $product->id)->delete();
        (new Product())->flushCache();

        $this->assertNull(DB::table('products')->where('id', $product->id)->first(),
            'premise: the product was not actually deleted, so this case is vacuous');
    }

    private function callApi($store, string $path, array $payload, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/' . $store->slug . '/' . $path, $payload);
    }

    /** The raw snapshot value on a cart row, read through the builder because `Cart` is `Cachable`. */
    private function storedSnapshot(int $cartId)
    {
        return DB::table('carts')->where('id', $cartId)->value(CartProductSnapshot::COLUMN);
    }

    // ═════════════════════════════════════════════════════════════════════════════════ THE PREMISES

    /**
     * THE COLUMN IS THERE IN THIS RUN. Every case below depends on it, and a missing column would
     * make most of them pass for the wrong reason — the nameless fallback is a legitimate answer.
     */
    public function test_the_migration_put_the_column_on_the_table(): void
    {
        $this->assertTrue(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'the migration has not run, so every naming assertion below would be satisfied by the '
            . 'absent-column fallback');

        $this->assertTrue(CartProductSnapshot::available(),
            'the service disagrees with the schema, so the writers would skip a column that exists');
    }

    /**
     * AND IT IS OUT OF `$fillable`, WHICH IS THE `GAP-299` CONDITION.
     *
     * The dead cookie writer persists through `Cart::create($cart_item)`. Keeping the column out of
     * `$fillable` means that writer — and any module writer shaped like it — cannot put a name on a
     * row whose `product_id` came out of a client cookie.
     */
    public function test_the_snapshot_cannot_be_mass_assigned(): void
    {
        $this->assertNotContains(
            CartProductSnapshot::COLUMN,
            (new Cart())->getFillable(),
            'the snapshot is mass-assignable, so `Cart::create($request->all())` — the shape of the '
            . 'ungated cookie writer GAP-299 records — can set a name for a product it never resolved'
        );

        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);
        $product = $this->productIn($store, 'J8-FILLABLE');

        $cart = Cart::create([
            'customer_id' => $shopper->id,
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => 1,
            'price' => 100.00,
            'store_id' => $store->id,
            CartProductSnapshot::COLUMN => 'ATTACKER SUPPLIED NAME',
        ]);

        $this->assertNotNull($cart->id,
            'premise: the row was not written at all, so the assertion below is vacuous');

        $this->assertNull($this->storedSnapshot((int) $cart->id),
            'a posted snapshot landed through mass assignment');
    }

    // ═════════════════════════════════════════════════════════════ 1. WHERE NECESSARY — THE WRITERS

    /** `POST api/{slug}/add-cart` — the API cart writer stores the store's own product name. */
    public function test_the_api_cart_writer_stores_the_snapshot(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);
        $product = $this->productIn($store, 'J8-API-WRITTEN');

        $response = $this->callApi($store, 'add-cart', [
            'customer_id' => $shopper->id,
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => 1,
        ], $shopper->createToken('t')->plainTextToken);

        $this->assertNotSame(404, $response->status(),
            'the route does not exist, so the row assertion is satisfied by a 404');

        $row = DB::table('carts')->where('product_id', $product->id)
            ->where('store_id', $store->id)->first();

        $this->assertNotNull($row,
            'premise: the add was refused, so "no snapshot" and "a snapshot" are indistinguishable');

        $this->assertSame('J8-API-WRITTEN', (string) $row->{CartProductSnapshot::COLUMN},
            'the API writer stored no product-name snapshot, so a later delist cannot be named');
    }

    /** `POST {storeSlug}/product_cart` — the storefront web cart writer does the same. */
    public function test_the_web_cart_writer_stores_the_snapshot(): void
    {
        [, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'J8-WEB-WRITTEN');

        $response = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => 1,
        ]);

        $this->assertNotSame(404, $response->getStatusCode(),
            'the route does not exist, so the row assertion is satisfied by a 404');

        $row = DB::table('carts')->where('product_id', $product->id)
            ->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'premise: the guest add was refused');

        $this->assertSame('J8-WEB-WRITTEN', (string) $row->{CartProductSnapshot::COLUMN},
            'the storefront web writer stored no snapshot, so the guest arm can never name a '
            . 'delisted product — and the guest arm is the one a shopper actually browses');
    }

    // ══════════════════════════════════════════════════════ THE DELIVERABLE — THE NAME IS CARRIED

    /**
     * THE SIGNED-IN ARM: A DELISTED PRODUCT IS NOW NAMED, where `GAP-288` recorded that it could
     * not be.
     *
     * The control is in the same case: a line with NO snapshot, delisted the same way, still
     * produces the nameless message. Without it this would pass if the handler had simply started
     * naming everything.
     */
    public function test_a_delisted_product_is_named_on_the_signed_in_arm(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);
        $token = $shopper->createToken('t')->plainTextToken;

        $healthy = $this->productIn($store, 'J8-HEALTHY');
        $this->cartLine($shopper, $store, $healthy);

        $gone = $this->productIn($store, 'J8-DELISTED-NAMED');
        $line = $this->cartLine($shopper, $store, $gone);

        DB::table('carts')->where('id', $line->id)
            ->update([CartProductSnapshot::COLUMN => 'J8-DELISTED-NAMED']);
        (new Cart())->flushCache();

        $this->delist($gone);

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id], $token);

        $this->assertSame(200, $response->status());
        $this->assertSame(1, (int) $response->json('status'),
            'the basket was refused outright, which is not the remedy GAP-241 chose');

        $dropped = $response->json('data.unavailable_products');
        $this->assertIsArray($dropped);
        $this->assertCount(1, $dropped);

        $this->assertSame('J8-DELISTED-NAMED', (string) $dropped[0]['name'],
            'THE DELIVERABLE IS MISSING: a delisted product is still nameless, which is exactly '
            . 'what GAP-288 records as the common case');

        $this->assertSame('product_unavailable', (string) $dropped[0]['reason'],
            'the reason is not the deleted-PRODUCT one, so this case is measuring the variant arm');

        $this->assertStringContainsString('J8-DELISTED-NAMED',
            (string) $response->json('data.unavailable_message'),
            'the name reached the structured key and not the sentence the shopper reads');

        /* THE CONTROL, in the same case and on the same arm. */
        $nameless = $this->productIn($store, 'J8-NO-SNAPSHOT');
        $this->cartLine($shopper, $store, $nameless);
        $this->delist($nameless);

        $second = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id], $token);

        $names = array_map(
            static fn ($line) => (string) $line['name'],
            (array) $second->json('data.unavailable_products')
        );

        $this->assertContains('', $names,
            'a line with no snapshot was given a name from somewhere, so the handler is naming '
            . 'products it has no record of — the control for this whole file');

        $this->assertStringNotContainsString('J8-NO-SNAPSHOT',
            (string) $second->json('data.unavailable_message'),
            'the message names a product whose name the basket never stored');
    }

    /**
     * THE GUEST ARM — THE TWIN. `GAP-281` exists because fixing one arm and not the other made ONE
     * route answer two different ways for the same basket.
     */
    public function test_a_delisted_product_is_named_on_the_guest_arm(): void
    {
        [$merchant, $store] = $this->makeTenant();

        /*
         * THE STORE'S OWN STOCK SETTINGS, and `admin_details` forgotten — the premise
         * `StorefrontGuestStaleCartLineTest::tenant()` records. Several handlers read the platform
         * admin through `Cache::remember('admin_details', 3600, ...)`, so without the forget they
         * see the pre-fixture `User`.
         */
        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        \Illuminate\Support\Facades\Cache::forget('admin_details');

        $cookie = 'j8-guest-' . uniqid();

        $healthy = $this->productIn($store, 'J8-GUEST-HEALTHY');
        DB::table('carts')->insert([
            'customer_id' => 0, 'product_id' => $healthy->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
            'cookie_session_id' => $cookie,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $gone = $this->productIn($store, 'J8-GUEST-DELISTED');
        DB::table('carts')->insert([
            'customer_id' => 0, 'product_id' => $gone->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
            'cookie_session_id' => $cookie,
            CartProductSnapshot::COLUMN => 'J8-GUEST-DELISTED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new Cart())->flushCache();

        $this->delist($gone);

        /*
         * THE COOKIE IS SET ON THE CURRENT REQUEST, because `Cart::cart_list_cookie()` reads it with
         * `Cookie::get('cart')` and takes no cookie argument. And the method is called DIRECTLY
         * rather than through `POST {slug}/cart-list-sidebar`, for the reason
         * `StorefrontGuestStaleCartLineTest::basketFor()` records: that route renders a VIEW, so
         * `product_list` and these keys never appear in its response and the first draft of that
         * file was asserting against a key that does not exist.
         */
        request()->cookies->set('cart', $cookie);

        /*
         * THE PAYLOAD IS AN ENVELOPE, AND MEASURING THAT WAS WORTH THE DETOUR.
         *
         * `Cart::cart_list_cookie()` returns `ApiResponser::success()`'s `{status, message, data}`,
         * so `product_list` lives under `data` — asserted here as a premise, because the first
         * draft of this case read `$payload['product_list']` and got "undefined array key", which
         * on a less careful day is an absence assertion that can never fail.
         */
        $envelope = json_decode(json_encode(Cart::cart_list_cookie(['slug' => $store->slug], $store->id)), true);

        $this->assertIsArray($envelope);
        $this->assertArrayHasKey('data', $envelope,
            'premise: the guest arm did not answer with its usual envelope');

        $payload = (array) $envelope['data'];

        $this->assertArrayHasKey('product_list', $payload,
            'premise: the guest arm returned no product list at all, so every assertion below '
            . 'would be reading a key that does not exist');

        $this->assertCount(1, $payload['product_list'],
            'the guest priced basket still holds the delisted line');

        $this->assertSame('J8-GUEST-DELISTED', (string) $payload['unavailable_products'][0]['name'],
            'the guest arm cannot name a delisted product, so the signed-in and guest answers for '
            . 'the same basket disagree — the GAP-281 shape');

        $this->assertStringContainsString('J8-GUEST-DELISTED', (string) $payload['unavailable_message']);

        /*
         * THE CONTROL, ON THIS ARM TOO: a guest line with no snapshot stays nameless. Without it
         * the assertion above would pass if the guest arm had started naming everything.
         */
        $nameless = $this->productIn($store, 'J8-GUEST-NO-SNAPSHOT');
        DB::table('carts')->insert([
            'customer_id' => 0, 'product_id' => $nameless->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
            'cookie_session_id' => $cookie,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new Cart())->flushCache();
        $this->delist($nameless);

        $second = (array) json_decode(json_encode(
            Cart::cart_list_cookie(['slug' => $store->slug], $store->id)
        ), true)['data'];

        $names = array_map(
            static fn ($line) => (string) $line['name'],
            (array) $second['unavailable_products']
        );

        $this->assertContains('', $names,
            'a guest line with no snapshot was given a name from somewhere');

        $this->assertStringNotContainsString('J8-GUEST-NO-SNAPSHOT',
            (string) $second['unavailable_message'],
            'the guest message names a product whose name the basket never stored');
    }

    /**
     * THE SNAPSHOT MUST NEVER CONTRADICT THE CATALOGUE, AND THIS IS THE CASE THAT PINS IT.
     *
     * A stale line whose PRODUCT row still exists — a deleted VARIANT — is named from the live row,
     * which may since have been renamed. The snapshot on that row is the OLD name. The live name
     * must win, because it is the name the merchant's catalogue carries today and the one the
     * shopper sees everywhere else; a snapshot is a last resort, not a cache.
     *
     * Written because the obvious implementation is `$snapshot ?: $liveName`, which reads sensibly
     * and is wrong, and nothing else in this file can see the difference: every other stale line
     * either has no live name (the product is gone) or no snapshot.
     */
    public function test_a_live_product_name_wins_over_a_disagreeing_snapshot(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        $product = $this->productIn($store, 'J8-RENAMED-TODAY');

        $variantId = (int) DB::table('product_variants')->insertGetId([
            'product_id' => $product->id,
            'variant' => 'red/large',
            'sku' => 'SKU-' . uniqid(),
            'price' => 100.00,
            'stock' => 50,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $line = $this->cartLine($shopper, $store, $product, $variantId);

        DB::table('carts')->where('id', $line->id)
            ->update([CartProductSnapshot::COLUMN => 'J8-WHAT-IT-WAS-CALLED-THEN']);
        (new Cart())->flushCache();

        /* The VARIANT goes, not the product — so a live name exists and a snapshot exists too. */
        DB::table('product_variants')->where('id', $variantId)->delete();
        (new \App\Models\ProductVariant())->flushCache();

        $this->assertNull(DB::table('product_variants')->where('id', $variantId)->first(),
            'premise: the variant was not deleted, so this line is not stale at all');

        $this->assertSame('J8-RENAMED-TODAY',
            (string) DB::table('products')->where('id', $product->id)->value('name'),
            'premise: the product row is gone, so there is no live name to prefer and this case '
            . 'is the same as every other one');

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $dropped = $response->json('data.unavailable_products');

        $this->assertIsArray($dropped);
        $this->assertCount(1, $dropped);

        $this->assertSame('variant_unavailable', (string) $dropped[0]['reason'],
            'premise: this is not the deleted-variant arm');

        $this->assertSame('J8-RENAMED-TODAY', (string) $dropped[0]['name'],
            'the stale snapshot beat the live catalogue name, so the shopper is told a product '
            . 'went away under a name that no longer exists anywhere — a snapshot used as a cache '
            . 'rather than as a last resort');

        $this->assertStringNotContainsString('J8-WHAT-IT-WAS-CALLED-THEN',
            (string) $response->json('data.unavailable_message'));
    }


    /**
     * THE GUEST -> SIGNED-IN MERGE KEEPS THE SNAPSHOT, which is the path a real shopper takes:
     * fill a basket as a guest, sign in, and only then does the merchant delist something.
     *
     * It works because `CustomerLoginController` REASSIGNS the existing row —
     * `$cartItem->customer_id = ...; $cartItem->cookie_session_id = null; $cartItem->save()` —
     * rather than creating a new one, so no snapshot has to be copied. Driven rather than reasoned,
     * because "the column travels with the row" is exactly the kind of claim that is true until
     * somebody rewrites the merge as an insert.
     *
     * `Cart::cookie_to_cart()` is the OTHER merge and is deliberately given no snapshot: it is
     * DEAD (no caller in `app/`, `packages/`, `routes/` or `resources/` — only a comment mention in
     * this same controller), and it reads `product_id` out of a JSON cookie and resolves the
     * product with an unscoped `Product::find()` and no store predicate on its own cart lookup —
     * the `GAP-299` shape. A snapshot written there could name any store's product, so none is.
     */
    public function test_the_guest_to_signed_in_merge_keeps_the_snapshot(): void
    {
        [, $store] = $this->makeTenant();

        $cookie = 'j8-merge-' . uniqid();
        $product = $this->productIn($store, 'J8-MERGED-THEN-DELISTED');

        DB::table('carts')->insert([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 100.00, 'store_id' => $store->id,
            'cookie_session_id' => $cookie,
            CartProductSnapshot::COLUMN => 'J8-MERGED-THEN-DELISTED',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $shopper = $this->shopperOf($store);

        /*
         * THE MERGE ITSELF, in the shape the controller performs it. The controller is not driven
         * through its route here because that needs a password round trip and a session; what is
         * under test is whether the column survives a REASSIGNMENT, and the premise below asserts
         * that the reassignment is what the controller does.
         */
        $this->assertStringContainsString(
            '$cartItem->cookie_session_id = null;',
            $this->sourceWithoutComments('app/Http/Controllers/Customer/Auth/CustomerLoginController.php'),
            'premise: the login merge no longer reassigns the guest row. If it now INSERTS a new '
            . 'row, the snapshot has to be copied explicitly and this case is measuring the wrong '
            . 'mechanism.'
        );

        $row = Cart::withoutGlobalScopes()->where('cookie_session_id', $cookie)->first();

        $this->assertNotNull($row, 'premise: the guest row is not there');

        $row->customer_id = $shopper->id;
        $row->cookie_session_id = null;
        $row->save();

        $this->delist($product);

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $dropped = $response->json('data.unavailable_products');

        $this->assertIsArray($dropped);
        $this->assertCount(1, $dropped);

        $this->assertSame('J8-MERGED-THEN-DELISTED', (string) $dropped[0]['name'],
            'the snapshot did not survive the guest-to-account merge, so a shopper who signed in '
            . 'before the delist is back to the nameless message');
    }


    // ══════════════════════════════════════════════════ 2. TENANT ISOLATION IS PRESERVED

    /**
     * A PRODUCT WHOSE OWN `store_id` IS NULL GETS NO SNAPSHOT, which is stricter than either
     * writer's own admission rule and is the choice recorded in the class docblock.
     *
     * Such products are producible — `ProductController` assigns `getCurrentStore()`, which answers
     * null for a storeless user — and the existing name gate DISCLOSES their name on a stale line
     * as an accepted residual. A new column does not have to inherit that, so it does not: the
     * snapshot is written only on an exact store match.
     */
    public function test_a_null_store_product_gets_no_snapshot(): void
    {
        [, $store] = $this->makeTenant();
        $orphan = $this->productIn($store, 'J8-NULL-STORE', 0);

        $this->assertNull(DB::table('products')->where('id', $orphan->id)->value('store_id'),
            'premise: the fixture product is not store-less, so this case measures nothing');

        $response = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $orphan->id,
            'variant_id' => 0,
            'qty' => 1,
        ]);

        $this->assertNotSame(404, $response->getStatusCode());

        $row = DB::table('carts')->where('product_id', $orphan->id)->first();

        $this->assertNotNull($row,
            'premise: the web writer refused a NULL-store product, so its nullable-tolerant rule '
            . 'has changed and the asymmetry this case is about no longer exists');

        $this->assertNull($row->{CartProductSnapshot::COLUMN},
            'a product that belongs to no store had its name snapshotted onto this store\'s basket');
    }

    /** A foreign product never reaches a row at all, so it can never reach a snapshot. */
    public function test_a_foreign_product_is_refused_and_leaves_no_snapshot(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $foreign = $this->productIn($storeB, 'J8-STORE-B-SECRET');

        $this->assertSame((int) $storeB->id,
            (int) DB::table('products')->where('id', $foreign->id)->value('store_id'),
            'premise: the decoy product is not store B\'s');

        $this->post('/' . $storeA->slug . '/product_cart', [
            'product_id' => $foreign->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $shopper = $this->shopperOf($storeA);
        $this->callApi($storeA, 'add-cart', [
            'customer_id' => $shopper->id, 'product_id' => $foreign->id,
            'variant_id' => 0, 'qty' => 1,
        ], $shopper->createToken('t')->plainTextToken);

        $rows = DB::table('carts')->where('product_id', $foreign->id)->get();

        foreach ($rows as $row) {
            $this->assertNull($row->{CartProductSnapshot::COLUMN},
                'a basket row holding another store\'s product carries that product\'s NAME, so '
                . 'the snapshot is a cross-tenant disclosure that outlives the product row');
        }

        $this->assertSame(0,
            DB::table('carts')->where('product_id', $foreign->id)
                ->where('store_id', $storeA->id)->count(),
            'premise: a foreign product reached store A\'s basket, which is a finding in its own '
            . 'right and makes this case\'s snapshot assertion the smaller half'
        );
    }

    /**
     * THE SNAPSHOT IS A STORED STRING AND IT IS NOT TRUSTED AS MARKUP.
     *
     * A merchant names their own products, so the value is merchant-controlled text that outlives
     * the row it came from. It travels into `unavailable_message` and into a JSON key a storefront
     * script reads, which is the same sink the live `$product->name` already uses — but a value
     * that outlives its product cannot be re-checked against the catalogue later, so the length is
     * bounded where it is WRITTEN and the stored bytes are asserted here.
     */
    public function test_the_stored_snapshot_is_bounded_and_control_free(): void
    {
        [, $store] = $this->makeTenant();

        /*
         * TWO PRODUCTS, NOT ONE, AND MEASURING THAT WAS WORTH A SURVIVING MUTANT.
         *
         * The first version of this case used ONE name — 400 Arabic characters followed by a NUL —
         * and the control-character mutant SURVIVED it. The reason is the bound itself: the cut to
         * 191 characters removed the NUL before any assertion could see it, so the two behaviours
         * agreed on that input. Skill §6.9: when a mutation survives, ask what input would make the
         * two behaviours DISAGREE, rather than weakening the mutation.
         *
         * So the control character now sits at the FRONT of a short name, where no bound can reach
         * it, and the length is measured on a separate long one.
         */
        $long = str_repeat('ب', 400);
        $longProduct = $this->productIn($store, $long);

        $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $longProduct->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $storedLong = DB::table('carts')->where('product_id', $longProduct->id)
            ->value(CartProductSnapshot::COLUMN);

        $this->assertNotNull($storedLong, 'premise: nothing was stored, so the bound is untested');

        $this->assertLessThanOrEqual(CartProductSnapshot::MAX_LENGTH, mb_strlen((string) $storedLong),
            'the snapshot is not length-bounded, so a long product name is carried verbatim into '
            . 'every message the basket produces');

        $hostile = "Scarf\x00\u{202E}<script>";
        $hostileProduct = $this->productIn($store, $hostile);

        $this->assertMatchesRegularExpression('~\p{C}~u',
            (string) DB::table('products')->where('id', $hostileProduct->id)->value('name'),
            'premise: the product name as STORED carries no control character, so the assertion '
            . 'below cannot fail and this leg measures nothing');

        $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $hostileProduct->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $storedHostile = DB::table('carts')->where('product_id', $hostileProduct->id)
            ->value(CartProductSnapshot::COLUMN);

        $this->assertNotNull($storedHostile,
            'premise: nothing was stored for the hostile name either');

        $this->assertDoesNotMatchRegularExpression('~\p{C}~u', (string) $storedHostile,
            'the snapshot carries a control character — a NUL, which Flysystem refuses in a path '
            . 'outright, or a bidirectional override, which reorders the message a shopper reads');

        $this->assertStringContainsString('Scarf', (string) $storedHostile,
            'the normalisation threw the name away instead of cleaning it, so the line is nameless '
            . 'for a reason the shopper cannot act on');
    }

    // ═══════════════════════════ 3. A SNAPSHOT IS NOT PERMISSION TO PURCHASE AN UNAVAILABLE PRODUCT

    /**
     * THE NAMED LINE IS STILL DROPPED, STILL UNPRICED AND STILL UNCOUNTED.
     *
     * This is the condition the ruling states in bold, and it is the one a careless implementation
     * breaks: having a name makes the line look complete enough to keep.
     */
    public function test_a_named_stale_line_is_still_dropped_and_still_unpriced(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        $healthy = $this->productIn($store, 'J8-PRICED');
        $this->cartLine($shopper, $store, $healthy);

        $gone = $this->productIn($store, 'J8-NAMED-BUT-GONE');
        $line = $this->cartLine($shopper, $store, $gone);
        DB::table('carts')->where('id', $line->id)
            ->update([CartProductSnapshot::COLUMN => 'J8-NAMED-BUT-GONE']);
        (new Cart())->flushCache();

        $this->delist($gone);

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $list = $response->json('data.product_list');

        $this->assertCount(1, $list,
            'the named-but-delisted line is back in the priced basket, so the snapshot became '
            . 'permission to buy an unavailable product');

        $this->assertSame((int) $healthy->id, (int) $list[0]['product_id']);

        $this->assertSame(100.00, (float) $response->json('data.total_final_price'),
            'the total includes the delisted line, so the shopper is shown a figure they cannot pay');

        $this->assertSame(1, (int) $response->json('data.cart_total_qty'),
            'the dropped line still contributes quantity');

        $this->assertSame(1, (int) $response->json('data.cart_total_product'),
            'the dropped line is still counted as a product');

        foreach ((array) $list as $priced) {
            $this->assertNotSame('J8-NAMED-BUT-GONE', (string) ($priced['name'] ?? ''),
                'the snapshot name is being used as a PRODUCT name on a priced line');
        }
    }

    /** AND CHECKOUT IS STILL AUTHORITATIVE: a basket of nothing but named stale lines is refused. */
    public function test_place_order_still_refuses_a_basket_whose_every_line_is_named_but_stale(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        $gone = $this->productIn($store, 'J8-ONLY-LINE');
        $line = $this->cartLine($shopper, $store, $gone);
        DB::table('carts')->where('id', $line->id)
            ->update([CartProductSnapshot::COLUMN => 'J8-ONLY-LINE']);
        (new Cart())->flushCache();

        $this->delist($gone);

        $orders = DB::table('orders')->count();

        $response = $this->callApi($store, 'place-order', array_merge([
            'customer_id' => $shopper->id,
            'payment_type' => 'cod',
            'shipping_method' => 'flat_rate',
        ], $this->billing()), $shopper->createToken('t')->plainTextToken);

        $this->assertNotSame(404, $response->status(),
            'the route does not exist, so the order-count assertion is satisfied by a 404');

        $this->assertSame($orders, DB::table('orders')->count(),
            'AN ORDER WAS WRITTEN for a basket whose only line is a delisted product. The snapshot '
            . 'became permission to purchase, which the ruling forbids in terms.');

        $this->assertNotSame(1, (int) $response->json('status'),
            'the checkout reported success for a basket with nothing buyable in it');
    }

    // ═══════════════════════════════════════════════════════════════════════════ ABSENT-SAFE

    /**
     * WITH THE COLUMN ABSENT — production, until an owner authorises the migration there — BOTH ARMS
     * STILL WORK AND FALL BACK TO THE NAMELESS MESSAGE.
     *
     * Driven rather than asserted in prose: the column is dropped and the same two paths are run.
     */
    public function test_everything_still_works_with_the_column_absent(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        Schema::table('carts', function ($table) {
            $table->dropColumn(CartProductSnapshot::COLUMN);
        });
        CartProductSnapshot::forget();

        $this->assertFalse(Schema::hasColumn('carts', CartProductSnapshot::COLUMN),
            'premise: the column was not dropped, so this case is the same as every other one');

        $this->assertFalse(CartProductSnapshot::available(),
            'the service still believes the column is there, so the writers will try to set it');

        /* THE WRITER STILL WRITES A ROW. */
        $product = $this->productIn($store, 'J8-ABSENT-COLUMN');

        $response = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $this->assertNotSame(500, $response->getStatusCode(),
            'the web cart writer 500s when the snapshot column is absent, so this change would '
            . 'break every storefront basket in production');

        $this->assertSame(1,
            DB::table('carts')->where('product_id', $product->id)
                ->where('store_id', $store->id)->count(),
            'no basket row was written at all with the column absent');

        /* AND THE READER STILL ANSWERS, NAMELESSLY. */
        $gone = $this->productIn($store, 'J8-ABSENT-DELISTED');
        $this->cartLine($shopper, $store, $gone);
        $this->delist($gone);

        $read = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertSame(200, $read->status());

        $dropped = $read->json('data.unavailable_products');
        $this->assertIsArray($dropped);
        $this->assertNotEmpty($dropped, 'the stale line is no longer reported at all');

        $names = array_map(static fn ($l) => (string) $l['name'], (array) $dropped);
        $this->assertContains('', $names,
            'a name appeared from somewhere with no column to read it from');

        $this->assertNotSame('', (string) $read->json('data.unavailable_message'),
            'the nameless message GAP-281 shipped is gone, so the absent-column path is a '
            . 'regression rather than a fallback');
    }

    // ════════════════════════════════════════════════════════════════════════════════ THE CENSUS

    /**
     * THE COLUMN IS NAMED IN `app/` ONLY WHERE IT SHOULD BE, and the census strips comments so this
     * file's own prose about the column cannot satisfy it.
     *
     * The safe set is ENUMERATED rather than the dangerous spellings hunted for, which is CLAUDE.md
     * §3's rule: a list of dangerous spellings is always short by the one nobody thought of.
     */
    public function test_nothing_outside_the_declared_sites_names_the_column(): void
    {
        $permitted = [
            'app/Support/Commerce/CartProductSnapshot.php',
            'app/Models/Cart.php',
            'app/Http/Controllers/CartController.php',
            'app/Http/Controllers/Api/ApiController.php',
            /*
             * ADDED 2026-12-06 BY `J62` / `PRD-005` (ii), WHICH THIS CASE CAUGHT — and declaring
             * it is the fix this case asks for, not a relaxation: the set stays exact in both
             * directions, so a reader added without a sentence still fails.
             *
             * `App\Services\Commerce\BundleBasket` is a FIFTH cart writer: a shopper's bundle is
             * written as its member lines, each an ordinary `carts` row. It names the snapshot
             * twice, and neither is a second vocabulary — it spreads `forWrite()` so a bundle line
             * carries the same snapshot every other writer's line carries, and it reads a member's
             * name through `nameOn()` so the basket can still name a member whose product the
             * merchant has since delisted. A bundle line that skipped the snapshot would be the
             * one basket line that cannot name what it holds.
             */
            'app/Services/Commerce/BundleBasket.php',
        ];

        /*
         * TWO SPELLINGS, BOTH COUNTED, AND THAT IS THE WHOLE POINT OF THIS CASE.
         *
         * The first draft of this census searched for the COLUMN LITERAL alone and found exactly
         * ONE file — the service — because the three consumers name `CartProductSnapshot::COLUMN`
         * rather than the string. That is a census reporting zero coverage of a surface it was
         * written to cover, which CLAUDE.md §3 names as the cheap sanity check: *"a census that
         * credits none of a known census's coverage should be suspected on that alone."*
         *
         * So the recognised set is "names the column OR names the class", which is the question
         * actually being asked: which files can read or write the snapshot.
         */
        $signals = [CartProductSnapshot::COLUMN, 'CartProductSnapshot'];

        $naming = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $relative = ltrim(str_replace(base_path(), '', $file), '/');

            $raw = (string) file_get_contents($file);

            $rawHit = false;

            foreach ($signals as $signal) {
                if (str_contains($raw, $signal)) {
                    $rawHit = true;
                    break;
                }
            }

            if (! $rawHit) {
                continue;
            }

            $stripped = $this->sourceWithoutComments($relative);

            foreach ($signals as $signal) {
                if (str_contains($stripped, $signal)) {
                    $naming[] = $relative;
                    break;
                }
            }
        }

        sort($naming);
        sort($permitted);

        $this->assertSame($permitted, $naming,
            'the set of files naming the snapshot column has changed. A new reader is a new place '
            . 'the snapshot can be mistaken for the catalogue, and a missing one means a writer or '
            . 'a reader was deleted: ' . implode(', ', $naming));
    }

    /**
     * AND NO PRICING OR STOCK SITE READS IT. The ruling's bolded condition again, this time as a
     * property of the source rather than of one request.
     */
    public function test_no_pricing_or_stock_decider_reads_the_snapshot(): void
    {
        foreach ([
            'app/Services/ProductStockService.php',
            'app/Services/PaymentService.php',
            'app/Support/Commerce/WholesaleLinePrice.php',
            'app/Services/Commerce/CouponBasketAllocator.php',
        ] as $relative) {
            if (! file_exists(base_path($relative))) {
                continue;
            }

            $stripped = $this->sourceWithoutComments($relative);

            /*
             * BOTH SPELLINGS, for the reason the file-set census above records: a consumer names
             * `CartProductSnapshot::COLUMN`, not the string. The first version of this case checked
             * the LITERAL alone, and a mutation that planted a real read of the constant in
             * `ProductStockService` SURVIVED it — a census asserting an absence it could not see.
             */
            foreach ([CartProductSnapshot::COLUMN, 'CartProductSnapshot'] as $signal) {
                $this->assertStringNotContainsString(
                    $signal,
                    $stripped,
                    $relative . ' reads the product-name snapshot (' . $signal . '). A snapshot is '
                    . 'a message, not a product: nothing that decides a price or a stock figure may '
                    . 'consult it.'
                );
            }
        }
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

        return $files;
    }

    /** `billing_postecode` is misspelled in the handler, and every delivery_* key is required. */
    private function billing(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
            'billing_address' => '1 St', 'billing_user_telephone' => '555',
            'billing_postecode' => '11111', 'billing_country' => 'X',
            'billing_state' => 'Y', 'billing_city' => 'Z',
            'delivery_address' => '1 St', 'delivery_postcode' => '11111',
            'delivery_country' => 'X', 'delivery_state' => 'Y', 'delivery_city' => 'Z',
        ];
    }
}
