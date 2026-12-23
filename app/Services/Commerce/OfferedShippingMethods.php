<?php

namespace App\Services\Commerce;

use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\State;
use App\Models\Store;
use App\Services\BillingGeography;
use App\Support\Commerce\CartLineProduct;
use App\Support\Shipping\ShippingMethodKind;
use Illuminate\Support\Collection;

/**
 * Which shipping methods a store offers for one destination.
 *
 * The zone of the country and state, else the country's own zone, else the zone that names no
 * place. Free shipping counts only once the basket reaches its amount (and, for the kinds that need
 * one, with a coupon), and then it is the only method. The web checkout's list
 * (`CartController::get_shipping_data()`), the app's quote and the order writers all ask here.
 */
final class OfferedShippingMethods
{
    /** @return Collection<int, ShippingMethod> */
    public static function forDestination(Store $store, mixed $countryId, mixed $stateId, float $subTotal, bool $hasCoupon): Collection
    {
        $zone = self::zone($store, $countryId, $stateId);
        if ($zone === null) {
            return collect();
        }

        $offered = collect();
        $free = null;
        foreach (ShippingMethod::where('zone_id', $zone->id)->where('store_id', $store->id)->get() as $method) {
            $requires = (string) $method->shipping_requires;
            if (ShippingMethodKind::of($method) !== ShippingMethodKind::FREE_SHIPPING || ! in_array($requires, ['1', '2', '3', '4', '5'], true)) {
                $offered[] = $method;
                continue;
            }
            $needsCoupon = in_array($requires, ['2', '5'], true);
            if ($subTotal >= $method->cost && ($hasCoupon || ! $needsCoupon)) {
                $free = $method;
            }
        }

        return $free !== null ? collect([$free]) : $offered;
    }

    /**
     * Why an order may not be placed with this choice of method, or null.
     *
     * An offered method has to be named, or the shopper would be charged nothing for a delivery the
     * store charges for; and only an offered one may be named, or a shopper could name the store's
     * cheaper method for another country.
     *
     * The destination is read the way the order stores it (`BillingGeography`, which also takes names),
     * so it cannot be written in a form that matches no zone. One that names no known country is refused.
     *
     * @return array{code: string, message: string}|null
     */
    public static function refusal(Store $store, array $billing, array $cart, bool $hasCoupon, mixed $methodId): ?array
    {
        if (! self::isPosted($cart['product_list'] ?? [], $store)) {
            return null;
        }

        $place = BillingGeography::resolveIds(null, $billing['delivery_state'] ?? null, $billing['delivery_country'] ?? null);
        if ($place['country_id'] === null) {
            return ['code' => 'address_not_found', 'message' => __('Address not found.')];
        }
        // A state of another country says nothing about this address.
        if ($place['state_id'] !== null
            && (int) State::where('id', $place['state_id'])->value('country_id') !== $place['country_id']) {
            $place['state_id'] = null;
        }
        // Where the charge depends on the state, an address without one would match no zone and ship free.
        if ($place['state_id'] === null && ShippingZone::where('store_id', $store->id)
            ->where('country_id', $place['country_id'])->whereNotNull('state_id')->exists()) {
            return ['code' => 'address_not_found', 'message' => __('Address not found.')];
        }
        $offered = self::forDestination(
            $store, $place['country_id'], $place['state_id'], (float) ($cart['sub_total'] ?? 0), $hasCoupon
        );

        if (empty($methodId)) {
            return $offered->isEmpty() ? null
                : ['code' => 'shipping_method_required', 'message' => __('Please choose a shipping method.')];
        }

        return $offered->contains(fn (ShippingMethod $m) => is_scalar($methodId) && (string) $m->id === (string) $methodId) ? null
            : ['code' => 'shipping_method_unavailable', 'message' => __('This shipping method is not available for your address.')];
    }

    /** Is this the store's "Free shipping" that only a coupon opens? */
    public static function needsCoupon(Store $store, mixed $methodId): bool
    {
        $method = is_scalar($methodId)
            ? ShippingMethod::where('id', $methodId)->where('store_id', $store->id)->whereIn('shipping_requires', ['2', '5'])->first()
            : null;

        return ShippingMethodKind::of($method) === ShippingMethodKind::FREE_SHIPPING;
    }

    /** A basket of digital goods only has nothing to deliver. */
    public static function isPosted(iterable $lines, Store $store): bool
    {
        foreach ($lines as $line) {
            $product = CartLineProduct::ofStore(data_get($line, 'product_id'), $store->id);
            if ($product !== null && $product->product_type !== 'digital') {
                return true;
            }
        }

        return false;
    }

    private static function zone(Store $store, mixed $countryId, mixed $stateId): ?ShippingZone
    {
        $zones = fn () => ShippingZone::where('store_id', $store->id);
        $blank = fn (string $column) => fn ($q) => $q->where($column, '')->orWhereNull($column);

        return $zones()->where('country_id', $countryId)->where('state_id', $stateId)->first()
            ?? $zones()->where('country_id', $countryId)->whereNull('state_id')->first()
            ?? $zones()->where($blank('country_id'))->where($blank('state_id'))->first();
    }
}
