<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P4-F116` / `P04-FL-02` — `products.stock_status` REALLY DOES GO STALE, AND THE MANUAL-ORDER
 * PICKER ALREADY SERVES THE LIVE FIGURE BESIDE IT, SO NO API CHANGE IS NEEDED TO FIX THE CLIENT.
 * =================================================================================================
 *
 * The finding reads: *"Manual-order product picker reads the stale `stock_status` column
 * (client-side only; the `searchProductsByName` half of the claim is wrong)."* Both halves of that
 * disposition are **claims about this server**, and until now nothing drove either of them — so the
 * Flutter team had a bug report with no way to tell whether the fix was theirs or ours.
 *
 * This file settles it by measurement, in both directions:
 *
 *  1. **`stock_status` DOES diverge from the truth.** `ProductStockService` decrements
 *     `product_stock` / `product_variants.stock` with a conditional `UPDATE` and **never recomputes
 *     `stock_status`**. So selling the last unit leaves `product_stock = 0` with `stock_status`
 *     still `'in_stock'`. A client that decides "in stock?" from that column is wrong, and that is
 *     the defect — it is not a phantom.
 *  2. **The picker's payload carries `product_stock` (and each variant's `stock`) anyway**, because
 *     `searchProductsByName` paginates whole `Product` models with `ProductData` eager-loaded. So
 *     the client fix is to read the number, and **the server needs no change at all** — which is
 *     what makes this "client-side only" rather than a server defect, and is the half worth
 *     pinning, since an API that stopped serving the figure would silently turn a client-side bug
 *     into an impossible one.
 *
 * **WHY `stock_status` IS LEFT ALONE HERE.** Recomputing it on every decrement is a write to a
 * column that five readers in this codebase branch on (`Cart`, `ApiController`, the storefront
 * product page, the two quantity handlers), with `on_backorder` as a third value whose meaning
 * depends on `stock_order_status` — i.e. a stock-semantics change on live data, which `CLAUDE.md`
 * §2 puts in the escalate set. The honest engineering answer is the one this file asserts: the
 * authoritative number is already on the wire. **The divergence is PINNED, not fixed**, and the
 * case message says to invert it rather than delete it if the column is ever made self-maintaining.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ROUTE IS A REAL ADMIN-API ROUTE THE SHIPPED APP CALLS — `/searchProductsByName` is in
 * `tests/Support/ApiContract/manifests/flutter-endpoints.json`, so this is the picker the merchant
 * actually uses, not a sibling. It is gated on `Manage Products` (`P4-F111`, because it serves
 * `cost_price`), so the principal here is the store's own owner; the permission axis is
 * `AdminApiRouteBehaviouralCensus4Test`'s business, not this file's.
 */
final class ManualOrderPickerStockFieldsTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        [$decoy] = $this->makeTenant();
        $this->makeStore($decoy, ['slug' => 'f116-decoy-' . $this->uniqueFixtureRef()]);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Products');

        return [User::find($merchant->id), $store];
    }

    private function productIn(Store $store, int $stock, string $status = 'in_stock'): Product
    {
        return Product::forceCreate([
            'name' => 'F116 Picker Runner',
            'slug' => 'f116-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'price' => 40.00,
            'product_stock' => $stock,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_status' => $status,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function search(User $principal, Store $store, string $name)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $principal->createToken('auth_token')->plainTextToken
        )->postJson('/api/admin/searchProductsByName?store_id=' . $store->id, ['name' => $name]);
    }

    /** The one product row out of the paginated payload, whatever the paginator wraps it in. */
    private static function row($response, int $productId): ?array
    {
        $payload = $response->json('data');

        $rows = $payload['data'] ?? (is_array($payload) ? $payload : []);

        foreach ((array) $rows as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) === $productId) {
                return $row;
            }
        }

        return null;
    }

    // ────────────────────────────────── (1) the divergence is real — PINNED, not fixed

    /**
     * THE COLUMN GOES STALE. One unit sold through the shared stock writer, and `product_stock`
     * is 0 while `stock_status` still says `in_stock`.
     *
     * IF THIS GOES RED BECAUSE `stock_status` IS NOW RECOMPUTED, that is the good direction:
     * INVERT this case to assert the agreement and say so in the findings register. Do not delete
     * it — it is the only thing asserting that the column a client might trust is untrustworthy.
     */
    #[Test]
    public function test_selling_the_last_unit_leaves_stock_status_saying_in_stock(): void
    {
        [, $store] = $this->tenant();
        $product = $this->productIn($store, 1);

        $result = app(ProductStockService::class)->decrementProductStock($product, 1);

        $this->assertTrue($result['applied'],
            'premise: the decrement did not apply, so nothing was sold and this case is vacuous.');

        $row = (array) \DB::table('products')->where('id', $product->id)->first();

        $this->assertSame(0, (int) $row['product_stock'],
            'premise: the stock column did not reach zero.');
        $this->assertSame('in_stock', (string) $row['stock_status'],
            'stock_status now agrees with the stock figure, so this defect is CLOSED — invert this '
            . 'case to assert the agreement and record it in PHASE-04-FINDINGS-REGISTER. Do not '
            . 'delete it.');
    }

    /** The same on a variant: `product_variants.stock_status` is not recomputed either. */
    #[Test]
    public function test_selling_a_variants_last_unit_leaves_its_stock_status_saying_in_stock(): void
    {
        [, $store] = $this->tenant();
        $product = $this->productIn($store, 5);

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'red/large',
            'variation_option' => 'manage_stock',
            'sku' => 'F116-' . $this->uniqueFixtureRef(),
            'price' => 40.00,
            'stock' => 1,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
        ]);

        $result = app(ProductStockService::class)->decrementVariantStock($variant, 1);

        $this->assertTrue($result['applied'], 'premise: the variant decrement did not apply.');

        $row = (array) \DB::table('product_variants')->where('id', $variant->id)->first();

        $this->assertSame(0, (int) $row['stock'], 'premise: the variant stock did not reach zero.');
        $this->assertSame('in_stock', (string) $row['stock_status'],
            'the variant column is now self-maintaining — invert this case, do not delete it.');
    }

    // ───────────────── (2) the picker serves the authoritative figure, so the client can be right

    /**
     * THE HALF THAT MAKES THIS "CLIENT-SIDE ONLY", AND THE REASON IT NEEDS A TEST: if the payload
     * ever stopped carrying `product_stock`, the client-side fix would become impossible and this
     * finding would silently become a server defect.
     */
    #[Test]
    public function test_the_picker_serves_the_live_stock_figure_beside_the_stale_label(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 1);

        app(ProductStockService::class)->decrementProductStock($product, 1);

        $response = $this->search($merchant, $store, 'F116 Picker');

        $this->assertSame(200, $response->status(),
            'the picker refused the store owner: ' . substr((string) $response->getContent(), 0, 300));

        $row = self::row($response, (int) $product->id);

        $this->assertNotNull($row,
            'premise: the product was not in the picker payload at all, so this case cannot see '
            . 'its fields. Body: ' . substr((string) $response->getContent(), 0, 400));

        $this->assertArrayHasKey('product_stock', $row,
            'the picker no longer serves the live stock figure, so a client CANNOT decide '
            . 'availability correctly and P4-F116 has become a SERVER defect. This is the '
            . 'assertion that keeps the "client-side only" disposition honest.');
        $this->assertSame(0, (int) $row['product_stock'],
            'the figure in the payload is not the post-sale truth');
        $this->assertSame('in_stock', (string) ($row['stock_status'] ?? ''),
            'premise: the stale label is not what the picker sends, so the client has nothing '
            . 'wrong to read and the finding would be about something else');
    }

    /**
     * AND THE PICKER SERVES **NO** PER-VARIANT STOCK — WHICH IS A SECOND, SHARPER FINDING THAT
     * NOTHING RECORDS, AND THIS CASE WAS WRONG BEFORE IT WAS MEASURED.
     *
     * **THE FIRST VERSION OF THIS CASE ASSERTED THE OPPOSITE** — that the variants arrive through
     * the eager-loaded `ProductData` — and it was red for the right reason: **`Product::ProductData()`
     * is `hasOne(Category::class)`.** It is the CATEGORY, not the variants, and the name reads like
     * the variants. The only variant accessor on the model is `ProductVariant($sku_name = null)`,
     * which takes an argument and is not eager-loadable, and `searchProductsByName` loads
     * `['ProductData', 'brand', 'label']` — so the payload carries the product's own
     * `product_stock` and **nothing per variant at all**.
     *
     * **SO `P4-F116`'s "CLIENT-SIDE ONLY" DISPOSITION IS TRUE FOR A PLAIN PRODUCT AND NOT FOR A
     * VARIANT ONE**, and that distinction is the useful part of driving it: for a plain product the
     * client has the live figure and is simply reading the wrong field, while for a variant product
     * **there is no field to read** — a merchant building a manual order line for a variant gets
     * no per-variant availability from this endpoint, whichever field the app trusts.
     *
     * PINNED RATHER THAN FIXED. Adding a variants relation to this payload changes the response
     * shape of an endpoint the shipped app calls (`flutter-endpoints.json`), on a handler that
     * deliberately withholds `cost_price` by field (`P1-SEC-46`) and is gated for that reason — so
     * it is an API-contract change plus a disclosure review, not a one-line addition. Recorded here
     * so that whoever takes it does not begin by re-establishing it.
     */
    #[Test]
    public function test_the_picker_serves_no_per_variant_stock_at_all(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 5);
        $product->variant_product = 1;
        $product->save();

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'red/large',
            'variation_option' => 'manage_stock',
            'sku' => 'F116V-' . $this->uniqueFixtureRef(),
            'price' => 40.00,
            'stock' => 3,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'store_id' => $store->id,
        ]);

        app(ProductStockService::class)->decrementVariantStock($variant, 1);

        $this->assertSame(2, (int) \DB::table('product_variants')->where('id', $variant->id)->value('stock'),
            'premise: the variant stock did not move, so its absence below proves nothing.');

        $response = $this->search($merchant, $store, 'F116 Picker');
        $this->assertSame(200, $response->status());

        $row = self::row($response, (int) $product->id);
        $this->assertNotNull($row, 'premise: the product was not in the payload.');

        /*
         * `ProductData` IS ASSERTED TO BE THE CATEGORY, not merely absent-of-variants: naming what
         * the key really holds is what stops the next reader repeating the mistake this case was
         * written on.
         */
        $productData = $row['product_data'] ?? $row['ProductData'] ?? null;

        if (is_array($productData)) {
            $this->assertArrayNotHasKey('stock', $productData,
                'ProductData now carries a stock figure, so it is no longer the category relation '
                . 'this case is about — re-read Product::ProductData() and rewrite this.');
        }

        $encoded = (string) json_encode($row);

        $this->assertStringNotContainsString((string) $variant->sku, $encoded,
            'the picker now serves the variant rows. That is the better product and this case '
            . 'pins the worse one: INVERT it to assert the per-variant stock is present and '
            . 'correct, and record the contract change in PHASE-04-FINDINGS-REGISTER.');
        $this->assertSame(5, (int) $row['product_stock'],
            'premise: the product-level figure is not what the picker serves either, so this case '
            . 'is measuring the wrong payload');
    }

    /** CONTROL: a healthy product's figures are served unchanged, so the cases above are not vacuous. */
    #[Test]
    public function test_a_product_that_has_sold_nothing_reports_its_full_stock(): void
    {
        [$merchant, $store] = $this->tenant();
        $product = $this->productIn($store, 9);

        $row = self::row($this->search($merchant, $store, 'F116 Picker'), (int) $product->id);

        $this->assertNotNull($row);
        $this->assertSame(9, (int) $row['product_stock']);
        $this->assertSame('in_stock', (string) $row['stock_status']);
    }
}
