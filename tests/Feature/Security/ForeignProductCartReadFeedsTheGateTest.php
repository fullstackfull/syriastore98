<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * GAP-280 — THE CHECKOUT GATE'S RULE, AND THE CONTRACT THAT REPLACED ITS COUPLING.
 * =============================================================================================
 *
 * THIS FILE'S FIRST CASE WAS REPLACED, NOT WEAKENED AND NOT DELETED, AND IT ASKED TO BE.
 *
 * It used to assert that the cart read STILL HANDS a foreign line to the checkout gate — the
 * coupling `basketHasForeignProduct($cartlist['product_list'], $store)` creates — as a tripwire so
 * that scoping the readers could not be done quietly. Its own failure message set the terms:
 * *"If that is now the intended behaviour, the owner has decided it and this test should be
 * replaced by one asserting the new contract — not deleted."* It has been, by the integrator under
 * delegated product authority, and the replacement asserts BOTH halves rather than one:
 *
 *   1. the reader no longer puts a foreign line in `product_list` (the new contract), and
 *   2. the gate still refuses one when it IS handed one (the protection did not move, it was
 *      pre-empted) — which is strictly more than the old case, whose only claim was (1) inverted.
 *
 * ---------------------------------------------------------------------------------------------
 * WHAT CHANGED AND WHY, since this file is where somebody will come looking.
 *
 * Scoping the readers' line lookup makes a foreign product fall into the stale-line structure
 * GAP-241 installed: excluded from the priced basket, reported to the shopper through
 * `unavailable_products`, total recomputed. It was implemented, measured and REVERTED once, because
 * the readers FEED THE CHECKOUT GATE, so dropping the line empties the gate's input and a MIXED
 * basket COMPLETES where it was refused. MEASURED then on
 * `POST {storeA}/get-payment-paiementpro` with a guest cookie basket: one OWN line plus one FOREIGN
 * line wrote an order and moved the shopper's own stock 50 -> 48, where the unchanged code refused
 * it with "item this store does not sell" and wrote none. **That is now the INTENDED behaviour** —
 * GAP-280's decision is that the foreign line is excluded from the total and reported as removable,
 * and that *the total must then be payable*, so a basket whose remaining lines are all this store's
 * must complete.
 *
 * AND THE CROSS-TENANT PROTECTION NEVER RESTED ON THE GATE, which is why the change is affordable:
 * the measurement recorded no foreign stock moved and no foreign product in an order in ANY of its
 * four cases. The excluded line is in no `product_list`, therefore in no `orders.product_json` and
 * no stock loop. `ForeignCartLineIsNotPricedTest` asserts that on the raw tables, and the gate stays
 * in place for all seven checkout writers as defence in depth against a basket array assembled some
 * other way.
 *
 * AND THE SEVERITY WAS LOWER THAN THE ROW IMPLIED, which is why this was never a disclosure fix:
 * section B of `tests/Support/Security/bin/measure-foreign-product-cart-read.php` shows the SAME
 * principal reading the SAME name, price and image through store B's own slug on `product-detail`
 * (HTTP 200) — GAP-244's recorded property. What the reader really did was fold another store's
 * price into this store's basket total and leave the basket unpayable.
 */
class ForeignProductCartReadFeedsTheGateTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** Read from production rather than restated, so the two cannot drift. */
    private const REASON_FOREIGN = \App\Support\Commerce\UnavailableCartLines::REASON_FOREIGN;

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

        \Illuminate\Support\Facades\Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function productIn($store, string $name, $storeIdOverride = false): Product
    {
        $product = Product::forceCreate([
            'name' => $name, 'slug' => 'g280-' . uniqid(), 'description' => 'x',
            'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
            'stock_status' => 'in_stock', 'status' => 1, 'price' => '10.00', 'sale_price' => '10.00',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        if ($storeIdOverride !== false) {
            DB::table('products')->where('id', $product->id)->update(['store_id' => $storeIdOverride]);
            (new Product())->flushCache();
        }

        return $product;
    }

    /**
     * THE CONTRACT THAT REPLACED THE COUPLING — GAP-280's decision, both halves in one case.
     *
     * THE COUPLING IS STILL REAL AND IS STILL WORTH KNOWING: `place_order()`, `payment_sheet()` and
     * `ordersave()` all run the guard through `foreignBasketLines($products, $store)`, where
     * `$products` IS `$cartlist['product_list']`. So the gate can only refuse a foreign line while
     * something PUTS one there. What changed is that the reader deliberately no longer does —
     * GAP-280 excludes the line from the priced basket and reports it, so the total is payable.
     *
     * SO THIS CASE ASSERTS THE PROTECTION DID NOT MOVE, which is the part a reader needs and the
     * old case never checked. Driving the gate with the SAME foreign product, handed to it
     * directly, proves the refusal still exists for any caller that assembles a basket array some
     * other way — a vendored module, a future handler, a replayed gateway payload. If this ever
     * goes red the gate itself has been disarmed, which is a different and much larger finding than
     * a reader changing its mind.
     */
    public function test_the_cart_read_excludes_a_foreign_line_and_the_gate_still_refuses_one(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $shopper = Customer::forceCreate([
            'first_name' => 'Shopper', 'last_name' => 'A',
            'email' => 'g280-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'), 'store_id' => $storeA->id,
            'status' => 1, 'register_type' => 'email',
        ]);

        $own = $this->productIn($storeA, 'G280-GATE-OWN');
        $foreign = $this->productIn($storeB, 'G280-GATE-FOREIGN');

        foreach ([$own, $foreign] as $p) {
            Cart::forceCreate([
                'customer_id' => $shopper->id, 'product_id' => $p->id, 'variant_id' => 0,
                'qty' => 1, 'price' => 0, 'store_id' => $storeA->id,
            ]);
        }

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $shopper->createToken('t')->plainTextToken,
        ])->postJson('/api/' . $storeA->slug . '/cart-list', ['customer_id' => $shopper->id]);

        /* PREMISE FIRST: without a provable mismatch neither half of this case proves anything. */
        $this->assertTrue(
            Product::withoutGlobalScopes()->whereKey($foreign->id)->value('store_id') !== null
            && (int) Product::withoutGlobalScopes()->whereKey($foreign->id)->value('store_id') !== (int) $storeA->id,
            'premise: the foreign product is not provably foreign, so the gate would not fire and '
            . 'this case proves nothing'
        );

        $served = array_map('intval', array_column((array) $response->json('data.product_list'), 'product_id'));

        $this->assertSame([(int) $own->id], $served,
            'The cart read is handing the foreign line to the checkout gate again, which is the '
            . 'behaviour GAP-280 replaced: the line is priced into a total the gate then refuses, '
            . 'so the shopper is shown a figure they can never pay. The decision is that the line '
            . 'is EXCLUDED from the total and reported as removable — see '
            . 'ForeignCartLineIsNotPricedTest. If the coupling is being restored deliberately, '
            . 'that is an owner decision and this case states the contract it would reverse.');

        $this->assertSame(self::REASON_FOREIGN,
            (string) $response->json('data.unavailable_products.0.reason'),
            'the line vanished from the basket without being reported, which is the failure the '
            . 'notice partial exists to prevent: the shopper believes they are buying something '
            . 'they are not');

        /*
         * AND THE GATE ITSELF STILL REFUSES THE SAME LINE when it is handed one directly. This is
         * the half the old case did not assert, and it is the one that matters now: the reader
         * pre-empts the gate, it does not replace it, and seven checkout writers still depend on
         * the gate for any basket array assembled some other way.
         */
        $gate = new class {
            use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

            public function foreign($products, $store): bool
            {
                return $this->basketHasForeignProduct($products, $store);
            }
        };

        $this->assertTrue($gate->foreign([['product_id' => $foreign->id]], $storeA),
            'the checkout gate no longer refuses a basket array holding this foreign line, so the '
            . 'protection has been DISARMED rather than pre-empted — a much larger finding than a '
            . 'reader changing its mind');
    }

    /**
     * ONE RULE IN THREE PLACES, AND THEY MUST AGREE.
     *
     * "Is this product provably not this store's?" is asked by
     * `GuardsGatewayReturn::basketHasForeignProduct()` (the checkout gate for seven writers),
     * `CartController::product_cartlist:314` (the live web cart writer, P01-COMMERCE-SEC-01) and
     * `Api\ApiController::productOfCartLineStore()` (the shipping quote) — three copies of the same
     * three-outcome rule, with no control that they still answer alike. A fourth copy was about to
     * be added for the cart readers, which is how this codebase's censuses have repeatedly drifted.
     *
     * The matrix is the one that matters: a NULL `store_id` must be NOT foreign, because the web
     * writer admits such a product into any store's basket. A reader or gate that "tightened" this
     * to equality would start refusing lines the writer creates.
     */
    public function test_the_checkout_gate_holds_the_three_outcome_rule(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();

        $own = $this->productIn($storeA, 'G280-RULE-OWN');
        $foreign = $this->productIn($storeB, 'G280-RULE-FOREIGN');
        $nullStore = $this->productIn($storeA, 'G280-RULE-NULL', null);

        $this->assertNull(DB::table('products')->where('id', $nullStore->id)->value('store_id'),
            'premise: store_id is not NULL, so the third case is vacuous');

        $gate = new class {
            use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

            public function foreign($products, $store): bool
            {
                return $this->basketHasForeignProduct($products, $store);
            }
        };

        $cases = [
            "this store's own product" => [$own->id, false],
            'another store\'s product' => [$foreign->id, true],
            'a NULL store_id product' => [$nullStore->id, false],
            'an id with no row' => [99_000_000, false],
        ];

        foreach ($cases as $label => [$productId, $expected]) {
            $this->assertSame($expected, $gate->foreign([['product_id' => $productId]], $storeA),
                "basketHasForeignProduct() changed its answer for `{$label}`. Three sites hold this "
                . 'rule and the cart readers are candidates for a fourth, so a change here must be '
                . 'made in all of them deliberately — see '
                . 'tests/Support/Security/bin/measure-foreign-product-cart-read.php.');
        }
    }
}
