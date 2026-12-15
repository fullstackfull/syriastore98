<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * GAP-280 (B) — THE REFUSAL MUST NAME THE LINE.
 * =============================================================================================
 *
 * THE DECISION THIS ENACTED, AND THE ONE THAT HAS SINCE BEEN TAKEN. GAP-280's measurement
 * (`tests/Support/Security/bin/measure-foreign-product-cart-read.php`) offered two remedies.
 * (A) scope the cart readers so the foreign line is DROPPED — which works, unifies the defect with
 * GAP-241, and was measured to turn a refused mixed basket into a COMPLETED order with the
 * shopper's own stock moving 50 -> 48, because the readers feed `basketHasForeignProduct()` its
 * input. That is a payments behaviour change and it went to the owner. (B), enacted here first, is
 * the half that was not a decision: KEEP THE REFUSAL AS IT IS AND MAKE IT SAY WHICH LINE.
 *
 * **(A) HAS NOW BEEN DECIDED AND IS IMPLEMENTED — GAP-280 (C).** The ruling is that a line whose
 * product does not belong to the slug-resolved store is EXCLUDED from the basket total and reported
 * to the shopper as an unavailable line they can remove, and that the remaining total must then be
 * PAYABLE. So the sentence this header used to carry — "nothing about what is refused moves" — is
 * no longer true and is the reason these cases were rewritten rather than left to rot:
 *
 *   * A MIXED BASKET IS NO LONGER REFUSED. Its own line is priced, ordered and decremented, and the
 *     foreign line is reported in `unavailable_products` with the `carts.id` the shopper can remove
 *     it by. `test_a_mixed_basket_now_completes_for_its_own_line` states that here, in the file
 *     whose header used to promise the opposite, so the two cannot drift apart.
 *   * THE REFUSAL SURVIVES FOR A BASKET WITH NOTHING PAYABLE IN IT, which is where (B)'s work still
 *     matters, and every "names the line" case below now drives that basket.
 *   * THE NAME IS WITHHELD ON THAT PATH, and the change of assertion is the honest consequence
 *     rather than a relaxation. With every line excluded the priced basket is empty, so the guard
 *     reads the `carts` ROWS instead (`GuardsGatewayReturn::foreignCartRowsOf()`), and `carts`
 *     carries no product name — reading one from the foreign `products` row would put another
 *     store's catalogue text in this store's refusal, which is the gate GAP-241 installed in both
 *     readers. `foreignBasketRefusal()` already had the nameless wording for exactly this case. So
 *     the line is identified by its `cart_id` and `product_id`, which is what the shopper's client
 *     needs in order to remove it, and the cases assert those instead of the name.
 *
 * ---------------------------------------------------------------------------------------------
 * WHAT WAS WRONG WITH THE THREE REFUSALS, measured. CITED BY METHOD, NOT BY LINE: the three line
 * numbers these sites held went stale FOUR TIMES while this task was being done, every time
 * because of an edit made higher in the same 10,000-line file -- twice by the change that was
 * citing them. CLAUDE.md §3 names the hazard; a method name is simply immune to it:
 *
 *     place_order()    error(['message' => __('Product not found .')])
 *     payment_sheet()  error(['message' => __('Your cart contains an item this store does not sell.')])
 *     ordersave()      error(['message' => 'Product not found .'])
 *
 *   * TWO OF THE THREE ARE ACTIVELY MISLEADING. "Product not found ." is what this codebase says
 *     when a product does not exist. Here it exists and is simply not this store's, so the shopper
 *     is told something false about a basket they can see, and a merchant reading a support ticket
 *     is sent looking for a deleted product.
 *   * NONE OF THE THREE NAMES A LINE, which is the dead end: the shopper is shown a total they
 *     cannot pay and given no way to find the line at fault.
 *   * `ordersave`'s IS NOT WRAPPED IN `__()` at all — a bare English literal on a bilingual
 *     storefront. Pinned below by driving the Arabic locale.
 *
 * THE NAMES COST NOTHING AND DISCLOSE NOTHING NEW. `$products` here IS
 * `$cartlist['product_list']`, which the same handler produced moments earlier and which already
 * carries each line's `name` — so naming them is echoing back a field from the caller's own
 * payload, with no extra query and no new channel. Measured separately: those names are already
 * served to the same token holder through the store's own slug on `product-detail`.
 *
 * THE SUBSTRING `item this store does not sell` IS LOAD-BEARING AND IS KEPT. Eight assertions in
 * `ForeignProductCartChainTest` match on it, including the gateway arm this workstream must not
 * edit. A premise case below pins it at all three sites, so the wording can grow but not drift
 * away from the suite that depends on it.
 */
class ForeignBasketRefusalNamesTheLineTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $planId = DB::table('plans')->insertGetId([
            'name' => 'g280b-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$merchant->fresh(), $store, $shippingId];
    }

    private function productIn($store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name, 'slug' => 'g280b-' . uniqid(), 'description' => 'x',
            'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1, 'price' => '10.00', 'sale_price' => '10.00',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function shopperOf($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'A',
            'email' => 'g280b-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $store->id,
            'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function line($store, Product $product, Customer $customer): Cart
    {
        return Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 0, 'store_id' => $store->id,
        ]);
    }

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

    /** A store-A basket holding one of store A's products and one of store B's. */
    private function mixedBasket(): array
    {
        [, $storeA, $shippingId] = $this->tenant();
        [, $storeB] = $this->tenant();

        $shopper = $this->shopperOf($storeA);
        $own = $this->productIn($storeA, 'G280B-OWN-ITEM');
        $foreign = $this->productIn($storeB, 'G280B-FOREIGN-ITEM');

        $this->line($storeA, $own, $shopper);
        $foreignLine = $this->line($storeA, $foreign, $shopper);

        return [$storeA, $shopper, $own, $foreign, $foreignLine, $shippingId];
    }

    /**
     * A store-A basket holding NOTHING BUT store B's product — GAP-280 (C).
     *
     * THE BASKET THE REFUSAL STILL EXISTS FOR. Since the readers exclude a foreign line, this is the
     * only shape that still reaches a refusal: there is nothing payable left, so "the total must
     * then be payable" cannot be satisfied and the handler must say so. A MIXED basket completes,
     * which is what {@see test_a_mixed_basket_now_completes_for_its_own_line} pins.
     */
    private function allForeignBasket(): array
    {
        [, $storeA, $shippingId] = $this->tenant();
        [, $storeB] = $this->tenant();

        $shopper = $this->shopperOf($storeA);
        $foreign = $this->productIn($storeB, 'G280B-FOREIGN-ITEM');
        $foreignLine = $this->line($storeA, $foreign, $shopper);

        return [$storeA, $shopper, null, $foreign, $foreignLine, $shippingId];
    }

    private function hit($store, string $path, Customer $shopper, array $extra = [])
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t' . uniqid())->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $path, $extra + [
            'customer_id' => $shopper->id,
            'billing_info' => $this->billing(),
            'payment_type' => 'cod',
        ]);
    }

    // ────────────────────────────────────────────────────────────────── it names the line

    public function test_place_order_names_the_line_it_refuses(): void
    {
        [$storeA, $shopper, , $foreign, $foreignLine, $shippingId] = $this->allForeignBasket();

        $response = $this->hit($storeA, 'place-order', $shopper, [
            'delivery_id' => $shippingId, 'method_id' => $shippingId,
        ]);

        $message = (string) ($response->json('data.message') ?? '');

        $this->assertSame(0, (int) $response->json('status'),
            'a basket with nothing payable in it was accepted');
        $this->assertStringNotContainsString('Product not found', $message,
            'place-order still says "Product not found ." about a product that exists, which sends '
            . 'the shopper and the merchant looking for a deletion that never happened');
        $this->assertStringContainsString('item this store does not sell', $message,
            'the refusal says something other than what is wrong. "Cart is empty." is the sentence '
            . 'this branch produces when the question is not asked, and it is false about a basket '
            . 'the shopper can see a line in -- GAP-303\'s class, arriving by way of GAP-280\'s own '
            . 'fix. Observed: ' . $message);

        $flagged = $response->json('data.unavailable_products');
        $this->assertIsArray($flagged, 'the refusal carries no structured data for a client to act on');
        $this->assertCount(1, $flagged);
        $this->assertSame((int) $foreign->id, (int) $flagged[0]['product_id']);
        $this->assertSame((int) $foreignLine->id, (int) $flagged[0]['cart_id'],
            'the refusal names no cart row, so the shopper cannot remove the line it is about');
        $this->assertSame('', trim((string) ($flagged[0]['name'] ?? '')),
            "the refusal carries another store's product name, which is the disclosure gate "
            . 'GAP-241 installed in both readers being routed around by the guard that replaced '
            . 'them on this path');

        /* AND NOTHING ABOUT THE REFUSAL ITSELF MOVED. */
        $this->assertNull(DB::table('orders')->where('customer_id', $shopper->id)->first(),
            'an order was written, so (B) changed what is refused');
        $this->assertSame(50, (int) DB::table('products')->where('id', $foreign->id)->value('product_stock'),
            "another merchant's stock moved");
    }

    public function test_order_save_names_the_line_and_is_translated(): void
    {
        [$storeA, $shopper, , , $foreignLine, $shippingId] = $this->allForeignBasket();

        $response = $this->hit($storeA, 'order-save', $shopper, [
            'delivery_id' => $shippingId, 'method_id' => $shippingId,
        ]);

        $message = (string) ($response->json('data.message') ?? '');

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertStringContainsString('item this store does not sell', $message,
            'Observed: ' . $message);
        $this->assertStringNotContainsString('Product not found', $message);
        $this->assertSame((int) $foreignLine->id,
            (int) data_get($response->json(), 'data.unavailable_products.0.cart_id'));
        $this->assertNull(DB::table('orders')->where('customer_id', $shopper->id)->first());

        /*
         * AND IT GOES THROUGH `__()`. `ordersave`'s refusal was a bare English literal with no
         * translation call at all, on a bilingual storefront. Driven by locale rather than by
         * reading the source, because a `__()` around an undeclared key returns the key and would
         * look identical.
         */
        app()->setLocale('ar');
        $arabicNamed = __('Your cart contains an item this store does not sell: :products', ['products' => 'X']);
        $arabicNameless = __('Your cart contains an item this store does not sell.');
        app()->setLocale('en');

        $this->assertStringNotContainsString('Your cart contains', $arabicNamed,
            'the NAMED refusal key is not declared in the Arabic catalogue, so an Arabic shopper '
            . 'reads English');

        /*
         * BOTH WORDINGS, because GAP-280 (C) changed WHICH ONE this path reaches. With every line
         * excluded there is no name to join in, so `foreignBasketRefusal()` falls back to the
         * nameless sentence -- a DIFFERENT catalogue key, and one this case did not cover. A key
         * that is merely absent returns its own English text, so the only way to tell is to drive
         * the locale.
         */
        $this->assertStringNotContainsString('Your cart contains', $arabicNameless,
            'the NAMELESS refusal key is not declared in the Arabic catalogue, and it is the one '
            . 'an all-foreign basket now reaches, so an Arabic shopper reads English');
    }

    public function test_payment_sheet_names_the_line_it_refuses(): void
    {
        [$storeA, $shopper, , , $foreignLine, ] = $this->allForeignBasket();

        $response = $this->hit($storeA, 'payment-sheet', $shopper);

        $message = (string) ($response->json('data.message') ?? '');

        $this->assertSame(0, (int) $response->json('status'));
        $this->assertStringContainsString('item this store does not sell', $message,
            'payment-sheet refuses with something other than the reason. Observed: ' . $message);
        $this->assertIsArray($response->json('data.unavailable_products'));
        $this->assertSame((int) $foreignLine->id,
            (int) data_get($response->json(), 'data.unavailable_products.0.cart_id'),
            'payment-sheet refuses without naming the line');
    }

    /**
     * THE PREMISE THE REST OF THE SUITE DEPENDS ON. Eight assertions in
     * `ForeignProductCartChainTest` match `item this store does not sell` as a SUBSTRING, including
     * on the gateway arm this workstream must not edit. The wording may grow; it may not drift away
     * from them.
     */
    public function test_all_three_refusals_keep_the_substring_the_suite_matches(): void
    {
        foreach (['place-order', 'order-save', 'payment-sheet'] as $path) {
            [$storeA, $shopper, , , , $shippingId] = $this->allForeignBasket();

            $response = $this->hit($storeA, $path, $shopper, [
                'delivery_id' => $shippingId, 'method_id' => $shippingId,
            ]);

            $this->assertStringContainsString(
                'item this store does not sell',
                (string) ($response->json('data.message') ?? ''),
                $path . ' no longer contains the substring eight assertions in '
                . 'ForeignProductCartChainTest match on'
            );
        }
    }

    /**
     * A MIXED BASKET NOW COMPLETES FOR ITS OWN LINE — GAP-280 (C), stated in this file on purpose.
     *
     * THIS FILE'S HEADER USED TO PROMISE THE OPPOSITE, so the ruling is pinned here rather than only
     * where it is implemented: a reader who trusts the header is reading a case that contradicts it
     * on the next screen, and one of the two has to be wrong in CI rather than in a review.
     *
     * The security half is asserted in the same breath, because "completes" must not become
     * "completes with the foreign line in it": no order line may name the foreign product, its stock
     * must not move, and its `carts` row must SURVIVE -- the ruling forbids deleting it behind the
     * shopper's back, and the row is what they remove it by.
     */
    public function test_a_mixed_basket_now_completes_for_its_own_line(): void
    {
        [$storeA, $shopper, $own, $foreign, $foreignLine, $shippingId] = $this->mixedBasket();

        $response = $this->hit($storeA, 'place-order', $shopper, [
            'delivery_id' => $shippingId, 'method_id' => $shippingId,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'a mixed basket is still refused, so the shopper is shown a total they cannot pay and '
            . 'GAP-280 (C) is not implemented. Observed: ' . $response->getContent());

        $order = DB::table('orders')->where('customer_id', $shopper->id)->first();
        $this->assertNotNull($order, 'no order was written for the line that was payable');

        $this->assertStringContainsString((string) $own->id, (string) $order->product_id,
            'the order holds no line for this store\'s own product');
        $this->assertStringNotContainsString('"' . $foreign->id . '"', (string) $order->product_id,
            'the order holds a line naming another merchant\'s product');

        $this->assertSame(50, (int) DB::table('products')->where('id', $foreign->id)->value('product_stock'),
            "another merchant's stock moved through this store's checkout");

        $this->assertNotNull(DB::table('carts')->where('id', $foreignLine->id)->first(),
            'the unavailable line was deleted behind the shopper\'s back; the ruling says they are '
            . 'told about it and left able to remove it');
    }

    /** CONTROL: a basket of only this store's products still orders, so the refusal is targeted. */
    public function test_a_clean_basket_still_orders(): void
    {
        [, $storeA, $shippingId] = $this->tenant();
        $shopper = $this->shopperOf($storeA);
        $this->line($storeA, $this->productIn($storeA, 'G280B-CLEAN'), $shopper);

        $response = $this->hit($storeA, 'place-order', $shopper, [
            'delivery_id' => $shippingId, 'method_id' => $shippingId,
        ]);

        $this->assertSame(1, (int) $response->json('status'),
            'a clean basket is now refused, so the refusal has stopped being targeted');
        $this->assertNotNull(DB::table('orders')->where('customer_id', $shopper->id)->first());
    }
}
