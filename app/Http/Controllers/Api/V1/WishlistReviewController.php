<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Models\Testimonial;
use App\Models\Wishlist;
use App\Support\Commerce\ReviewEligibility;
use App\Support\Commerce\VerifiedPurchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * api/v1 wishlist + product reviews.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream A, A5.
 *
 * Wishlist rows are keyed to the authenticated customer (customer()->id) and the
 * route-resolved store, never to a request-supplied customer_id (the wishlist
 * takeover trap CLAUDE.md records). The referenced product must belong to the
 * store — Product is unscoped, so it is fetched where(id)+where(store_id), never
 * a bare find(). Review creation reuses the existing central controls
 * (ReviewEligibility, VerifiedPurchase) and sets user_id/category_id/status
 * server-side, never from the caller.
 */
class WishlistReviewController extends V1Controller
{
    public function wishlist(Request $request)
    {
        $c = $this->customer($request);
        $store = $this->store($request);

        $productIds = Wishlist::where('customer_id', $c->id)->where('store_id', $store->id)
            ->orderByDesc('id')->pluck('product_id')->all();

        // Resolve the products within THIS store (so a stale cross-store id never leaks).
        $products = Product::where('store_id', $store->id)->whereIn('id', $productIds)->where('status', 1)->get();
        $byId = $products->keyBy('id');

        $items = [];
        foreach ($productIds as $pid) {
            if ($p = $byId->get($pid)) {
                $price = (float) (is_numeric($p->price) ? $p->price : 0);
                $sale = (float) (is_numeric($p->sale_price) ? $p->sale_price : 0);
                $items[] = [
                    'product_id'      => (int) $p->id,
                    'name'            => $p->name,
                    'price'           => $price,
                    'final_price'     => ($sale > 0 && $sale < $price) ? $sale : $price,
                    'cover_image_url' => $p->cover_image_url,
                ];
            }
        }

        return $this->success(['wishlist' => $items, 'count' => count($items)], __('Wishlist loaded.'));
    }

    public function add(Request $request)
    {
        $c = $this->customer($request);
        $store = $this->store($request);

        $validator = Validator::make($request->all(), ['product_id' => 'required|integer']);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }

        $product = Product::where('id', (int) $request->product_id)->where('store_id', $store->id)->first();
        if (! $product) {
            return $this->error(['code' => 'not_found'], __('Product not found.'), 200);
        }

        $exists = Wishlist::where('customer_id', $c->id)->where('store_id', $store->id)
            ->where('product_id', $product->id)->exists();
        if (! $exists) {
            $w = new Wishlist();
            $w->customer_id = $c->id;      // from the principal, never request input
            $w->product_id = $product->id;
            $w->store_id = $store->id;
            $w->status = 1;
            $w->save();
        }

        $count = Wishlist::where('customer_id', $c->id)->where('store_id', $store->id)->count();

        return $this->success(['added' => true, 'count' => $count], __('Added to wishlist.'));
    }

    public function remove(Request $request, $slug, $productId)
    {
        $c = $this->customer($request);
        $store = $this->store($request);

        Wishlist::where('customer_id', $c->id)->where('store_id', $store->id)
            ->where('product_id', (int) $productId)->delete();

        $count = Wishlist::where('customer_id', $c->id)->where('store_id', $store->id)->count();

        return $this->success(['removed' => true, 'count' => $count], __('Removed from wishlist.'));
    }

    /** Public: approved reviews for a product of this store. */
    public function reviews(Request $request, $slug, $productId)
    {
        $store = $this->store($request);

        $product = Product::where('id', (int) $productId)->where('store_id', $store->id)->first();
        if (! $product) {
            return $this->error(['code' => 'not_found'], __('Product not found.'), 200);
        }

        $rows = Testimonial::where('product_id', $product->id)->where('store_id', $store->id)
            ->where('status', 1)->orderByDesc('id')->get();

        $reviews = $rows->map(fn ($t) => [
            'id'                => (int) $t->id,
            'rating_no'         => (int) $t->rating_no,
            'title'             => $t->title,
            'description'       => $t->description,
            'username'          => $t->username,
            'verified_purchase' => (bool) $t->verified_purchase,
        ])->all();

        $avg = count($reviews) ? round(array_sum(array_column($reviews, 'rating_no')) / count($reviews), 2) : 0;

        return $this->success([
            'reviews'        => $reviews,
            'count'          => count($reviews),
            'average_rating' => $avg,
        ], __('Reviews loaded.'));
    }

    /** Authenticated: create a review, reusing the central eligibility + verified-purchase controls. */
    public function addReview(Request $request, $slug, $productId)
    {
        $c = $this->customer($request);
        $store = $this->store($request);

        $validator = Validator::make($request->all(), [
            'rating_no'   => 'required|numeric|between:1,5',
            'title'       => 'required|string|max:255',
            'description' => 'required|string|max:2000',
        ]);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }

        $product = Product::where('id', (int) $productId)->where('store_id', $store->id)->first();
        if (! $product) {
            return $this->error(['code' => 'not_found'], __('Product not found.'), 200);
        }

        // Same central gate the storefront add_review/product_rating use (per-store, off by default).
        if (! ReviewEligibility::allows($c->id, $product->id, $store->id)) {
            return $this->error(['code' => 'not_eligible', 'message' => ReviewEligibility::refusalMessage()], ReviewEligibility::refusalMessage(), 200);
        }

        $verifiedOrderId = VerifiedPurchase::orderIdFor($c->id, $product->id, $store->id);

        $t = new Testimonial();
        $t->user_id = $c->id;                       // the authenticated customer
        $t->category_id = $product->category_id;    // derived from the product, not the caller
        $t->product_id = $product->id;
        $t->rating_no = (int) $request->rating_no;
        $t->title = $request->title;
        $t->description = $request->description;
        $t->username = trim((string) $c->first_name . ' ' . (string) $c->last_name);
        $t->verified_purchase = $verifiedOrderId !== null;
        $t->verified_order_id = $verifiedOrderId;
        $t->status = 1;                             // server-set, never the caller's
        $t->store_id = $store->id;
        $t->save();

        return $this->success(['review_id' => (int) $t->id, 'verified_purchase' => $verifiedOrderId !== null], __('Review added.'));
    }
}
