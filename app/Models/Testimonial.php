<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Testimonial extends Model
{
    use HasFactory, Cachable;

    protected $fillable = [
        'user_id', 'category_id', 'product_id', 'rating_no', 'title', 'description', 'status', 'avatar', 'username',
        /*
         * `CUST-005`. REQUIRED here even though the two storefront writers assign these as
         * properties rather than through `create()`: Laravel SILENTLY DISCARDS an unfillable key,
         * which is the trap `App\Models\Order`'s own `$fillable` records twice in comments
         * (`created_by`, `order_source`). A future `Testimonial::create([...])` would otherwise
         * drop the verification without erroring, and the badge would simply never appear.
         */
        'verified_purchase', 'verified_order_id',
    ];

    public function MainCategoryData()
    {
        return $this->hasOne(Category::class, 'id', 'category_id');
    }

    public function ProductData()
    {
        return $this->hasOne(Product::class, 'id', 'product_id');
    }

    public function UserData()
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }

    /**
     * `$no` lost a default `$id` never had, so PHP already required both -- and `$no` is unread in
     * the body either way. Arity-identical; `NoOptionalBeforeRequiredParameterTest` holds the rule.
     * The method has no caller.
     */
    public static function ProductReview($no, $id)
    {
        $product_review = Testimonial::where('product_id',$id)->first();
        return view('front_end.sections.pages.product_review', compact('product_review'))->render();
    }

    /**
     * `P01-E1` — THE ONE WRITE-REACHING BARE-KEY `Product` RESOLUTION WITH NO STRUCTURAL CONTROL OF
     * ITS OWN, AND IT IS A CROSS-TENANT WRITE WHEN A CALLER FORGETS.
     * =============================================================================================
     *
     * `P01-E1`'s criterion is *"Product and variant ownership is checked on every reachable
     * mutation"*, and its remaining residual is the per-site classification of the 148 declared
     * bare-key resolutions. Classified for the MUTATING ones on 2026-12-13: five of the 148 reach a
     * write, and four are already authorised where they stand — `ProductController::store()` writes
     * a product it created itself, `::update()`'s two sites re-resolve a route-bound product behind
     * `MerchantPermissions::allowsAny()` and its ownership block, and `WoocomProductController`
     * refuses explicitly on `store_id`. **This was the fifth, and the only one whose safety rested
     * entirely on its callers.**
     *
     * `Testimonial::where('product_id', $id)` carries NO store predicate — `Testimonial` is absent
     * from `config/tenancy.php`'s `scoped_models` and so is `Product`, so neither read is filtered
     * for any principal — and the average computed from every store's rows was then written onto
     * whichever product that id named. `GAP-193` / `CUST-005` measured it: a merchant updating their
     * OWN review of ANOTHER store's product drove store B's `average_rating` **5 -> 1**, HTTP 200.
     * That was closed at the six writers, by `App\Support\Commerce\ReviewTargetOwnership`, and
     * this method was left resting on them — *"a seventh writer has something obvious to call"* is
     * the shared predicate's own argument, and a seventh writer that forgets re-opens this.
     *
     * **THE AGGREGATION IS NOW SCOPED TO THE PRODUCT'S OWN STORE, which makes the write
     * self-authorising and needs no argument from the caller.** A row belonging to a different
     * store cannot move this product's average whatever the caller checked, which is the structural
     * control `P01-E1`'s Gap says the census is a fallback for.
     *
     * **NULL `store_id` IS INCLUDED, NOT EXCLUDED, and that is the difference between a control and
     * a regression.** The column is nullable and legacy rows carry NULL, so excluding them would
     * silently change a displayed average on real data. Only a row that PROVABLY belongs to another
     * store is dropped.
     *
     * **A WEAKER RULE WAS CONSIDERED AND REJECTED ON A MEASUREMENT**: refusing the write when no
     * aggregated row belongs to the product's store would not have caught `GAP-193`'s own case,
     * because the victim product had genuine reviews of its own (its average was 5 before the
     * forgery). Scoping the aggregation does catch it.
     *
     * And the product is null-guarded: `Product::find()` on an id with no row raised *"Attempt to
     * write property on null"* here, so an absent product was a 500 rather than nothing to do.
     */
    public static function AvregeRating($product_id = 0)
    {
        $Product = Product::find($product_id);

        if (empty($Product)) {
            return;
        }

        $rating = Testimonial::where('product_id', $product_id)
            ->where(function ($q) use ($Product) {
                $q->whereNull('store_id')->orWhere('store_id', $Product->store_id);
            })
            ->get();

        if($rating) {
            $rating = array_column($rating->toArray(), 'rating_no');            
            $user = count($rating);
            if($user > 0) {
                $rating_sum = array_sum($rating);                
                $avg_rating = $rating_sum/$user;

                $Product->average_rating = number_format($avg_rating,0);
                $Product->save();
            }
        }
    }
}
