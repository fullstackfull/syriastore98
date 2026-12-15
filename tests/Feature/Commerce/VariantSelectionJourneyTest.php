<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P1-04`'s ONE REMAINING RESIDUAL — VARIANT SELECTION, DRIVEN END TO END FOR THE FIRST TIME.
 * =================================================================================================
 *
 * **WHY THIS FILE EXISTS, AND WHY IT UNBLOCKS THREE OTHER ROWS RATHER THAN ONE.** `P04-EV-02`,
 * `P04-P1-02` and `P04-P1-03` each have a `Next action` that is already discharged — *"None for
 * §2.1 and §2.2"*, *"None for the harness or the capture"*, *"Promote this row with the rest of
 * P4-1"* — and **all three defer their promotion to the same sentence in `P04-P1-04`**:
 *
 * > The original fixture observation (a store with one variant product) is unchanged, so variant
 * > SELECTION is still not exercised end to end by a driven journey.
 *
 * That row is itself `VERIFIED COMPLETE`, and its `Next action` reads *"Exercise variant selection
 * in the P4-1 harness **when it is built**."* **The harness is built** —
 * `BilingualCartCheckoutHarnessTest`, 54 cases / 507 assertions — so the condition on that sentence
 * is met and the residual is now reachable. One journey closes the shared blocker of three rows.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT "SELECTION" HAS TO MEAN FOR THIS TO BE EVIDENCE, AND WHY THE EXISTING COVERAGE IS NOT IT.
 *
 * `BilingualCartCheckoutHarnessTest` drives the *refusal*: a `variant_product = 1` row added with
 * `variant_id = 0` answers `Please Select a variant in a product.` in the page's own language. That
 * proves the door refuses an unchosen variant. It does not prove that **choosing** one works, and a
 * journey that only ever refuses cannot tell "selection works" from "selection is impossible".
 *
 * So the discriminating assertion here is not "an order was written" — it is **which variant's stock
 * moved**. Two variants are created with different stock, one is chosen, and the case asserts the
 * chosen variant's stock fell by the quantity ordered AND that the other variant's stock and the
 * parent product's `product_stock` are untouched. A writer that decremented the parent, or the
 * first variant by index, or every variant of the product, passes an order-exists assertion and
 * fails this one.
 *
 * -------------------------------------------------------------------------------------------------
 * PREMISES, because this project's third way a test passes for the wrong reason is an unmet one.
 *
 *   * `settings.stock_management` must be `'on'` — `Utility::Setting()` defaults it to `'off'` and
 *     the whole stock block is wrapped in it, so without the row the order writes and NO stock
 *     moves, and the assertion below would fail against correct code (measured in
 *     `CommerceJourneyTest`: 10 units before, 10 after).
 *   * The basket is minted BY THE APPLICATION through `POST {slug}/product_cart`, never hand-written
 *     — `GAP-345` records three refuted fixture hypotheses about the `cart` cookie, and a
 *     hand-built basket is why the first guest journey could not be reproduced.
 *   * The cart line must really carry the chosen `variant_id`, asserted before checkout, or the
 *     journey measures a parent-product sale wearing a variant product's name.
 *   * The order POST is judged on its **landed path**, not its status: `CLAUDE.md` records that a
 *     refusal on that door is also a 302, to `/` with a session error, so the status cannot tell
 *     "ordered" from "refused" and the destination can.
 *
 * Nothing in `PaymentService`, `PaymentController`, `PaymentVerificationService` or
 * `OrderFinancialService` is edited by this file; they are driven over HTTP only.
 */
class VariantSelectionJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const PRICE = 90.00;

    /** The chosen variant's stock, deliberately different from the other's so an index mix-up shows. */
    private const CHOSEN_STOCK = 7;

    private const OTHER_STOCK = 3;

    private const QTY = 2;

    /**
     * A tenant, a variant product and two variants.
     *
     * The decoys are `CommerceJourneyTest`'s, for its reason: when "the route's store", "store 1"
     * and "its owner's user id" are one number, a handler that resolves the wrong one still answers
     * correctly.
     *
     * @return array{store:Store, product:Product, chosen:ProductVariant, other:ProductVariant}
     */
    private function aTenantWithAVariantProduct(): array
    {
        $decoy = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);
        $this->makeStore($decoy, ['slug' => 'vdecoy-a-' . $this->uniqueFixtureRef()]);
        $this->makeStore($decoy, ['slug' => 'vdecoy-b-' . $this->uniqueFixtureRef()]);

        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, [
            'slug' => 'variant-' . $this->uniqueFixtureRef(),
            'default_language' => 'en',
        ]);
        $merchant->current_store = $store->id;
        $merchant->save();

        $product = Product::forceCreate([
            'name' => 'Woven Shawl',
            'slug' => 'shawl-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'sale_price' => self::PRICE,
            /* The PARENT's own stock, which must not move: a variant product's units live on the
               variant rows, and a writer that decremented this instead would still write an order. */
            'product_stock' => 99,
            'track_stock' => 1,
            'variant_product' => 1,
            /* `GAP-182`/`INV-006`: one exact word refuses an oversell and everything else permits,
               so this is explicit rather than left NULL. The journey orders inside stock either
               way; the point is that the value is a decision rather than an accident. */
            'stock_order_status' => 'not_allow',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $chosen = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Indigo',
            'sku' => 'shawl-indigo-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'stock' => self::CHOSEN_STOCK,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'not_allow',
            /*
             * `variation_option` IS WHAT MAKES A VARIANT PURCHASABLE, AND LEAVING IT NULL IS WHY THE
             * FIRST RUN OF THIS JOURNEY WAS REFUSED — measured, with the handler's own words:
             * `{"status":0,…"Product variant is not available."}`.
             *
             * `ProductController` explodes this column on commas and asks two questions of the
             * result: `in_array('enabled', …)` decides whether the variant may be sold at all, and
             * `in_array('manage_stock', …)` decides WHOSE `stock_order_status` governs — the
             * variant's own when present, the parent's otherwise. A NULL column therefore makes a
             * variant permanently unavailable rather than merely unconfigured, which is a fixture
             * fact worth recording: a variant journey built without it reads as a product defect.
             *
             * `manage_stock` is included deliberately, because the whole point of this journey is
             * that the VARIANT's stock is the stock that moves.
             */
            'variation_option' => 'enabled,manage_stock',
            'store_id' => $store->id,
        ]);

        $other = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Saffron',
            'sku' => 'shawl-saffron-' . $this->uniqueFixtureRef(),
            'price' => self::PRICE,
            'stock' => self::OTHER_STOCK,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'not_allow',
            'variation_option' => 'enabled,manage_stock',
            'store_id' => $store->id,
        ]);

        /* See the class docblock: without this the order writer takes no stock at all. */
        DB::table('settings')->insert([
            'name' => 'stock_management', 'value' => 'on',
            'created_by' => $merchant->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User)->flushCache();
        Cache::forget('admin_details');

        return ['store' => $store, 'product' => $product, 'chosen' => $chosen, 'other' => $other];
    }

    /** @return array<string,mixed> */
    private function theCheckoutFormsOwnFields(): array
    {
        return [
            'billing_info' => [
                'firstname' => 'Guest', 'lastname' => 'Buyer',
                'email' => 'variant-' . $this->uniqueFixtureRef() . '@example.test',
                'billing_user_telephone' => '0100000000',
                'billing_address' => '12 Souq Street', 'billing_country' => '1',
                'billing_state' => '1', 'billing_city' => '1', 'billing_postecode' => '0000',
                'delivery_address' => '12 Souq Street', 'delivery_country' => '1',
                'delivery_state' => '1', 'delivery_city' => '1', 'delivery_postcode' => '0000',
            ],
        ];
    }

    private function stockOf(int $variantId): int
    {
        return (int) DB::table('product_variants')->where('id', $variantId)->value('stock');
    }

    /* --------------------------------------------------------------------------------------- */

    /**
     * PREMISE: the refusal the existing harness drives is still the behaviour for an UNCHOSEN
     * variant, so the success case below is not measuring a door that accepts anything.
     */
    #[Test]
    public function test_premise_a_variant_product_with_no_variant_chosen_is_still_refused(): void
    {
        $f = $this->aTenantWithAVariantProduct();

        $refused = $this->post('/' . $f['store']->slug . '/product_cart', [
            'product_id' => $f['product']->id, 'variant_id' => 0, 'qty' => 1,
        ]);

        $refused->assertOk();
        $this->assertSame(0, (int) $refused->json('status'),
            'PREMISE FAILED: the cart accepted a variant product with no variant chosen, so the '
            . 'selection journey below proves nothing about selection — the door takes anything. '
            . 'Body: ' . substr((string) $refused->getContent(), 0, 300));
    }

    /**
     * `P04-P1-04`'s residual: a shopper CHOOSES a variant and the order consumes THAT variant.
     */
    #[Test]
    public function test_a_chosen_variant_is_the_one_the_sale_consumes(): void
    {
        $f = $this->aTenantWithAVariantProduct();
        $store = $f['store'];

        $add = $this->post('/' . $store->slug . '/product_cart', [
            'product_id' => $f['product']->id,
            'variant_id' => $f['chosen']->id,
            'qty' => self::QTY,
        ]);

        $add->assertOk();
        $this->assertSame(1, (int) $add->json('status'),
            'PREMISE: the cart refused a CHOSEN variant, so no basket exists and nothing downstream '
            . 'can be measured. Body: ' . substr((string) $add->getContent(), 0, 300));

        $cookie = $add->getCookie('cart')?->getValue();

        $this->assertIsString($cookie);
        $this->assertNotSame('', $cookie,
            'PREMISE: no `cart` cookie was minted, so there is no basket to carry into checkout. '
            . '`GAP-345` records that a hand-written cookie does not reach the handler.');

        /* The line must really carry the variant, or everything below is a parent-product sale. */
        $lines = Cart::withoutGlobalScopes()->forGuestCookie($cookie)->get();

        $this->assertCount(1, $lines, 'PREMISE: the basket holds ' . $lines->count() . ' lines.');
        $this->assertSame((int) $f['chosen']->id, (int) $lines->first()->variant_id,
            'PREMISE: the basket line carries variant_id ' . $lines->first()->variant_id
            . ' rather than the chosen ' . $f['chosen']->id . ', so this journey is about a '
            . 'different line than it claims.');

        $this->withCookie('cart', $cookie)
            ->get('/' . $store->slug . '/checkout')
            ->assertOk();

        $ordered = $this->withCookie('cart', $cookie)->post(
            '/' . $store->slug . '/process-order',
            ['payment_type' => 'cod'] + $this->theCheckoutFormsOwnFields()
        );

        /* THE LANDED PATH, not the status — a refusal on this door is also a 302. */
        $this->assertSame('http://localhost/' . $store->slug . '/order-complete',
            $ordered->headers->get('Location'),
            'the order POST landed on ' . var_export($ordered->headers->get('Location'), true)
            . ' rather than order-complete. Session error: '
            . var_export(session('error') ?? session('errors'), true));

        $order = Order::withoutGlobalScopes()->where('store_id', $store->id)->first();

        $this->assertNotNull($order, 'no order row was written for this store.');

        /* THE DISCRIMINATING ASSERTIONS. An order-exists check passes for a writer that takes the
           stock from the parent, from the wrong variant, or from all of them. */
        $this->assertSame(self::CHOSEN_STOCK - self::QTY, $this->stockOf((int) $f['chosen']->id),
            'the CHOSEN variant\'s stock did not fall by the quantity ordered. Expected '
            . (self::CHOSEN_STOCK - self::QTY) . ', found ' . $this->stockOf((int) $f['chosen']->id)
            . '. This is `P04-P1-04`\'s residual: variant selection reaching the stock writer.');

        $this->assertSame(self::OTHER_STOCK, $this->stockOf((int) $f['other']->id),
            'the OTHER variant\'s stock moved, so the writer does not distinguish which variant was '
            . 'chosen — a shopper buying Indigo consumed Saffron.');

        $this->assertSame(99, (int) DB::table('products')
            ->where('id', $f['product']->id)->value('product_stock'),
            'the PARENT product\'s `product_stock` moved on a variant sale. A variant product\'s '
            . 'units live on the variant rows; a parent decrement double-counts the goods.');
    }
}
