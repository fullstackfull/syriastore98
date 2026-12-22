<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShippingMethod extends Model
{
    use HasFactory, Cachable;

    /**
     * `GAP-262` — `method_type` IS FILLABLE, AND THAT IS A DECISION RATHER THAN AN OVERSIGHT.
     *
     * It is the method's stable, non-display identity ({@see \App\Support\Shipping\ShippingMethodKind}),
     * which the storefront's two pricing doors read instead of the merchant-typed `method_name`.
     * Mass-assignable because both writers reach it through `create()`/`updateOrCreate()`
     * (`ShippingZoneController`, `SettingController`), and no handler in this codebase passes
     * `$request->all()` into this model — each builds an explicit array.
     *
     * It is also not a privilege: declaring what kind one's OWN shipping method is, is exactly the
     * capability GAP-262's fix exists to give a merchant, and `ShippingMethodKind::of()` VALIDATES
     * what it reads — a value naming no known kind resolves as UNKNOWN rather than being trusted.
     * `cost`, a column that decides money outright, has been fillable here all along.
     *
     * **A `create()` carrying this key against a database that has not run the column's migration is
     * a SQL error**, which is why both writers take the key from
     * `ShippingMethodKind::identityForPostedValue()` / `::identityFor()` — each returns `[]` when
     * the column is absent.
     */
    protected $fillable = [
        'method_name', 'method_type', 'zone_id', 'cost', 'product_cost', 'calculation_type', 'shipping_requires',  'store_id'
    ];


    public static function freeShipping()
    {
        $modules = [
            '1' => __('N/A'),
            '2' => __('A valid free shipping coupon'),
            '3' => __('A minimum order amount'),
            '4' => __('A minimum order amount OR a coupon'),
            '5' => __('A minimum order amount AND a coupon'),
        ];
        return $modules;
    }
}
