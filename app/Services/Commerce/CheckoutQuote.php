<?php

namespace App\Services\Commerce;

use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\CartController;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Store;
use App\Models\Utility;
use App\Services\OrderTaxResolver;
use App\Support\Commerce\OrderPriceComponents;
use App\Support\Commerce\StorePlan;
use App\Models\Plan;
use Illuminate\Http\Request;

/**
 * What an order would cost if it were placed now.
 *
 * It asks the same engines in the same order as `ApiController::place_order()` -- the basket, the
 * coupon, then the delivery charge -- and adds them up the same way, so the shopper is shown the
 * figures the order will record. `CheckoutQuoteTest` places every quoted order and compares.
 *
 * The caller has already established who the shopper is; the engines read the same signed-in shopper.
 */
final class CheckoutQuote
{
    /** @return array<string, mixed> */
    public function for(Store $store, Customer $customer, ?DeliveryAddress $address, mixed $methodId, ?string $couponCode): array
    {
        $api = app(ApiController::class);
        $billing = self::billingFor($customer, $address);
        $request = Request::create('/', 'POST', [
            'customer_id' => $customer->id,
            'shipping_final_price' => 0,
            'billing_info' => $billing,
            'method_id' => $methodId,
        ]);

        $cart = (array) ($api->cart_list($request, $store->slug)->getData()->data ?? []);
        $lines = (array) ($cart['product_list'] ?? []);
        if ($lines === []) {
            return ['empty' => true];
        }

        $couponAmount = 0.0;
        $couponRefusal = null;
        $couponAccepted = false;
        if ($couponCode !== null) {
            $request->request->add(['coupon_code' => $couponCode, 'sub_total' => $cart['final_price'] ?? 0]);
            $answer = $api->apply_coupon($request, $store->slug)->getData();
            $applied = (array) ($answer->data ?? []);
            if (! empty($applied['final_price'])) {
                $couponAmount = self::number($applied['amount'] ?? 0);
                $couponAccepted = true;
            } else {
                $request->request->remove('coupon_code'); // the tax is not worked out with a refused coupon
                $couponRefusal = (string) ($applied['message'] ?? __('This coupon cannot be applied to your basket right now.'));
            }
        }

        $owner = StorePlan::ownerOf($store);
        $plan = $owner && $owner->type === 'admin' ? Plan::find($owner->plan_id) : null;
        $shipsByMethod = ($plan->shipping_method ?? 'off') === 'on';
        $posted = OfferedShippingMethods::isPosted($lines, $store);

        $methods = [];
        $delivery = 0.0;
        $tax = (new OrderTaxResolver())->resolve($cart);
        $refusal = null;
        if ($shipsByMethod) {
            if ($address !== null && $posted) {
                $offered = OfferedShippingMethods::forDestination(
                    $store, $address->country_id, $address->state_id, self::number($cart['sub_total'] ?? 0), $couponAccepted
                );
                foreach ($offered as $method) {
                    $methods[] = [
                        'id' => (int) $method->id,
                        'title' => (string) $method->method_name,
                        'charge' => $this->charge($request, $store, $method->id)['delivery'],
                    ];
                }
                $refusal = OfferedShippingMethods::refusal($store, $billing, $cart, $couponAccepted, $methodId);
            }
            if (! empty($methodId) && ($refusal['code'] ?? null) !== 'shipping_method_unavailable') {
                ['delivery' => $delivery, 'tax' => $tax] = $this->charge($request, $store, $methodId);
            }
        }
        // `apply_coupon()` behaves differently once a delivery charge has been read in the same request.
        \Session::forget('shipping_method');

        $total = $shipsByMethod
            ? max(0, self::number($cart['total_sub_price'] ?? 0) + $delivery - $couponAmount)
            : max(0, self::number($cart['total_final_price'] ?? 0) - $couponAmount);

        return [
            'empty' => false,
            'subtotal' => OrderPriceComponents::productPriceFor($total, $tax, $delivery, $couponAmount),
            'discount' => round($couponAmount, 4),
            'shipping' => round($delivery, 4),
            'tax' => round($tax, 4),
            'total' => round($total, 4),
            'address_required' => $address === null,
            'shipping_required' => $methods !== [],
            'shipping_methods' => $methods,
            'shipping_method_id' => $refusal === null && ! empty($methodId) && $methods !== [] ? (int) $methodId : null,
            'shipping_refusal' => $refusal,
            'coupon' => $couponCode === null ? null : [
                'code' => $couponCode,
                'accepted' => $couponAccepted,
                'message' => $couponRefusal,
            ],
            'cash_on_delivery' => self::takesCash($store, $lines),
        ];
    }

    /** The order's address block, in the words `place_order()` stores it under. */
    public static function billingFor(Customer $customer, ?DeliveryAddress $address): array
    {
        if ($address === null) {
            return [];
        }
        [$first, $last] = array_pad(preg_split('/\s+/u', trim((string) $address->full_name), 2), 2, '');
        $block = [
            'firstname' => $first !== '' ? $first : (string) $customer->first_name,
            'lastname' => $first !== '' ? $last : (string) $customer->last_name,
            'email' => (string) $customer->email,
            'billing_user_telephone' => (string) ($address->phone ?: $customer->mobile),
            'billing_postecode' => $address->postcode, // the column's own spelling
            'delivery_postcode' => $address->postcode,
        ];
        foreach (['billing', 'delivery'] as $side) {
            $block[$side . '_address'] = $address->address;
            $block[$side . '_country'] = $address->country_id;
            $block[$side . '_state'] = $address->state_id;
            $block[$side . '_city'] = $address->city_id;
        }

        return $block;
    }

    /** Cash on delivery: the store has it on, and there is something to hand over (`payment_list()`'s rule). */
    public static function takesCash(Store $store, iterable $lines): bool
    {
        if (Utility::GetValueByName('is_cod_enabled', $store->id) !== 'on') {
            return false;
        }
        foreach ($lines as $line) {
            if (! OfferedShippingMethods::isPosted([$line], $store)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{delivery: float, tax: float} */
    private function charge(Request $request, Store $store, mixed $methodId): array
    {
        $request->merge(['method_id' => $methodId]);
        $answer = json_decode((new CartController())->get_shipping_method($request, $store->slug)->getContent(), true) ?: [];

        return [
            'delivery' => self::number($answer['total_final_price'] ?? 0),
            'tax' => self::number($answer['final_tax_price'] ?? 0),
        ];
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
