<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * `GAP-366` (second half) / `P01-E1` — A VARIANT LOOKED UP BY A **PRODUCT** ID ON THE REFUND SCREEN.
 * =================================================================================================
 *
 * WHAT WAS MEASURED. `OrderRefundController::show()` built each refunded line's display name as
 *
 *     $product = Product::find($productRefundId);
 *     $productName = $product->name;
 *     if ($product->variant_product == '1') {
 *         $product = ProductVariant::where('id', $product->id)->first();   // ← a PRODUCT id
 *         $variantName = $product->variant;
 *         $productName = "$productName - $variantName";
 *     }
 *
 * `products.id` and `product_variants.id` are **different key spaces**. Both are plain
 * auto-increment sequences over a shared database, so the ids collide as a matter of course: on the
 * production dump's own scale every low product id has a variant row with the same number. The read
 * therefore returned whichever variant happened to share the product's id — a variant of a
 * DIFFERENT product, and `product_variants` carries no tenant predicate for anybody (it is absent
 * from `config/tenancy.php`'s `scoped_models`, exactly like `Product`), so that row can belong to a
 * DIFFERENT STORE. Its `variant` string was then printed on this merchant's refund screen.
 *
 * **SO THE DEFECT HAS TWO AXES AND EITHER ONE ALONE MISREADS IT.** A missing tenant predicate is
 * the familiar axis and it is present here; the WRONG KEY SPACE is the one that makes it reachable
 * without an attacker doing anything at all, because the collision is arithmetic rather than
 * chosen. A fix that only added `->where('store_id', …)` would still print the wrong variant of the
 * right store, and a fix that only corrected the key space would still read another store's row
 * when the order's own line named one. Both are asserted below, separately.
 *
 * THE SECOND FAILURE IS THE ONE A MERCHANT ACTUALLY HITS. When NO variant row carries that number,
 * `->first()` is null and `$product->variant` raises *"Attempt to read property on null"* inside
 * this method's `try`, whose `catch (\Throwable)` answers
 * `redirect()->back()->with('error', 'Something Went wrong.')` — the whole refund screen, for every
 * line, lost to one line's lookup. The same three statements hold a THIRD instance of the same
 * shape: `$product->name` on a `Product::find()` that is null, which is ordinary because
 * `order_refunds.product_refund_id` is JSON with no foreign key, so a merchant's own product delete
 * leaves the refund row naming a product that is gone.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE FIX IS `RefundStock()`'s, NOT A SECOND SPELLING OF IT
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderRefundController::RefundStock()` was corrected for *precisely* this read
 * (`ProductVariant::find($product->id)`, a variant by product id, writing stock to the wrong row).
 * Its correction resolves the variant from **the ORDER's own `product_json`** through
 * `resolveVariantIdsFromOrder()` and then asks
 * `ProductVariant::where('id', $variantId)->where('product_id', $product->id)->where('store_id', …)`
 * — parent- and tenant-checked — skipping with a log where the order names no single variant.
 * `show()` ALREADY calls that same resolver a few statements further down for the condition column,
 * so the repair is to hoist the one resolution above the display loop and read it there too. A
 * second helper would be the duplicated-figure hazard arriving in code.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY EVERY ASSERTION HERE IS KEYED ON THE REASON AND NEVER ON THE STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * This screen answers **302** for at least four different facts: the permission gate
 * (`Permission denied.`), a missing or undecryptable id, the catch-all (`Something Went wrong.`),
 * and `OrderDocumentAccessGuard`'s `abort(403)` for another store's order. CLAUDE.md §1 records a
 * refusal assertion satisfied by the wrong branch, so each case below names the flash or a string
 * that must be ON THE PAGE. Each negative also carries a POSITIVE CONTROL in the same case — the
 * genuine variant name rendered for the same principal, same route, same fixture shape — because
 * `assertDontSee` passes just as happily against a screen that rendered nothing at all.
 */
final class RefundScreenVariantNameIsTheOrdersOwnVariantTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The product the refund is for. Its id is deliberately reused as a VARIANT id below. */
    private const PRODUCT_ID = 701;

    /** The store's own variant of that product, as the ORDER records it. */
    private const OWN_VARIANT_ID = 9001;

    private const OWN_VARIANT = 'OwnVariantRed';

    /** Another store's variant row, whose id COLLIDES with this store's product id. */
    private const FOREIGN_VARIANT = 'ForeignVariantBlue';

    /* ──────────────────────────────────────────────────── AXIS 1: THE WRONG KEY SPACE + TENANCY */

    public function test_the_refund_line_names_the_orders_own_variant_and_not_a_foreign_row_sharing_the_product_id(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        /*
         * ANOTHER STORE'S VARIANT ROW WHOSE ID IS THIS STORE'S PRODUCT ID. Built FIRST, so the
         * collision exists before the screen is ever rendered. `product_variants.product_id`
         * carries a real foreign key onto `products`, so store B needs a product of its own.
         */
        $this->aForeignVariantWhoseIdIs(self::PRODUCT_ID);

        $product = $this->aVariantProduct($store, self::PRODUCT_ID, 'Refunded Item');
        $this->aVariantOf($store, $product, self::OWN_VARIANT_ID, self::OWN_VARIANT);

        $order = $this->orderNaming($store, self::PRODUCT_ID, self::OWN_VARIANT_ID);
        $this->acceptedReturnOf($store, $order, self::PRODUCT_ID);

        /* PREMISE: the collision is real, in the table, and the two rows are different stores'. */
        $this->assertSame(
            (int) $store->id,
            (int) DB::table('products')->where('id', self::PRODUCT_ID)->value('store_id'),
            'PREMISE: product ' . self::PRODUCT_ID . ' must belong to the store under test.'
        );
        $this->assertNotSame(
            (int) $store->id,
            (int) DB::table('product_variants')->where('id', self::PRODUCT_ID)->value('store_id'),
            'PREMISE: a variant row with the SAME NUMBER as the product id must exist and must '
            . 'belong to ANOTHER store, or this case measures nothing.'
        );

        $response = $this->actingAs($merchant->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        /*
         * THE POSITIVE CONTROL FIRST. Without it `assertDontSee` below is satisfied by a blank
         * page, a redirect, or a screen whose refund table never rendered — three facts this
         * project has already paid for separately.
         */
        $response->assertStatus(200);
        $response->assertSee('Refunded Item', false);

        /* THE FINDING: another store's variant string must not reach this merchant's screen. */
        $response->assertDontSee(self::FOREIGN_VARIANT, false);

        /* AND THE RIGHT ONE MUST BE THERE -- a fix that printed no variant at all would satisfy
           the line above and lose the merchant the information the screen exists for. */
        $response->assertSee(self::OWN_VARIANT, false);
    }

    /* ─────────────────────── AXIS 1b: THE ROW THAT ONLY THE `store_id` PREDICATE REFUSES */

    /**
     * THIS CASE EXISTS BECAUSE A MUTATION PROVED THE OTHER THREE DO NOT COVER THE STORE PREDICATE.
     *
     * Dropping `->where('store_id', $orderModel->store_id)` from the fix left all three cases
     * above GREEN — the parent predicate alone is enough for a variant whose `product_id` points
     * at store B's own product, which is what `aForeignVariantWhoseIdIs()` builds. Only
     * `BareKeyProductReadClassificationTest` went red, which is the whole argument for having a
     * structural control as well as a behavioural one, and is also a gap worth closing here.
     *
     * The state this drives is representable and not contrived: `product_variants.store_id` is a
     * NULLABLE column of its own, while the only foreign key on the table is `product_id` onto
     * `products`. So a variant row can name THIS store's product and carry ANOTHER store's
     * `store_id` — a mis-stamped or cross-written row — and the parent predicate admits it.
     *
     * CONSISTENCY, STATED: `RefundStock()` writes the identical three-predicate lookup and skips
     * the line when it resolves nothing, which also means a legacy variant whose `store_id` is
     * NULL is refused at BOTH doors. That is the restock door's shipped behaviour and this display
     * door now matches it rather than inventing a second rule; changing it would change a stock
     * path, which is `GAP-366`'s first half and not a slice's call.
     */
    public function test_a_variant_row_on_this_stores_product_but_another_stores_books_is_not_named(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        $product = $this->aVariantProduct($store, self::PRODUCT_ID, 'Refunded Item');
        $this->aVariantOf($store, $product, self::OWN_VARIANT_ID, self::OWN_VARIANT);

        /*
         * A SECOND variant on the SAME product, stamped to another store. The order names THIS
         * row, so the parent predicate cannot refuse it and only the store predicate can.
         */
        $otherStoreId = (int) $store->id + 4242;
        DB::table('product_variants')->insert([
            'id' => self::OWN_VARIANT_ID + 1,
            'product_id' => self::PRODUCT_ID,
            'variant' => self::FOREIGN_VARIANT,
            'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10,
            'stock' => 5,
            'store_id' => $otherStoreId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $order = $this->orderNaming($store, self::PRODUCT_ID, self::OWN_VARIANT_ID + 1);
        $this->acceptedReturnOf($store, $order, self::PRODUCT_ID);

        /* PREMISE: the row really is on this store's product and really is another store's. */
        $row = DB::table('product_variants')->where('id', self::OWN_VARIANT_ID + 1)->first();
        $this->assertSame(self::PRODUCT_ID, (int) $row->product_id,
            'PREMISE: the row must name THIS store\'s product, or the parent predicate alone would '
            . 'refuse it and the case would measure that instead.');
        $this->assertNotSame((int) $store->id, (int) $row->store_id,
            'PREMISE: the row must carry another store\'s store_id, or there is nothing for the '
            . 'store predicate to refuse.');

        $response = $this->actingAs($merchant->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        /* The positive control first, for the reason the first case gives. */
        $response->assertStatus(200);
        $response->assertSee('Refunded Item', false);

        /* THE FINDING: the mis-stamped variant's string must not reach this merchant's screen. */
        $response->assertDontSee(self::FOREIGN_VARIANT, false);

        /* AND IT MUST FAIL SOFT rather than take the screen down, like every other unresolvable
           variant on this door. */
        $response->assertSessionMissing('error');
    }

    /* ─────────────────────────────────── AXIS 2: THE NULL ROW THAT TAKES THE WHOLE SCREEN DOWN */

    public function test_a_variant_line_whose_product_id_matches_no_variant_row_still_renders_the_screen(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        /* NO variant row carries the product's number this time -- the ordinary case, since the
           two sequences are independent. The product's REAL variant is numbered elsewhere. */
        $product = $this->aVariantProduct($store, self::PRODUCT_ID, 'Lonely Item');
        $this->aVariantOf($store, $product, self::OWN_VARIANT_ID, self::OWN_VARIANT);

        $this->assertNull(
            DB::table('product_variants')->where('id', self::PRODUCT_ID)->value('id'),
            'PREMISE: no variant row may share the product id, or this case is the other one.'
        );

        $order = $this->orderNaming($store, self::PRODUCT_ID, self::OWN_VARIANT_ID);
        $this->acceptedReturnOf($store, $order, self::PRODUCT_ID);

        $response = $this->actingAs($merchant->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        /*
         * KEYED ON THE REASON. A bare `assertStatus(302)` or `assertStatus(200)` cannot tell the
         * catch-all apart from the permission gate or from the access guard, so the flash is named
         * and the page content is named.
         */
        $response->assertSessionMissing('error');
        $response->assertStatus(200);
        $response->assertSee('Lonely Item', false);
        $response->assertSee(self::OWN_VARIANT, false);
    }

    /* ───────────────────────── AXIS 3: THE SAME SHAPE ONE STATEMENT EARLIER — A DELETED PRODUCT */

    public function test_a_refund_line_whose_product_row_is_gone_still_renders_the_screen(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRefund();

        $product = $this->aVariantProduct($store, self::PRODUCT_ID, 'Doomed Item');
        $this->aVariantOf($store, $product, self::OWN_VARIANT_ID, self::OWN_VARIANT);

        $order = $this->orderNaming($store, self::PRODUCT_ID, self::OWN_VARIANT_ID);
        $this->acceptedReturnOf($store, $order, self::PRODUCT_ID);

        /*
         * The merchant deletes the product AFTER the refund was filed. `order_refunds
         * .product_refund_id` is JSON and carries no foreign key, so the refund row survives
         * naming a product that is gone -- which is why this is ordinary rather than exotic.
         * Raw, because the variant's foreign key cascades and the point is the missing PRODUCT.
         */
        DB::table('product_variants')->where('product_id', self::PRODUCT_ID)->delete();
        DB::table('products')->where('id', self::PRODUCT_ID)->delete();

        $response = $this->actingAs($merchant->fresh(), 'web')
            ->get('/refund-request/' . Crypt::encrypt($order->id));

        $response->assertSessionMissing('error');
        $response->assertStatus(200);

        /*
         * THE CONTROL, AND THE FIRST TWO ATTEMPTS AT IT WERE BOTH WRONG -- recorded because each
         * was wrong in a way this project's own notes warn about.
         *
         * (1) It asserted the bare word `Refund`, which the chrome, the page title and the sidebar
         *     all carry, so an EMPTY refund table would have satisfied it -- and the comment beside
         *     it claimed the recorded quantity was being checked, which it was not.
         * (2) It then asserted `Refunded Item`, on the belief that this was the table's heading.
         *     MEASURED: it is not. It is the PRODUCT's name, and the product is deleted in this
         *     case, so the assertion failed against correct behaviour. The run that caught it is
         *     worth keeping, because it also proves something the case needs: the order's
         *     `product_json` ALSO carries `'name' => 'Refunded Item'`, and that string is absent
         *     from the page too -- so the screen really does render the line name from
         *     `Product::find($productRefundId)` and not from the order payload, which is the
         *     premise of the whole fix.
         *
         * So the controls are the order's own identifier -- unique per run, and present only if the
         * refund screen rendered FOR THIS ORDER rather than landing on a dashboard -- and the
         * rendered value of the fail-soft key, which is the behaviour this case exists for.
         */
        $response->assertSee($order->product_order_id, false);
        $response->assertSee('Product no longer available', false);
        $response->assertDontSee('Refunded Item', false);
    }

    /* ─────────────────────────────────────────────────────────────────────────────── FIXTURES */

    /** @return array{0: User, 1: Store} */
    private function merchantWhoMayRefund(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Order Refund Request');
        $this->grantPermission($merchant, 'Manage Order');
        /* `OrderDocumentAccessGuard::PERMISSION` -- the route's own ownership guard refuses a
           merchant who does not hold it, with `abort(403)`, BEFORE the handler runs. */
        $this->grantPermission($merchant, 'Show Order');

        $merchant->current_store = $store->id;
        $merchant->plan_id = $this->aPlan()->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function aPlan(): Plan
    {
        $id = DB::table('plans')->insertGetId([
            'name' => 'Refund plan ' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Lifetime',
            /* NOT NULL and no default, both of them. */
            'themes' => json_encode(['stylique']),
            'storage_limit' => '1000',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Plan::findOrFail($id);
    }

    private function aVariantProduct(Store $store, int $id, string $name): int
    {
        DB::table('products')->insert([
            'id' => $id,
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . $this->uniqueFixtureRef(),
            'product_stock' => 10,
            /* THE BRANCH UNDER TEST IS REACHED ONLY FOR A VARIANT PRODUCT. */
            'variant_product' => 1,
            'track_stock' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function aVariantOf(Store $store, int $productId, int $variantId, string $variant): void
    {
        DB::table('product_variants')->insert([
            'id' => $variantId,
            'product_id' => $productId,
            'variant' => $variant,
            'sku' => 'SKU-' . $variantId,
            'price' => 100,
            'stock' => 10,
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A second tenant's variant row carrying exactly `$id`, so the key spaces collide. */
    private function aForeignVariantWhoseIdIs(int $id): void
    {
        [, $other] = $this->makeTenant();

        $foreignProductId = $id + 50_000;

        DB::table('products')->insert([
            'id' => $foreignProductId,
            'name' => 'Another Store Item',
            'slug' => 'another-store-item-' . $this->uniqueFixtureRef(),
            'product_stock' => 5,
            'variant_product' => 1,
            'track_stock' => 1,
            'store_id' => $other->id,
            'created_by' => $other->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('product_variants')->insert([
            'id' => $id,
            'product_id' => $foreignProductId,
            'variant' => self::FOREIGN_VARIANT,
            'sku' => 'SKU-FOREIGN-' . $id,
            'price' => 999,
            'stock' => 7,
            'store_id' => $other->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function orderNaming(Store $store, int $productId, int $variantId): Order
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id, 'status' => 1,
            'billable_id' => $store->created_by, 'billable_type' => User::class,
        ]);

        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'customer_id' => $shopper->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_status' => 'Paid',
            'payment_type' => 'pos',
            'product_price' => 100, 'delivery_price' => 0, 'tax_price' => 0,
            'coupon_price' => 0, 'final_price' => 100,
            /* THE ORDER IS WHERE THE VARIANT ID REALLY LIVES -- the refund payload records none,
               which is exactly why `RefundStock()` resolves it from here. */
            'product_json' => json_encode([
                [
                    'product_id' => $productId,
                    'name' => 'Refunded Item',
                    'variant_id' => $variantId,
                    'qty' => 1,
                    'final_price' => 100,
                ],
            ]),
        ]);
    }

    /** The refund row the screen reads, written directly so the case does not depend on the
     *  storefront intake's own validation surface. `refund_status` must be accepted. */
    private function acceptedReturnOf(Store $store, Order $order, int $productId): void
    {
        DB::table('order_refunds')->insert([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'product_refund_id' => json_encode([
                ['product_refund_id' => $productId, 'quantity' => 1, 'return_price' => 'P'],
            ]),
            'refund_status' => 'Accept',
            /* NOT NULL with no default. */
            'refund_reason' => 'Other',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
