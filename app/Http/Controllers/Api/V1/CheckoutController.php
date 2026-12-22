<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\DeliveryAddress;
use App\Services\Commerce\CheckoutQuote;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The customer app's checkout: what the basket will cost, and placing it.
 *
 * The app names one of the shopper's saved addresses, a shipping method and a coupon code; every
 * figure and every word of the address on the order is the server's. `place_order()` stays the one
 * writer of the order.
 */
class CheckoutController extends V1Controller
{
    /** What the basket would cost with this address, method and coupon. Nothing is written. */
    public function quote(Request $request, CheckoutQuote $quotes)
    {
        if ($refused = $this->invalid($request)) {
            return $refused;
        }
        $address = $this->address($request);
        if ($address === null && $request->filled('address_id')) {
            return $this->refuse('address_not_found', __('Address not found.'));
        }

        $quote = $quotes->for($this->store($request), $this->customer($request), $address, $request->input('method_id'), $this->coupon($request));

        return $quote['empty']
            ? $this->refuse('cart_empty', __('Cart is empty.'))
            : $this->success(['quote' => $quote], __('Checkout loaded.'));
    }

    /**
     * Place the order.
     *
     * The basket is quoted again first, so that a coupon or method that stopped applying since the
     * shopper looked is an answer they can read, and not an order at another price. `expected_total`
     * is the total the shopper was shown.
     */
    public function place(Request $request, $slug, CheckoutQuote $quotes)
    {
        if ($refused = $this->invalid($request, placing: true)) {
            return $refused;
        }
        $address = $this->address($request);
        if ($address === null) {
            return $this->refuse('address_not_found', __('Address not found.'));
        }

        $store = $this->store($request);
        $customer = $this->customer($request);
        $coupon = $this->coupon($request);
        $method = $request->input('method_id');

        $quote = $quotes->for($store, $customer, $address, $method, $coupon);
        $refusal = match (true) {
            // `place_order()` says why.
            $quote['empty'] => null,
            ! $quote['cash_on_delivery'] => ['code' => 'payment_method_unavailable', 'message' => __('Cash on delivery is not available for this order.')],
            // First, because a coupon can be what offers the method.
            $coupon !== null && ! $quote['coupon']['accepted'] => ['code' => 'coupon_refused', 'message' => $quote['coupon']['message']],
            $quote['shipping_refusal'] !== null => $quote['shipping_refusal'],
            $request->filled('expected_total') && abs($quote['total'] - (float) $request->input('expected_total')) >= 0.01
                => ['code' => 'total_changed', 'message' => __('The total has changed. Please review your order and try again.')],
            default => null,
        };
        if ($refusal !== null) {
            return $this->error($refusal + ['quote' => $quote], $refusal['message'], 200);
        }

        // `place_order()` reads more keys than these; none of them may arrive in the address bar.
        $request->query->replace([]);
        $request->attributes->set('quoted', true);
        $request->replace([
            'customer_id' => $customer->id,
            'payment_type' => 'cod',
            'billing_info' => CheckoutQuote::billingFor($customer, $address),
            'method_id' => $method,
            'coupon_info' => $coupon === null ? null : ['coupon_code' => $coupon],
            'additional_note' => $request->input('note'),
        ]);

        return app(ApiController::class)->place_order($request, $slug);
    }

    /** The shopper's own address in this store, by the id they sent. */
    private function address(Request $request): ?DeliveryAddress
    {
        return $request->filled('address_id')
            ? DeliveryAddress::where('id', (int) $request->input('address_id'))
                ->where('customer_id', $this->customer($request)->id)
                ->where(fn ($q) => $q->where('store_id', $this->store($request)->id)->orWhereNull('store_id'))
                ->first()
            : null;
    }

    private function coupon(Request $request): ?string
    {
        $code = trim((string) $request->input('coupon_code'));

        return $code === '' ? null : $code;
    }

    private function invalid(Request $request, bool $placing = false)
    {
        $checked = Validator::make($request->all(), [
            'address_id' => [$placing ? 'required' : 'nullable', 'integer'],
            'method_id' => 'nullable|integer',
            'coupon_code' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:1000',
            'expected_total' => 'nullable|numeric',
            'payment_type' => 'nullable|in:cod',
        ]);

        return $checked->fails() ? $this->refuse('validation', $checked->errors()->first()) : null;
    }

    private function refuse(string $code, string $message)
    {
        return $this->error(['code' => $code, 'message' => $message], $message, 200);
    }
}
