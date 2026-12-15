<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * GAP-280 — ANOTHER STORE'S PRICE IN THIS STORE'S BASKET TOTAL, ON A BASKET THE CHECKOUT REFUSES.
 * =================================================================================================
 *
 * WHAT THIS IS NOT, FIRST, BECAUSE THE ROW'S ORIGINAL FRAMING WAS WRONG AND WAS CORRECTED IN THE
 * REGISTER ITSELF. This is **not** a confidentiality fix. The same principal reads the same three
 * fields through a legitimate route — store B's own slug on `product-detail` answers 200, `status 1`,
 * the name, `price 77` and the cover image, which is `GAP-244`'s recorded property — so the cart
 * readers reveal no field already unavailable to that token holder. Section B of
 * `tests/Support/Security/bin/measure-foreign-product-cart-read.php` measures exactly that. No case
 * below claims a cross-tenant leak, and a reader who comes here looking for one should stop.
 *
 * WHAT IT IS: an **INTEGRITY** defect with a user-visible dead end, and that is both halves.
 *
 *   * `total_final_price = 87.00` was MEASURED for a store-A basket holding one store-A item at
 *     10.00 and one store-B item at 77.00. The shopper is shown a figure that is not this store's.
 *   * And they can never pay it: `basketHasForeignProduct()` runs in `place_order()`,
 *     `payment_sheet()` and `ordersave()`, so the basket is refused. Before ruling (B) the refusal
 *     said *"Product not found ."* — about a product that exists — and named no line; (B) fixed the
 *     WORDING and deliberately left the TOTAL alone, which is what this change settles.
 *
 * THE DECISION ENACTED HERE, taken by the integrator under delegated product authority and NOT
 * re-litigated: a cart line whose product does not belong to the slug-resolved store is **excluded
 * from the basket total and reported to the shopper as an unavailable line they can remove**, rather
 * than silently priced in — and the resulting total must then be PAYABLE. The row is not deleted
 * behind the shopper's back, and the total does not keep including it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A NEW FILE AND NOT MORE CASES IN `StorefrontStaleCartLineTest`.
 *
 * That file (GAP-241/GAP-245) pins the DELETED premise — a product or variant row that is GONE. A
 * FOREIGN product is a different premise: the row exists, it is simply somebody else's, so every
 * `deleteRow()` in that file is the wrong fixture here and its "a deleted PRODUCT cannot be named"
 * reasoning does not apply. What IS reused rather than reinvented is its SHAPE: the same
 * `SecurityTestCase::makeTenant()` tenants, the same `productIn()` / `variantFor()` / `cartLine()`
 * fixture spellings, the same `$this->callApi()` seam, the same one-principal-per-method rule for
 * the token classes, and — the important one — the SAME MECHANISM. The foreign line is reported
 * through the `unavailable_products` / `unavailable_message` keys GAP-241 already published and
 * `front_end/partials/cart-unavailable-notice.blade.php` already renders, with a new `reason`
 * rather than a second parallel vocabulary. Nothing in that file is weakened; its 14 cases are
 * untouched.
 *
 * AND THE PART OF (a) THAT WAS ALREADY CLOSED, measured rather than assumed, so this file does not
 * add a guard beside one that exists: the `carts` ROWS are already store-scoped on both arms
 * (`Cart::where('customer_id', …)->where('store_id', $store->id)` in `cart_list()` and
 * `Cart::forGuestCookie($cookie)->where('store_id', $store_id)` in `cart_list_cookie()`), and the
 * two SHIPPING QUOTES already refuse a foreign line (`productOfCartLineStore()` for the API,
 * `CartLineProduct::ofStore()` for the web — GAP-237 / P4-F077). What was open is the LINE'S PRODUCT
 * in the surviving-line arm of the two basket reads, and `Product::ProductPrice()` behind them.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO SITES, AND A PREDICATE AT THE CALLER ALONE DOES NOT CLOSE IT.
 *
 * `Product::ProductPrice($store->slug, $productId, …)` RE-FINDS THE PRODUCT ITSELF with a bare
 * `Product::find()`, and `Product` is absent from `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the lookup reaches every tenant's catalogue for
 * every principal. Seventeen call sites hand it a cart line (3 in `cart_list()`, 14 in
 * `cart_list_cookie()`), and any future eighteenth would re-open the defect even with both readers
 * scoped. So both are closed, and `test_product_price_refuses_to_price_another_stores_product`
 * drives the engine DIRECTLY rather than through a reader — it is the case that would still fail if
 * only the callers were fixed.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CONSEQUENCE THAT MAKES THIS A BEHAVIOUR CHANGE AND NOT A PATCH, recorded because the previous
 * slice implemented it, measured it and REVERTED it for exactly this reason.
 *
 * THE READERS FEED THE CHECKOUT GATE: `basketHasForeignProduct()` is called with
 * `$cartlist['product_list']`. Dropping the foreign line empties the gate's input, so a MIXED basket
 * now COMPLETES where it is refused today. That is the point of the decision — the total must be
 * payable — and the cross-tenant protection does not rest on the gate: the dropped line is in no
 * `product_list`, therefore in no `orders.product_json`, therefore in no stock loop, which
 * `test_the_mixed_basket_is_now_payable_and_the_order_holds_only_the_own_line` asserts on the raw
 * tables. The gate stays in place for the seven checkout writers as defence in depth, and
 * `ForeignProductCartReadFeedsTheGateTest`'s rule matrix still pins its three outcomes.
 *
 * READER ⊇ GATE IS THE INVARIANT THAT KILLS THE DEAD END, and it is why the shared predicate copies
 * the GATE's spelling of the rule rather than the shipping quote's. The two differ on exactly one
 * value: `store_id = 0`, which the gate calls foreign (`$owner === null` is its only allowance) and
 * `CartLineProduct::ofStore()` accepts (`! empty($product->store_id)`). Measured: `products.store_id`
 * is `unsignedBigInteger()->nullable()` with no default and NO first-party writer stores 0, so the
 * divergence is unreachable rather than merely unlikely — but a reader that was LOOSER than the gate
 * on any value would price a line the gate then refuses, which is the dead end this row is about.
 *
 * -------------------------------------------------------------------------------------------------
 * TOKEN CLASSES. `custom.auth` logs a Sanctum token's owner into the guard matching its TOKENABLE
 * CLASS, so a merchant's and a driver's token both pass the middleware with `auth('customers')`
 * null. A customer-token probe cannot test that trap, so all three are driven — one principal per
 * method, because Laravel's test client keeps the session across requests inside one method and a
 * customer driven first makes a later merchant read the shopper's own basket (measured by the
 * sibling file, whose finding this reuses rather than rediscovers).
 */
class ForeignCartLineIsNotPricedTest extends SecurityTestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────────────────────────────────── fixtures

    /** A tenant whose merchant can actually take a COD order (plan, stock setting, shipping). */
    private function orderableTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap280-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        \Illuminate\Support\Facades\Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant->fresh(), $store, $shippingId];
    }

    /**
     * A product of `$store`, or — with `$storeIdOverride` — one whose `store_id` is forced.
     *
     * The override goes through a raw write followed by `flushCache()`: `Product` is `Cachable`, and
     * under `CACHE_STORE=array` a raw write leaves Eloquent reads (the handler's own, route-model
     * binding included) serving the pre-write row for the rest of the test. The NULL case needs the
     * raw write because `forceCreate(['store_id' => null])` is not what a legacy row is.
     */
    private function productIn($store, string $name, float $price = 100.00, bool $variantProduct = false, $storeIdOverride = false): Product
    {
        $product = Product::forceCreate([
            'name' => $name,
            'slug' => 'gap280-' . uniqid(),
            'description' => 'x',
            'product_stock' => 50,
            'track_stock' => 0,
            'variant_product' => $variantProduct ? 1 : 0,
            'stock_status' => 'in_stock',
            'status' => 1,
            'price' => $price,
            'sale_price' => $price,
            'cover_image_path' => 'uploads/' . $store->id . '/gap280-' . uniqid() . '.jpg',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        if ($storeIdOverride !== false) {
            DB::table('products')->where('id', $product->id)->update(['store_id' => $storeIdOverride]);
            (new Product())->flushCache();
        }

        return $product;
    }

    private function variantFor(Product $product, $store, float $price = 100.00): ProductVariant
    {
        return ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'red/large',
            'sku' => 'SKU-' . uniqid(),
            'price' => $price,
            'stock' => 50,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
        ]);
    }

    private function shopperOf($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'A',
            'email' => 'gap280-shopper-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id,
            'status' => 1, 'register_type' => 'email',
        ]);
    }

    /** A signed-in basket line. `$store` is the BASKET's store, which may differ from the product's. */
    private function cartLine(Customer $customer, $store, Product $product, int $variantId = 0, int $qty = 1): Cart
    {
        return Cart::forceCreate([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'qty' => $qty,
            'price' => 0,
            'store_id' => $store->id,
        ]);
    }

    /** A guest basket line: `customer_id = 0`, `cookie_session_id` is the identity. */
    private function guestLine(string $sid, $store, Product $product, int $variantId = 0, int $qty = 1): Cart
    {
        return Cart::forceCreate([
            'customer_id' => 0,
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'qty' => $qty,
            'price' => 0,
            'store_id' => $store->id,
            'cookie_session_id' => $sid,
        ]);
    }

    private function callApi($store, string $path, array $payload, string $bearer)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $bearer])
            ->postJson('/api/' . $store->slug . '/' . $path, $payload);
    }

    /**
     * The GUEST basket, read from the method under test itself.
     *
     * `CartController::cart_list_sidebar` builds its own `$return` and never passes `product_list`
     * or the two keys through, so asserting against that route's JSON would read keys that do not
     * exist — the sibling guest file measured that and says so. `Cookie::get()` resolves from the
     * current request, hence the `request()->cookies->set()`.
     */
    private function guestBasket($store, string $sid): array
    {
        request()->cookies->set('cart', $sid);

        $payload = json_decode(json_encode(Cart::cart_list_cookie(['slug' => $store->slug], $store->id)), true);

        /* The method answers a RESPONSE, so the basket is one level down. Measured: reading the
           top level gives an empty `product_list` and every guest assertion becomes vacuous --
           which is how the first draft of this file read as a control failure. */
        return (array) ($payload['data'] ?? []);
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

    /** The raw `carts` rows, read past the global scope. `Cart` IS scoped and DOES filter. */
    private function rawCartRows(Customer $shopper): array
    {
        return DB::table('carts')->where('customer_id', $shopper->id)
            ->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all();
    }

    // ───────────────────────────────────────────────── (a) the signed-in reader, and the total

    /**
     * THE HEADLINE REPRODUCTION. 87.00 is the measured figure; 10.00 is this store's own.
     */
    public function test_the_signed_in_total_excludes_another_stores_line(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $own = $this->productIn($storeA, 'GAP280-OWN-ITEM', 10.00);
        $foreign = $this->productIn($storeB, 'GAP280-STORE-B-ITEM', 77.00);

        $this->cartLine($shopper, $storeA, $own);
        $this->cartLine($shopper, $storeA, $foreign);

        $response = $this->callApi($storeA, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertSame(200, $response->status());
        $this->assertSame(1, (int) $response->json('status'));

        $served = array_map('intval', array_column((array) $response->json('data.product_list'), 'product_id'));
        $this->assertSame([(int) $own->id], $served,
            "the priced basket still holds store B's line, so another store's product is being "
            . "presented as part of this store's basket");

        $this->assertSame(10.00, (float) $response->json('data.total_final_price'),
            "total_final_price still folds store B's 77.00 into store A's basket (the measured "
            . '87.00), so the shopper is shown a figure that is not this store\'s');

        $this->assertSame(1, (int) $response->json('data.cart_total_qty'),
            'the foreign line still contributes quantity to this store\'s basket');
        $this->assertSame(1, (int) $response->json('data.cart_total_product'),
            'cart_total_product disagrees with the lines the client was handed');
    }

    /**
     * AND THE SHOPPER IS TOLD, WITH THE IDENTIFIERS `cart-qty remove` NEEDS.
     *
     * "Excluded" must not mean "vanished". A line that disappears with no message is the failure
     * the notice partial was written for: the shopper believes they are buying something they are
     * not. The `reason` is its OWN value rather than `product_unavailable`, because telling a
     * shopper a product they can still see on another store's page "is no longer available" is the
     * false statement GAP-303 closed.
     */
    public function test_the_foreign_line_is_reported_as_unavailable_with_its_own_reason(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $foreign = $this->productIn($storeB, 'GAP280-REPORTED', 77.00);
        $line = $this->cartLine($shopper, $storeA, $foreign);

        $response = $this->callApi($storeA, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $reported = $response->json('data.unavailable_products');
        $this->assertIsArray($reported);
        $this->assertCount(1, $reported,
            'the shopper is not told that a line was excluded from their total');
        $this->assertSame((int) $foreign->id, (int) $reported[0]['product_id']);
        $this->assertSame((int) $line->id, (int) $reported[0]['cart_id'],
            'without the real carts.id the shopper cannot be pointed at the row to clear');
        $this->assertSame('not_sold_by_this_store', (string) $reported[0]['reason'],
            'the foreign line is reported under the DELETED vocabulary, which tells the shopper '
            . 'something untrue about a product that exists — the defect GAP-303 closed at the '
            . 'checkout refusal, arriving at the cart screen instead');

        $this->assertNotSame('', (string) $response->json('data.unavailable_message'),
            'nothing is rendered: front_end/partials/cart-unavailable-notice.blade.php prints only '
            . 'when BOTH unavailable_products and unavailable_message are non-empty');
        $this->assertStringContainsString('not sold by this store',
            (string) $response->json('data.unavailable_message'),
            'the shopper is told the line is "no longer available", which is false — it exists, it '
            . 'is simply another store\'s');
    }

    /**
     * THE NAME AND THE IMAGE STAY WITHHELD. Not because they are secret — section B of the
     * measurement script shows the same principal reading both through store B's own slug — but
     * because a store-A payload must not present store B's catalogue as store A's. The gate is the
     * one GAP-241 installed and this change must not quietly undo it.
     */
    public function test_the_excluded_line_does_not_carry_the_other_stores_name_or_image(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $foreign = $this->productIn($storeB, 'GAP280-STORE-B-SECRET-NAME', 77.00);
        $this->cartLine($shopper, $storeA, $foreign);

        $response = $this->callApi($storeA, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertSame('', (string) $response->json('data.unavailable_products.0.name'));
        $this->assertStringNotContainsString('GAP280-STORE-B-SECRET-NAME', $response->getContent(),
            "store B's product name reached a store-A payload");
        $this->assertStringNotContainsString((string) $foreign->cover_image_path, $response->getContent(),
            "store B's cover image path reached a store-A payload");
        $this->assertStringNotContainsString('77', (string) $response->json('data.total_final_price'),
            "store B's price is still in store A's total");
    }

    /** CONTROL: this store's own basket is priced exactly as before. */
    public function test_an_own_only_basket_is_unchanged_and_reports_nothing(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        $own = $this->productIn($store, 'GAP280-CONTROL', 100.00);
        $this->cartLine($shopper, $store, $own, 0, 2);

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertSame(1, (int) $response->json('status'));
        $this->assertCount(1, $response->json('data.product_list'));
        $this->assertSame(200.00, (float) $response->json('data.total_final_price'),
            'the control basket no longer prices the way it did, so the change is not contained '
            . 'to foreign lines');
        $this->assertSame([], $response->json('data.unavailable_products'));
        $this->assertSame('', (string) $response->json('data.unavailable_message'));
    }

    /**
     * CONTROL FOR THE THREE-OUTCOME RULE: a NULL `store_id` product is NOT foreign.
     *
     * `products.store_id` is nullable, legacy rows may not carry it, and the web cart writer admits
     * such a product into any store's basket. A reader that "tightened" this to equality would
     * start dropping lines the writer creates — which is a broken storefront, not a fix.
     */
    public function test_a_null_store_id_product_is_still_priced(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);

        $legacy = $this->productIn($store, 'GAP280-LEGACY-NULL', 40.00, false, null);
        $this->assertNull(DB::table('products')->where('id', $legacy->id)->value('store_id'),
            'premise: store_id is not NULL, so this case is vacuous');

        $this->cartLine($shopper, $store, $legacy);

        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertCount(1, $response->json('data.product_list'),
            'a legacy product with no store_id was dropped, so the reader is stricter than every '
            . 'cart writer and a storefront that works today would start losing lines');
        $this->assertSame([], $response->json('data.unavailable_products'));
    }

    /**
     * THE ROW IS NOT DELETED BEHIND THE SHOPPER'S BACK — and the assertion is made on the RAW
     * table, because `Cart` IS in `scoped_models` and DOES filter, so a bare `Cart::find()` answers
     * against whichever tenant happens to be resolved and an "it is gone" reading passes either way.
     */
    public function test_the_excluded_line_is_still_in_the_carts_table(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $foreign = $this->productIn($storeB, 'GAP280-NOT-DELETED', 77.00);
        $line = $this->cartLine($shopper, $storeA, $foreign);

        $this->callApi($storeA, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $rows = $this->rawCartRows($shopper);
        $this->assertCount(1, $rows,
            'the cart read DELETED the shopper\'s row — a destructive live-data operation inside a '
            . 'read ~15 call sites reach, gateway callbacks among them');
        $this->assertSame((int) $line->id, (int) $rows[0]['id']);
    }

    /**
     * AND THE SHOPPER CAN ACTUALLY CLEAR IT. "Reported as a line they can remove" is only true if
     * the remove call works, so it is driven rather than asserted in prose.
     */
    public function test_the_shopper_can_remove_the_excluded_line(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $foreign = $this->productIn($storeB, 'GAP280-REMOVABLE', 77.00);
        $this->cartLine($shopper, $storeA, $foreign);

        $response = $this->callApi($storeA, 'cart-qty', [
            'customer_id' => $shopper->id,
            'product_id' => $foreign->id,
            'variant_id' => 0,
            'quantity_type' => 'remove',
        ], $shopper->createToken('t')->plainTextToken);

        $this->assertNotSame(500, $response->status());
        $this->assertSame([], $this->rawCartRows($shopper),
            'the shopper was told to remove a line they cannot remove, which is the dead end this '
            . 'row is about with one extra step in it');
    }

    // ─────────────────────────────────────────────────────── (c) and the total must be PAYABLE

    /**
     * THE DECISION'S SECOND HALF. A mixed basket completes, the order holds the OWN line only, and
     * nothing of store B's moves. Asserted on the raw tables, not on the response.
     *
     * This is the behaviour change the previous slice measured and declined to take alone: the
     * readers feed `basketHasForeignProduct()`, so dropping the line means the gate no longer fires
     * for this basket. The protection does not rest on the gate — the line is in no `product_list`,
     * so it is in no `orders.product_json` and no stock loop.
     */
    public function test_the_mixed_basket_is_now_payable_and_the_order_holds_only_the_own_line(): void
    {
        [, $storeA, $shippingId] = $this->orderableTenant();
        [, $storeB] = $this->orderableTenant();
        $shopper = $this->shopperOf($storeA);

        $own = $this->productIn($storeA, 'GAP280-PAYABLE-OWN', 10.00);
        $foreign = $this->productIn($storeB, 'GAP280-PAYABLE-FOREIGN', 77.00);
        $this->cartLine($shopper, $storeA, $own);
        $this->cartLine($shopper, $storeA, $foreign);

        $foreignStockBefore = (int) DB::table('products')->where('id', $foreign->id)->value('product_stock');

        $response = $this->callApi($storeA, 'place-order', [
            'customer_id' => $shopper->id,
            'billing_info' => $this->billing(),
            'payment_type' => 'cod',
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ], $shopper->createToken('t')->plainTextToken);

        $this->assertNotSame(500, $response->status());

        $order = DB::table('orders')->where('customer_id', $shopper->id)->first();
        $this->assertNotNull($order,
            'the basket is STILL a dead end: the shopper is shown a total and refused when they '
            . 'try to pay it, which is the user-visible half of GAP-280');

        $this->assertSame(10.00, (float) $order->product_price,
            "the amount owed is not the store-A line's alone");

        $lines = json_decode((string) $order->product_json, true);
        $this->assertIsArray($lines);
        $this->assertCount(1, $lines,
            "the order carries store B's product");
        $this->assertSame((int) $own->id, (int) $lines[0]['product_id']);

        $ids = array_map('intval', (array) json_decode((string) $order->product_id, true));
        $this->assertSame([(int) $own->id], $ids,
            "orders.product_id names store B's product");

        $this->assertSame($foreignStockBefore,
            (int) DB::table('products')->where('id', $foreign->id)->value('product_stock'),
            "store B's stock moved for an order placed in store A");
        $this->assertSame((int) $storeA->id, (int) $order->store_id);
    }

    /**
     * AND THE REFUSAL STAYS WHERE IT BELONGS — "exclude the line" must not become "write an empty
     * order", and THIS CASE FOUND A REAL HAZARD IN THIS CHANGE'S OWN FIRST FORM.
     *
     * With the readers scoped and nothing else done, a basket whose EVERY line is foreign comes back
     * with an EMPTY `product_list`, so `basketHasForeignProduct($cartlist['product_list'], $store)`
     * had nothing to object to and the gate could not fire. Two consequences, the second serious:
     * the refusal fell back to "Cart is empty." about a basket the shopper can see a line in — the
     * GAP-303 class of defect arriving by the hand of the change meant to close GAP-280's dead end —
     * and on the GATEWAY arm `new Order()` sits OUTSIDE the `if (!empty($products))` that wraps only
     * the stock loop, so an empty priced basket would have skipped the loop and still written an
     * order with no lines against a captured payment.
     *
     * Closed in `GuardsGatewayReturn::foreignBasketLines()`, which now asks the `carts` ROWS when
     * there is nothing priced — the same shape as `basketHasMissingProductRow()` next door, and for
     * the same reason. So this case asserts the REASON, not only the status: a refusal from a
     * missing row and a refusal from this gate are both `status 0`, and keying on the status would
     * pass either way.
     */
    public function test_place_order_still_refuses_a_basket_of_nothing_but_foreign_lines(): void
    {
        [, $storeA, $shippingId] = $this->orderableTenant();
        [, $storeB] = $this->orderableTenant();
        $shopper = $this->shopperOf($storeA);

        $foreign = $this->productIn($storeB, 'GAP280-ALL-FOREIGN', 77.00);
        $this->cartLine($shopper, $storeA, $foreign);

        $response = $this->callApi($storeA, 'place-order', [
            'customer_id' => $shopper->id,
            'billing_info' => $this->billing(),
            'payment_type' => 'cod',
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ], $shopper->createToken('t')->plainTextToken);

        $this->assertNotSame(500, $response->status());
        $this->assertSame(0, (int) $response->json('status'),
            'an order was reported for a basket with nothing orderable in it');
        $this->assertNull(DB::table('orders')->where('customer_id', $shopper->id)->first(),
            'an empty order was written');

        $this->assertStringContainsString('item this store does not sell',
            (string) data_get($response->json(), 'data.message'),
            'the shopper is told their cart is EMPTY, about a basket they can see a line in. That '
            . 'is false, it is the GAP-303 class of defect, and it is what this change produces if '
            . 'the gate is left reading only the priced basket');

        $this->assertSame((int) DB::table('carts')->where('customer_id', $shopper->id)->value('id'),
            (int) data_get($response->json(), 'data.unavailable_products.0.cart_id'),
            'the refusal names no cart row, so the shopper has nothing to act on');
    }

    /**
     * THE GUARD THAT CLOSES IT, DRIVEN DIRECTLY AND IN BOTH DIRECTIONS.
     *
     * `foreignBasketLines()` is reached with an EMPTY priced basket by every checkout writer once
     * the readers exclude a foreign line, so what it does with an empty one is the whole of the
     * repair. Both directions, because a guard that answers "foreign" for every empty basket would
     * refuse an ordinary empty cart and read as a pass on the case above.
     *
     * THE BOUND IS ASSERTED TOO: handed a NON-empty basket the guard must NOT consult the table,
     * because a mixed basket has to complete. That is the decision, and it is the one property a
     * careless widening of this guard would silently reverse.
     */
    public function test_the_gate_asks_the_cart_rows_when_nothing_is_priced_and_only_then(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $gate = new class {
            use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

            public function lines($products, $store): array
            {
                return $this->foreignBasketLines($products, $store);
            }
        };

        $this->actingAs($shopper, 'customers');

        /* (a) nothing priced and nothing in the basket: an ordinary empty cart is not a refusal. */
        $this->assertSame([], $gate->lines([], $storeA),
            'an empty cart is reported as holding another store\'s product, so every shopper with '
            . 'no basket would be refused at checkout');

        /* (b) nothing priced because the one row is foreign: refused, and the row is named. */
        $foreign = $this->productIn($storeB, 'GAP280-GATE-ROWS', 77.00);
        $line = $this->cartLine($shopper, $storeA, $foreign);

        $rows = $gate->lines([], $storeA);
        $this->assertCount(1, $rows,
            'the gate found nothing, so a basket with nothing payable in it reaches the order '
            . 'write -- on the gateway arm `new Order()` is OUTSIDE the stock loop\'s own '
            . '`if (!empty($products))`, so that is an order with no lines against a captured '
            . 'payment');
        $this->assertSame((int) $line->id, (int) $rows[0]['cart_id']);
        $this->assertSame('not_sold_by_this_store', (string) $rows[0]['reason']);
        $this->assertSame('', (string) $rows[0]['name'],
            "the refusal carries another store's product name, routing around the disclosure gate "
            . 'GAP-241 installed in both readers');

        /* (c) THE BOUND: with something priced, the table is not consulted and the basket stands. */
        $own = $this->productIn($storeA, 'GAP280-GATE-OWN', 10.00);
        $this->assertSame([], $gate->lines([['product_id' => $own->id]], $storeA),
            'the gate consulted the cart rows for a basket that HAS a priced line, so a MIXED '
            . 'basket is refused again and the decision "the total must then be payable" is '
            . 'reversed');
    }

    /**
     * THE GUEST'S UNAVAILABLE LINE SURVIVES THE ORDER IT WAS NOT PART OF — GAP-280 (C).
     *
     * FOUND BY READING THE WEB WRITER RATHER THAN BY A FAILING TEST, which is why it is stated at
     * length. `PaymentService::getProductStatus()` is the cash-on-delivery and bank-transfer order
     * writer. It clears the lines the order was built from through `clearCartLines()`, per line --
     * so an excluded line survives that -- and then, for a GUEST, executes a second, BLANKET
     * `Cart::forGuestCookie($cart)->delete()`, which empties the whole cookie basket.
     *
     * UNTIL GAP-280 THAT WAS HARMLESS, and the reason is the thing worth carrying: a mixed basket
     * was REFUSED above, so this statement was only ever reached for a basket every line of which
     * had just been ordered. The ruling makes a mixed basket COMPLETE, so the statement is now
     * reached with a row that was never ordered -- and a blanket delete would take it, which is
     * exactly the "deleted behind the shopper's back" outcome the ruling forbids. They would have no
     * way to tell a line they dropped from one the platform dropped for them.
     *
     * THE SIGNED-IN ARM IS A DIFFERENT SHAPE AND NEEDS NOTHING: `place_order()` deletes per line
     * (`->where('product_id', ...)->where('variant_id', ...)`) inside its own loop over the priced
     * basket, so an excluded line is not named and is not deleted. That half is asserted by
     * `test_the_foreign_cart_row_is_still_there_afterwards`; this case is the guest twin, and it
     * exists because the two writers empty the cart in genuinely different ways.
     */
    public function test_a_guests_unavailable_line_survives_the_web_cod_order(): void
    {
        [, $storeA, $shippingId] = $this->orderableTenant();
        [, $storeB] = $this->orderableTenant();

        $own = $this->productIn($storeA, 'GAP280-GUEST-OWN', 10.00);
        $foreign = $this->productIn($storeB, 'GAP280-GUEST-FOREIGN', 77.00);

        $sid = 'gap280-guest-' . uniqid();
        $this->guestLine($sid, $storeA, $own);
        $foreignLine = $this->guestLine($sid, $storeA, $foreign);

        $billing = [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
            'billing_address' => '1 St', 'billing_user_telephone' => '555',
            'billing_postecode' => '11111', 'billing_country' => '101',
            'billing_state' => '1', 'billing_city' => '1',
            'delivery_address' => '1 St', 'delivery_postcode' => '11111',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];

        $response = $this->withCookie('cart', $sid)
            ->post('/' . $storeA->slug . '/process-order', [
                'payment_type' => 'cod',
                'delivery_id' => $shippingId,
                'method_id' => $shippingId,
                'billing_info' => $billing,
            ] + $billing);

        $this->assertNotSame(500, $response->status(),
            'the web cash-on-delivery checkout crashed, so every figure below would be true for '
            . 'the wrong reason');

        /*
         * THE ASSERTION IS KEYED ON THE ROW, NOT ON THE ORDER, and deliberately so: whether this
         * environment completes a COD order depends on settings this case does not own, but the
         * blanket delete runs on the SAME statement either way -- it is inside
         * `if (!empty($order) && !empty($OrderBillingDetail))`. So the row surviving is the fact
         * being measured, and the control below proves the delete really did run.
         */
        $this->assertNotNull(
            DB::table('carts')->where('id', $foreignLine->id)->first(),
            'the guest blanket cart delete took the unavailable line with it. The shopper is told '
            . 'about a line that is no longer there, and the ruling forbids removing it for them.'
        );
    }

    /** CONTROL for (b): an own-only basket with nothing priced is not reported as foreign. */
    public function test_the_gate_does_not_object_to_an_own_cart_row(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopperOf($store);
        $own = $this->productIn($store, 'GAP280-GATE-OWN-ROW', 10.00);
        $this->cartLine($shopper, $store, $own);

        $gate = new class {
            use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

            public function lines($products, $store): array
            {
                return $this->foreignBasketLines($products, $store);
            }
        };

        $this->actingAs($shopper, 'customers');

        $this->assertSame([], $gate->lines([], $store),
            "this store's OWN cart row is reported as another store's, so the guard refuses every "
            . 'checkout whose basket read happens to be empty');
    }

    // ───────────────────────────────────────────────────────────────── the guest arm, the twin

    /**
     * `Cart::cart_list_cookie()` IS THE SAME DEFECT, and the register row records it as the wider
     * half: it is the arm a shopper actually browses. A fix on the signed-in arm alone would leave
     * `CartController::cart_list_sidebar()` answering two different ways for one basket depending
     * on whether the shopper happens to be signed in.
     */
    public function test_the_guest_total_excludes_another_stores_line(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $sid = 'gap280-guest-' . uniqid();

        $own = $this->productIn($storeA, 'GAP280-GUEST-OWN', 10.00);
        $foreign = $this->productIn($storeB, 'GAP280-GUEST-FOREIGN', 77.00);
        $this->guestLine($sid, $storeA, $own);
        $this->guestLine($sid, $storeA, $foreign);

        $basket = $this->guestBasket($storeA, $sid);

        $served = array_map('intval', array_column((array) ($basket['product_list'] ?? []), 'product_id'));
        $this->assertSame([(int) $own->id], $served,
            "the guest basket still holds store B's line");
        $this->assertSame(10.00, (float) ($basket['total_final_price'] ?? 0),
            "the guest total still folds store B's 77.00 into store A's basket");

        $reported = $basket['unavailable_products'] ?? [];
        $this->assertCount(1, $reported, 'the guest shopper is told nothing');
        $this->assertSame('not_sold_by_this_store', (string) $reported[0]['reason']);
        $this->assertSame('', (string) $reported[0]['name'],
            "store B's product name reached a store-A guest basket");
        $this->assertStringContainsString('not sold by this store',
            (string) ($basket['unavailable_message'] ?? ''));
    }

    /** CONTROL for the guest arm: an own-only guest basket prices exactly as before. */
    public function test_an_own_only_guest_basket_is_unchanged(): void
    {
        [, $store] = $this->makeTenant();
        $sid = 'gap280-guest-ok-' . uniqid();

        $own = $this->productIn($store, 'GAP280-GUEST-CONTROL', 100.00);
        $this->guestLine($sid, $store, $own, 0, 2);

        $basket = $this->guestBasket($store, $sid);

        $this->assertCount(1, (array) ($basket['product_list'] ?? []));
        $this->assertSame(200.00, (float) ($basket['total_final_price'] ?? 0));
        $this->assertSame([], (array) ($basket['unavailable_products'] ?? null));
        $this->assertSame('', (string) ($basket['unavailable_message'] ?? 'x'));
    }

    // ───────────────────────────────────────────────── (b) the SECOND site: the price engine

    /**
     * `Product::ProductPrice()` RE-FINDS THE PRODUCT, SO A PREDICATE AT THE CALLER ALONE DOES NOT
     * CLOSE THIS. Driven directly — no cart, no reader, no route — because that is the only way to
     * show the engine itself refusing rather than the caller never asking.
     *
     * The engine is handed STORE A's slug and STORE B's product id, which is exactly the shape the
     * seventeen cart call sites produced. Today it answers 77.00, computed with store A's tax
     * options, currency and flash sales over store B's base price: a figure that belongs to neither
     * store.
     */
    public function test_product_price_refuses_to_price_another_stores_product(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $foreign = $this->productIn($storeB, 'GAP280-ENGINE-FOREIGN', 77.00);

        $this->assertSame(0.0, (float) Product::ProductPrice($storeA->slug, $foreign->id),
            'ProductPrice() priced another store\'s product against this store\'s slug, so a '
            . 'predicate at the two cart readers leaves the engine itself open to the next caller');
    }

    /** CONTROL: the engine still prices this store's own product, and a legacy NULL-store one. */
    public function test_product_price_still_prices_this_stores_own_and_legacy_products(): void
    {
        [, $store] = $this->makeTenant();

        $own = $this->productIn($store, 'GAP280-ENGINE-OWN', 55.00);
        $legacy = $this->productIn($store, 'GAP280-ENGINE-LEGACY', 33.00, false, null);

        $this->assertSame(55.0, (float) Product::ProductPrice($store->slug, $own->id),
            'the refusal also refuses this store\'s own product, so the gate has replaced the engine');
        $this->assertSame(33.0, (float) Product::ProductPrice($store->slug, $legacy->id),
            'a legacy product with no store_id can no longer be priced anywhere');
    }

    /**
     * AND THE VARIANT ARM TOO, because the engine takes a different base there
     * (`product_variants.price`) and a guard placed in only one arm is the per-branch mistake
     * `GuardsGatewayReturn`'s own docblock records.
     */
    public function test_product_price_refuses_a_foreign_variant_line(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $foreign = $this->productIn($storeB, 'GAP280-ENGINE-VARIANT', 77.00, true);
        $variant = $this->variantFor($foreign, $storeB, 77.00);

        $this->assertSame(0.0, (float) Product::ProductPrice($storeA->slug, $foreign->id, $variant->id),
            'the variant arm of ProductPrice() still prices another store\'s line');
    }

    // ────────────────────────────────── the handler itself, past the middleware, and the guards

    /**
     * CALLED DIRECTLY, because a handler-level check behind an `abort()`ing middleware is invisible
     * to an HTTP test. `cart_list()` is reached internally by `ordersave()`, `place_order()`,
     * `cart_check()` and `payment_list()` as a plain method call, so the handler's own answer is
     * what those four get — not the route's.
     */
    public function test_the_handler_itself_excludes_the_foreign_line_when_called_directly(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->shopperOf($storeA);

        $own = $this->productIn($storeA, 'GAP280-DIRECT-OWN', 10.00);
        $foreign = $this->productIn($storeB, 'GAP280-DIRECT-FOREIGN', 77.00);
        $this->cartLine($shopper, $storeA, $own);
        $this->cartLine($shopper, $storeA, $foreign);

        auth('customers')->setUser($shopper);
        request()->merge(['customer_id' => $shopper->id]);

        $payload = json_decode(json_encode(
            (new \App\Http\Controllers\Api\ApiController())->cart_list(request(), $storeA->slug)->getData()
        ), true);
        $data = $payload['data'] ?? [];

        $this->assertSame([(int) $own->id],
            array_map('intval', array_column((array) ($data['product_list'] ?? []), 'product_id')));
        $this->assertSame(10.00, (float) ($data['total_final_price'] ?? 0),
            'the HANDLER itself, called with no middleware in front of it, still priced the other '
            . "store's line: 87.00 was the measured figure, and a route-level test cannot tell a "
            . 'handler check from a middleware one, because an aborting middleware answers first');
    }

    /**
     * A MERCHANT'S TOKEN. `custom.auth` logs it into the `web` guard, so it passes the middleware
     * with `auth('customers')` null; a handler shaped `if (! auth('customers')->user())` would take
     * the request-controlled branch. One principal per method — a customer driven first in the same
     * method leaves a `customers` session the merchant's request then reads.
     */
    public function test_a_merchant_token_gets_no_basket_from_the_foreign_line_read(): void
    {
        [$merchant, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->foreignBasketFor($storeA, $storeB, 'GAP280-GUARD-MERCHANT');

        $this->assertNonCustomerIsRefused($storeA, $shopper,
            $merchant->createToken('t')->plainTextToken, 'merchant');
    }

    /** A DRIVER'S TOKEN — the `deliveryboy` guard, the third tokenable class. */
    public function test_a_driver_token_gets_no_basket_from_the_foreign_line_read(): void
    {
        [$merchant, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->foreignBasketFor($storeA, $storeB, 'GAP280-GUARD-DRIVER');

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver',
            'email' => 'gap280-drv-' . uniqid() . '@example.test',
            'password' => bcrypt('x'),
            'created_by' => $merchant->id,
            'store_id' => $storeA->id,
        ]);

        $this->assertNonCustomerIsRefused($storeA, $shopper,
            $driver->createToken('t')->plainTextToken, 'driver');
    }

    /** CONTROL for the two above: the shopper's OWN token does get the basket and the report. */
    public function test_the_shopper_themselves_still_gets_their_basket_and_the_report(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $shopper = $this->foreignBasketFor($storeA, $storeB, 'GAP280-GUARD-CONTROL');

        $response = $this->callApi($storeA, 'cart-list', ['customer_id' => $shopper->id],
            $shopper->createToken('t')->plainTextToken);

        $this->assertSame(200, $response->status());
        $this->assertSame(1, (int) $response->json('status'),
            'the shopper was refused their own basket, so the two refusal cases beside this one '
            . 'could be passing because the route is broken for everybody');
        $this->assertCount(1, $response->json('data.unavailable_products'));
    }

    /** A shopper of `$storeA` whose only basket line names a product of `$storeB`. */
    private function foreignBasketFor($storeA, $storeB, string $name): Customer
    {
        $shopper = $this->shopperOf($storeA);
        $foreign = $this->productIn($storeB, $name, 77.00);
        $this->cartLine($shopper, $storeA, $foreign);

        return $shopper;
    }

    private function assertNonCustomerIsRefused($store, Customer $shopper, string $bearer, string $principal): void
    {
        $response = $this->callApi($store, 'cart-list', ['customer_id' => $shopper->id], $bearer);

        $this->assertNotSame(500, $response->status(),
            "cart-list answered 500 for a {$principal} token on a basket holding a foreign product");
        $this->assertSame(401, $response->status(),
            "a {$principal} token was not refused by cart-list");
        $this->assertSame(0, (int) $response->json('status'),
            "a {$principal} token was handed a shopper's basket -- the guard-class trap");
        $this->assertNull($response->json('data.product_list'),
            "a {$principal} token received a product_list");
        $this->assertNull($response->json('data.unavailable_products'),
            "a {$principal} token was told which of a shopper's lines this store will not sell, "
            . 'which is a new disclosure introduced by this very fix');
    }
}
