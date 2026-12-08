<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F006` — THE GUEST QUANTITY HANDLER CRASHED ON A ROW THAT IS GONE, AND THE 500 WAS AN
 * ANONYMOUS EXISTENCE ORACLE OVER EVERY STORE'S `product_variants`.
 * =============================================================================================
 *
 * The finding reads *"Unknown `variant_id` crashes BOTH quantity-change handlers before the
 * cart-row guard; the 500-vs-200 split is a platform-wide `product_variants` existence oracle"*.
 *
 * **ONE OF THE TWO WAS ALREADY CLOSED AND THE OTHER WAS NOT, which is why this file exists
 * rather than a matrix line saying "covered".** Measured at HEAD before writing it:
 *
 * - `Api\ApiController::cart_qty()` — **FIXED**, by `GAP-235(b)`. It initialises
 *   `$ProductVariant = null`, reads `$ProductVariant?->final_price ?? 0`, and refuses
 *   `increase`/`decrease` after the cart-row guard while deliberately letting `remove` through.
 * - `App\Models\Cart::cart_qty_cookie()` — **NOT fixed.** The GUEST arm of the same route still
 *   read `$ProductVariant->final_price` off a bare `ProductVariant::find($request->variant_id)`,
 *   with no null test anywhere between the validator and that read.
 *
 * So the register's "both" was half stale, and the half that was live is the one an **anonymous**
 * caller reaches: `POST {storeSlug}/change-cart` (`routes/customer.php`, one declaration, checked
 * for duplicates) is outside the `auth:customers` group, and `CartController::change_cart()` takes
 * the `auth('customers')->guest()` arm straight into `Cart::cart_qty_cookie()`.
 *
 * ---------------------------------------------------------------------------------------------
 * **WHY IT IS AN ORACLE, AND NOT MERELY A CRASH.** The variant read happens BEFORE the basket row
 * is looked up, so the two answers are decided by two different facts:
 *
 *     variant_id names a row that does not exist      -> dereference on null -> HTTP 500
 *     variant_id names a row in SOMEBODY ELSE'S store -> basket miss         -> HTTP 200
 *
 * `ProductVariant` is **not** in `config/tenancy.php`'s `scoped_models`, so `find()` adds no
 * tenant predicate for any principal (CLAUDE.md §1 — `getGlobalScopes()` answers `[StoreScope]`
 * for the model and that is the wrong question). An unauthenticated caller with no basket at all
 * therefore learns, one id at a time, which `product_variants` ids exist anywhere on the platform.
 * `test_the_handler_does_not_say_whether_a_variant_exists_anywhere_on_the_platform` drives exactly
 * that comparison, with the foreign row as the control — a test that only sent the unknown id
 * would prove the crash and say nothing about the oracle.
 *
 * **AND THE PRODUCT HALF CRASHES TOO.** The plain (no-variant) arm reads `$product->stock_status`,
 * `$product->track_stock` and `$product->product_stock` off an equally unguarded
 * `Product::find()`, so a guest basket holding a delisted product crashed on `increase` without
 * any variant being involved. Measured, not assumed: guarding only the variant read would have
 * moved the 500 rather than removed it, which is the same correction `GAP-235(b)` recorded on the
 * signed-in arm.
 *
 * **`remove` IS DELIBERATELY STILL ALLOWED THROUGH, and that is a requirement rather than an
 * oversight.** A shopper holding a stale line must be able to clear it; refusing the whole method
 * would strand the line in the basket for ever. The decision is copied from the signed-in arm on
 * purpose — a shopper must not get a different answer to the same problem depending on whether
 * they are signed in.
 *
 * EVERY BASKET ASSERTION READS THE RAW TABLE. `Cart` IS in `scoped_models`, so a plain
 * `Cart::find()` answers against whichever tenant resolved rather than against the table, and an
 * "it is gone" assertion then passes whether or not the fix works — a false reading this project
 * has already paid for on a cart test.
 */
class GuestCartQuantityStaleRowTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** 40 alphanumeric characters: the shape `session()->getId()` produces and every `carts` row carries. */
    private function identifier(string $tag): string
    {
        return substr(str_pad($tag . str_repeat('x', 40), 40, 'x'), 0, 40);
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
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

        /* Several handlers read the platform admin through Cache::remember('admin_details', ...). */
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function productIn($store, bool $variantProduct = false): Product
    {
        return Product::forceCreate([
            'name' => 'f006-' . $this->uniqueFixtureRef(),
            'slug' => 'f006-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'product_stock' => 50,
            'track_stock' => 1,
            'variant_product' => $variantProduct ? 1 : 0,
            'stock_status' => 'in_stock',
            'status' => 1,
            'price' => 10.00,
            'sale_price' => 10.00,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /**
     * A SELLABLE VARIANT. `variation_option` is NOT null, and that is load-bearing: a variant whose
     * `variation_option` is NULL is permanently unavailable through these readers, so the obvious
     * fixture is refused by what looks like a product defect.
     */
    private function variantFor(Product $product, $store): ProductVariant
    {
        return ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'red/large',
            'variation_option' => 'manage_stock',
            'sku' => 'F006-' . $this->uniqueFixtureRef(),
            'price' => 10.00,
            'stock' => 50,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
        ]);
    }

    private function guestLine($store, Product $product, string $identifier, int $variantId = 0, int $qty = 2): Cart
    {
        return Cart::forceCreate([
            'customer_id' => 0,
            'product_id' => $product->id,
            'variant_id' => $variantId,
            'qty' => $qty,
            'price' => 10.00,
            'store_id' => $store->id,
            'cookie_session_id' => $identifier,
        ]);
    }

    private function changeCart($store, string $identifier, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->withCookie('cart', $identifier)
            ->post('/' . $store->slug . '/change-cart', $payload);
    }

    /**
     * Delete a row underneath a live basket, the way a merchant's own delete does.
     *
     * `Product` and `ProductVariant` are both `Cachable`, and under `CACHE_STORE=array` a raw write
     * leaves Eloquent reads — the handler's own — serving the pre-delete row for the rest of the
     * test. CLAUDE.md records three measured false readings from exactly that.
     */
    private function deleteRow(string $table, int $id, string $model): void
    {
        DB::table($table)->where('id', $id)->delete();
        (new $model())->flushCache();

        $this->assertNull(DB::table($table)->where('id', $id)->first(),
            'premise: the row was not actually deleted, so this case is vacuous');
    }

    private static function qty(int $id): ?int
    {
        $qty = DB::table('carts')->where('id', $id)->value('qty');

        return $qty === null ? null : (int) $qty;
    }

    // ────────────────────────────────────────────────────────────────────── the crash, both halves

    public function test_a_deleted_variant_on_a_guest_line_does_not_crash_the_quantity_handler(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-var-');

        $product = $this->productIn($store, true);
        $variant = $this->variantFor($product, $store);
        $row = $this->guestLine($store, $product, $basket, (int) $variant->id);
        $this->deleteRow('product_variants', (int) $variant->id, ProductVariant::class);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity_type' => 'increase',
        ]);

        $this->assertNotSame(500, $response->status(),
            'Cart::cart_qty_cookie() read ->final_price off a ProductVariant::find() that returned '
            . 'null, so a GUEST whose basket holds a variant the merchant has since deleted gets '
            . 'HTTP 500 and can neither change nor see the line');
        $this->assertSame(0, (int) $response->json('status'),
            'the line was re-priced against a variant that no longer exists');
        $this->assertSame(2, self::qty((int) $row->id),
            'the quantity moved on a line whose variant is gone');
    }

    public function test_a_deleted_product_on_a_plain_guest_line_does_not_crash_the_quantity_handler(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-prod-');

        $product = $this->productIn($store);
        $row = $this->guestLine($store, $product, $basket);
        $this->deleteRow('products', (int) $product->id, Product::class);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id,
            'product_id' => $product->id,
            'variant_id' => 0,
            'quantity_type' => 'increase',
        ]);

        $this->assertNotSame(500, $response->status(),
            'the plain arm read ->stock_status / ->product_stock off a Product::find() that '
            . 'returned null, so guarding only the variant read would have moved the 500 rather '
            . 'than removed it');
        $this->assertSame(0, (int) $response->json('status'));
        $this->assertSame(2, self::qty((int) $row->id));
    }

    // ───────────────────────────────────────────────────────────────────────────────── the oracle

    /**
     * THE ORACLE, DRIVEN AS A COMPARISON. An anonymous caller with NO basket sends two ids: one
     * that exists nowhere, one that exists in a store they have nothing to do with. Before the
     * fix those answered 500 and 200 — so the difference in the response IS the answer to
     * "does this `product_variants` id exist?", for every store on the platform.
     *
     * The foreign row is the control. A test that sent only the unknown id would prove the crash
     * and say nothing at all about the disclosure.
     */
    public function test_the_handler_does_not_say_whether_a_variant_exists_anywhere_on_the_platform(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();
        $basket = $this->identifier('f006-oracle-');

        $foreignProduct = $this->productIn($storeB, true);
        $foreignVariant = $this->variantFor($foreignProduct, $storeB);

        $unknownId = ((int) DB::table('product_variants')->max('id')) + 5000;
        $this->assertFalse(DB::table('product_variants')->where('id', $unknownId)->exists(),
            'premise: the "unknown" id exists, so the comparison below is vacuous');

        $existing = $this->changeCart($storeA, $basket, [
            'cart_id' => 1,
            'product_id' => $foreignProduct->id,
            'variant_id' => $foreignVariant->id,
            'quantity_type' => 'increase',
        ]);

        $absent = $this->changeCart($storeA, $basket, [
            'cart_id' => 1,
            'product_id' => $foreignProduct->id,
            'variant_id' => $unknownId,
            'quantity_type' => 'increase',
        ]);

        $this->assertSame($existing->status(), $absent->status(),
            'the HTTP status differs between a variant id that exists somewhere on the platform '
            . 'and one that exists nowhere, so an anonymous caller can enumerate product_variants '
            . 'ids across every store one request at a time');
        $this->assertSame(
            (string) $existing->json('data.message'),
            (string) $absent->json('data.message'),
            'the message differs between an existing and a non-existent variant id, which is the '
            . 'same oracle in the body rather than the status line'
        );

        /*
         * AND THE SHARED MESSAGE IS ASSERTED ABSOLUTELY, NOT ONLY AGAINST ITS TWIN — a convention
         * note from the independent review. Comparing the two responses to EACH OTHER would pass
         * vacuously if `change-cart` broke entirely and answered the same thing to everything. The
         * paired control below rescues it, but an assertion that stands on its own is better than
         * one that depends on its neighbour.
         */
        $this->assertSame('Product not found.', (string) $absent->json('data.message'),
            'the basket-miss answer is no longer "Product not found.", so the two responses above '
            . 'may be identical for the wrong reason: '
            . substr((string) $absent->getContent(), 0, 200));
    }

    /**
     * `GAP-413` SIBLING — THE SAME ORACLE OVER `products`, THREE STATEMENTS FROM THE ONE CLOSED
     * ABOVE, IN THE BRANCH THIS FILE DID NOT TOUCH.
     *
     * Found by the independent review of the `P4-F006` fix. The variant branch was guarded; the
     * `else` branch still does `Product::find($request->product_id)` — unscoped, `Product` is not
     * in `scoped_models` — and returns *"Please Select a variant in a product."* **before the
     * basket lookup** when the id names a variant product. So an anonymous caller with no basket
     * at all distinguishes:
     *
     *     a product id that exists on ANY store and is a variant product -> "Please Select a variant…"
     *     anything else                                                  -> "Product not found."
     *
     * both HTTP 200 — a platform-wide oracle for *"does this `products` id exist, and is it a
     * variant product?"*, which is the same shape and the same position as the one the main fix
     * closed, over the other table.
     *
     * **THE REFUSAL IS A UX MESSAGE AND NOT A CONTROL**, which is what makes the remedy cheap: it
     * is moved BELOW the basket lookup, so a real shopper — who has the basket row — still gets
     * the helpful message, and a caller who has no row gets the same answer they would get for any
     * other id. Nothing about what is permitted changes.
     */
    #[Test]
    public function test_the_handler_does_not_say_whether_a_product_exists_anywhere_on_the_platform(): void
    {
        [, $storeA] = $this->tenant();
        [, $storeB] = $this->tenant();
        $basket = $this->identifier('f006-poracle-');

        /* Store B's VARIANT product: the id that used to get the distinguishing message. */
        $foreign = $this->productIn($storeB, true);
        $this->variantFor($foreign, $storeB);

        $unknownId = ((int) DB::table('products')->max('id')) + 5000;
        $this->assertFalse(DB::table('products')->where('id', $unknownId)->exists(),
            'premise: the "unknown" product id exists, so the comparison is vacuous');

        $existing = $this->changeCart($storeA, $basket, [
            'cart_id' => 1, 'product_id' => $foreign->id,
            'variant_id' => 0, 'quantity_type' => 'increase',
        ]);

        $absent = $this->changeCart($storeA, $basket, [
            'cart_id' => 1, 'product_id' => $unknownId,
            'variant_id' => 0, 'quantity_type' => 'increase',
        ]);

        $this->assertSame($existing->status(), $absent->status(),
            'the HTTP status differs between a product id that exists somewhere on the platform '
            . 'and one that exists nowhere');
        $this->assertSame(
            (string) $existing->json('data.message'),
            (string) $absent->json('data.message'),
            'the MESSAGE differs between a variant product that exists on another store and an id '
            . 'that exists nowhere, so an anonymous caller can enumerate `products` ids across '
            . 'every store and learn which are variant products — the same oracle the variant '
            . 'branch had, over the other table'
        );

        /* Absolute, for the reason given in the variant case above. */
        $this->assertSame('Product not found.', (string) $absent->json('data.message'),
            'the basket-miss answer is no longer "Product not found.", so the comparison above '
            . 'may hold for the wrong reason: '
            . substr((string) $absent->getContent(), 0, 200));
    }

    /**
     * AND THE MESSAGE MUST STILL REACH A REAL SHOPPER — the control that makes the fix a move
     * rather than a deletion. A shopper whose own basket holds a variant-product line with no
     * variant chosen is told what to do about it.
     */
    #[Test]
    public function test_a_shopper_whose_own_line_needs_a_variant_is_still_told_so(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-needsvar-');

        $product = $this->productIn($store, true);
        $this->variantFor($product, $store);
        /* The malformed line a cookie basket can really hold: a variant product, variant_id 0. */
        $row = $this->guestLine($store, $product, $basket, 0);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id, 'product_id' => $product->id,
            'variant_id' => 0, 'quantity_type' => 'increase',
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertStringContainsStringIgnoringCase('variant',
            (string) $response->json('data.message'),
            'the shopper whose own line needs a variant choice is no longer told so, so the fix '
            . 'deleted the message instead of moving it: '
            . substr((string) $response->getContent(), 0, 300));
        /* The fixture's line starts at 2 and must still be 2: the refusal fires before the
           increment. (This assertion read `1` first -- my own fixture default, not the handler.) */
        $this->assertSame(2, self::qty((int) $row->id),
            'the quantity moved on a line that cannot be priced');
    }

    // ─────────────────────────────────────────────────── remove must still clear the stale line

    /**
     * `remove` IS LET THROUGH ON PURPOSE. This is the requirement a blanket refusal fails: a
     * shopper holding a line whose variant has been deleted must be able to clear it, or the
     * basket is unusable for ever and `cart_check()` then refuses the whole checkout.
     */
    public function test_a_guest_can_still_remove_a_line_whose_variant_has_been_deleted(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-rm-');

        $product = $this->productIn($store, true);
        $variant = $this->variantFor($product, $store);
        $row = $this->guestLine($store, $product, $basket, (int) $variant->id);
        $this->deleteRow('product_variants', (int) $variant->id, ProductVariant::class);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity_type' => 'remove',
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame(1, (int) $response->json('status'),
            'the stale line could not be removed, so the basket is stuck — the alternative NOT '
            . 'chosen, and the reason this is not a blanket refusal');
        $this->assertFalse(DB::table('carts')->where('id', $row->id)->exists(),
            'the row survived a remove that reported success');
    }

    /**
     * **THE ONE THING THE `GAP-413`-SIBLING MOVE REALLY DID CHANGE ABOUT WHAT IS PERMITTED, AND IT
     * HAD NO TEST.** Raised by the independent review, which caught the source note DENYING a real
     * behaviour change.
     *
     * Before the variant-choice refusal was deferred, it sat above everything — so a `remove` on a
     * variant-product line carrying `variant_id = 0` **could never clear that line**: the shopper
     * was told to choose a variant and had no way to delete the row instead. Now `remove` reaches
     * the delete, which is the same rule the sibling `P4-F006` guard already applies, for the same
     * reason: a shopper must be able to clear a line that cannot be priced.
     *
     * It is asserted rather than described, because "now it can" was a claim in a comment.
     */
    #[Test]
    public function test_a_guest_can_clear_a_variant_product_line_that_names_no_variant(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-rmnovar-');

        $product = $this->productIn($store, true);
        $this->variantFor($product, $store);
        $row = $this->guestLine($store, $product, $basket, 0);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id, 'product_id' => $product->id,
            'variant_id' => 0, 'quantity_type' => 'remove',
        ]);

        $this->assertNotSame(500, $response->status());
        $this->assertSame(1, (int) $response->json('status'),
            'the line could not be removed: ' . substr((string) $response->getContent(), 0, 250));
        $this->assertFalse(DB::table('carts')->where('id', $row->id)->exists(),
            'a variant-product line naming no variant still cannot be cleared, so the shopper is '
            . 'stuck with it — which is what the deferral was partly for');
    }

    // ──────────────────────────────────────────────────────────────────────────────────── controls

    /** A healthy variant line still increases. A fix that refuses everything passes every case above. */
    public function test_a_healthy_guest_variant_line_still_increases(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-ok-var-');

        $product = $this->productIn($store, true);
        $variant = $this->variantFor($product, $store);
        $row = $this->guestLine($store, $product, $basket, (int) $variant->id);

        $response = $this->changeCart($store, $basket, [
            'cart_id' => $row->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity_type' => 'increase',
        ]);

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('status'),
            'a healthy variant line was refused: ' . substr((string) $response->getContent(), 0, 300));
        $this->assertSame(3, self::qty((int) $row->id),
            'the healthy variant line did not increase, so the guard is refusing live rows');
    }

    /** And a healthy plain line still increases and decreases. */
    public function test_a_healthy_plain_guest_line_still_increases_and_decreases(): void
    {
        [, $store] = $this->tenant();
        $basket = $this->identifier('f006-ok-prod-');

        $product = $this->productIn($store);
        $row = $this->guestLine($store, $product, $basket);

        $this->changeCart($store, $basket, [
            'cart_id' => $row->id, 'product_id' => $product->id,
            'variant_id' => 0, 'quantity_type' => 'increase',
        ])->assertOk();
        $this->assertSame(3, self::qty((int) $row->id));

        $this->changeCart($store, $basket, [
            'cart_id' => $row->id, 'product_id' => $product->id,
            'variant_id' => 0, 'quantity_type' => 'decrease',
        ])->assertOk();
        $this->assertSame(2, self::qty((int) $row->id));
    }
}
