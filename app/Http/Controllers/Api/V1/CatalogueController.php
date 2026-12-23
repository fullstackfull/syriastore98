<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Services\Commerce\ShopperProductFigures;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * api/v1 catalogue reads — categories, product list + filters, product detail
 * with variants, and search.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream A, A4.
 *
 * TENANCY: Product and Category are NOT scoped models and null_tenant=>'open'
 * adds no predicate (CLAUDE.md §1), so EVERY query here applies store_id = the
 * route-resolved store EXPLICITLY, and product detail is fetched by
 * where(store_id)+where(id) — never a bare Product::find($id), which would reach
 * every tenant's catalogue (the S19 stock-drain / GAP-243 class of defect).
 *
 * PRICING: the list/detail expose the base `price` and `sale_price` columns and
 * a simple display `final_price`. Flash-sale, coupon and the authoritative
 * line/cart total are computed SERVER-SIDE at cart/checkout (A6/A9) — this read
 * does not invoke Product::getFinalPriceAttribute(), which depends on
 * getCurrentStore() (null for a shopper) and would mis-scope flash sales.
 */
class CatalogueController extends V1Controller
{
    private const MAX_PER_PAGE = 50;

    public function categories(Request $request)
    {
        $store = $this->store($request);

        $rows = Category::where('store_id', $store->id)
            ->where('status', 1)
            ->orderByDesc('trending')->orderBy('name')
            ->get(['id', 'name', 'slug', 'parent_id', 'image_url', 'trending']);

        return $this->success([
            'categories' => $rows->map(fn ($c) => [
                'id'        => (int) $c->id,
                'name'      => $c->name,
                'slug'      => $c->slug,
                'parent_id' => $c->parent_id !== null ? (int) $c->parent_id : null,
                'image_url' => $c->image_url,
                'trending'  => (int) $c->trending,
            ])->all(),
        ], __('Categories loaded.'));
    }

    public function products(Request $request)
    {
        return $this->listProducts($request, false);
    }

    public function search(Request $request)
    {
        if (trim((string) $request->input('q', '')) === '') {
            return $this->error(['code' => 'query_required'], __('A search term is required.'), 200);
        }
        return $this->listProducts($request, true);
    }

    public function show(Request $request, $slug, $productId)
    {
        $store = $this->store($request);

        // store_id + id — never a bare find(), which is cross-tenant.
        $product = Product::where('store_id', $store->id)
            ->where('id', (int) $productId)
            ->where('status', 1)
            ->first();

        if (! $product) {
            return $this->error(['code' => 'not_found'], __('Product not found.'), 200);
        }

        return $this->detailResponse($store, $product);
    }

    /**
     * GAP-V1-05 — product detail BY SLUG.
     *
     * The White-Label app addresses detail by the product SLUG (legacy
     * product/details/{slug}); the id-based show() route is unchanged. Resolve by
     * where(store_id)+where(slug) — never a bare find()/first() over slug alone,
     * which would reach another tenant's catalogue (CLAUDE.md §1, GAP-243 class).
     * Returns the byte-identical body of show() via the shared detailResponse().
     */
    public function showBySlug(Request $request, $slug, $productSlug)
    {
        $store = $this->store($request);

        $product = Product::where('store_id', $store->id)
            ->where('slug', (string) $productSlug)
            ->where('status', 1)
            ->first();

        if (! $product) {
            return $this->error(['code' => 'not_found'], __('Product not found.'), 200);
        }

        return $this->detailResponse($store, $product);
    }

    // ---- helpers ----------------------------------------------------------

    /** The shared product-detail body used by both show() (by id) and showBySlug(). */
    private function detailResponse(Store $store, Product $product)
    {
        $images = ProductImage::where('product_id', $product->id)->get(['id', 'image_url', 'image_path'])
            ->map(fn ($i) => ['id' => (int) $i->id, 'image_url' => $i->image_url])->all();

        $figures = new ShopperProductFigures($store);
        $rows = ProductVariant::where('product_id', $product->id)->get();
        $variants = $rows
            ->map(fn ($v) => $figures->forVariant($product, $v) + [
                'id'              => (int) $v->id,
                'variant'         => $v->variant,
                'sku'             => $v->sku,
                'variation_price' => $this->num($v->variation_price ?? 0),
                'product_stock'   => isset($v->stock) ? (int) $v->stock : null,
            ])->all();

        $data = $this->productArray($product, $figures, $rows) + [
            'description'   => $product->description,
            'detail'        => $product->detail,
            'specification' => $product->specification,
            'brand_id'      => $product->brand_id !== null ? (int) $product->brand_id : null,
            'variant_product' => (int) $product->variant_product,
            'images'        => $images,
            'variants'      => $variants,
            'pricing_note'  => 'display_only_authoritative_at_checkout',
        ];

        return $this->success(['product' => $data], __('Product loaded.'));
    }

    private function listProducts(Request $request, bool $isSearch)
    {
        $store = $this->store($request);

        $query = Product::where('store_id', $store->id)
            ->where('status', 1)
            ->where('product_type', null);

        if ($request->filled('category_id')) {
            $query->where('category_id', (int) $request->category_id);
        }
        if ($request->filled('brand_id')) {
            $query->where('brand_id', (int) $request->brand_id);
        }
        if ($request->filled('q')) {
            $q = (string) $request->q;
            $query->where('name', 'like', '%' . $q . '%');
        }
        if ($request->filled('min_price')) {
            $query->where('price', '>=', (float) $request->min_price);
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', (float) $request->max_price);
        }

        switch ((string) $request->input('sort')) {
            case 'price_asc':  $query->orderBy('price'); break;
            case 'price_desc': $query->orderByDesc('price'); break;
            case 'rating':     $query->orderByDesc('average_rating'); break;
            case 'oldest':     $query->orderBy('id'); break;
            default:           $query->orderByDesc('id');
        }

        $perPage = min((int) $request->input('per_page', 20) ?: 20, self::MAX_PER_PAGE);
        $page = $query->paginate($perPage);

        $figures = new ShopperProductFigures($store);

        return $this->success([
            'products'   => collect($page->items())->map(fn ($p) => $this->productArray($p, $figures))->all(),
            'pagination' => [
                'total'        => $page->total(),
                'per_page'     => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
            ],
            'is_search' => $isSearch,
        ], __('Products loaded.'));
    }

    private function productArray(Product $p, ShopperProductFigures $figures, ?Collection $variants = null): array
    {
        return $figures->forProduct($p, $variants) + [
            'id'             => (int) $p->id,
            'name'           => $p->name,
            'slug'           => $p->slug,
            'category_id'    => $p->category_id !== null ? (int) $p->category_id : null,
            'sale_price'     => $this->num($p->sale_price ?? 0),
            'cover_image_url'=> $p->cover_image_url,
            'average_rating' => $this->num($p->average_rating ?? 0),
            'stock_status'   => $p->stock_status,
            'product_stock'  => isset($p->product_stock) ? (int) $p->product_stock : null,
        ];
    }

    private function num($v): float
    {
        return (float) (is_numeric($v) ? $v : 0);
    }
}
