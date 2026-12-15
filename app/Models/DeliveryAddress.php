<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliveryAddress extends Model
{
    use HasFactory, Cachable;

    protected $fillable =
    [ 'company_name', 'country_id', 'state_id', 'city_id', 'customer_id', 'title',
    'address', 'postcode', 'default_address',
     'type', 'full_name', 'phone', 'delivery_instructions','store_id'];

    protected $appends = ["country_name", "state_name", "city_name"];

    /**
     * `type` => the label a shopper picked, as ONE map.  P4-F097.
     * =============================================================================================
     *
     * `delivery_addresses.type` carries its own meaning in the schema -- the column's comment is
     * `0 => home / 1 => work / 2 => other` -- and nothing turned that integer back into words. The
     * storefront printed `$address->address_type`, an attribute this model does not have, so every
     * saved address rendered with a BLANK heading, and the template's optimistic jQuery wrote the
     * raw select value, so the same card read `1` for one page view and nothing afterwards.
     *
     * IT LIVES HERE, NOT IN THE TEMPLATE, because the storefront needs it in two places (the card
     * and the edit form) and the map had already been written out twice by the time the bug was
     * found. The same lesson as `P4-F039` the same day: a duplicated map drifts.
     *
     * DELIBERATELY NOT IN `$appends`. This model is serialised into API responses, and appending a
     * field would be a contract addition no consumer asked for. A caller that wants the label asks
     * for it.
     *
     * `0` is the column's DEFAULT, so a row that never recorded a choice reads as Home -- which is
     * what the schema says that value means. A value outside the three is not guessed at.
     *
     * NOT PUT THROUGH `__()`, AND THAT IS MEASURED RATHER THAN LAZY. The three words are the exact
     * literals `address-form.blade.php` has always shown, so this introduces no copy change -- and
     * `__('Home')` would be WRONG here: `resources/lang/ar.json` already maps `Home` to
     * `الرئيسية`, the HOME PAGE, because the storefront navigation owns that key. A JSON language
     * file keys on the English string, so one key cannot carry both senses, and translating an
     * address label as "home page" is a worse defect than leaving the label in English -- which is
     * what the select has shown an Arabic shopper all along. (`Work` has no Arabic entry at all;
     * `Other` does.) Giving these labels real Arabic needs new English copy, which is a product
     * decision and not part of P4-F097.
     */
    public function getTypeLabelAttribute(): string
    {
        return [
            0 => 'Home',
            1 => 'Work',
            2 => 'Other',
        ][(int) $this->type] ?? '';
    }


    public function getCountryNameAttribute()
    {
        $CountryData_name = '';
        if(!empty($this->country_id)){

        $country = Country::find($this->country_id);
            if(!empty($country)) {
                $CountryData_name = $country->name;
            }
        }
        return $CountryData_name ?? '';
    }

    public function getStateNameAttribute()
    {
        $StateyData_name = '';
        $Statey = State::find($this->state_id);
        if(!empty($Statey)) {
            $StateyData_name = $Statey->name;
        }
        return $StateyData_name ?? '';
    }

    public function getCityNameAttribute()
    {
        $CityData_name = '';
        $CityData_name = $this->city_id;
        $City_data = City::find($this->city_id);
        if(!empty($City_data)) {
            $CityData_name = $City_data->name;
        }

        return $CityData_name ?? '';
    }

    public function CountryData()
    {
        return $this->hasOne(Country::class, 'id', 'country_id')->select('name');
    }

    public function StateData()
    {
        return $this->hasOne(State::class, 'id', 'state_id')->select('name');
    }

    public function UserData()
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }

    
}