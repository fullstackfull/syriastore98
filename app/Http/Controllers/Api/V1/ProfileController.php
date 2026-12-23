<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\DeliveryAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * api/v1 shopper profile and delivery addresses.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream A, A3.
 *
 * Every row is keyed to the AUTHENTICATED customer (customer()->id), never to a
 * request-supplied id — the guard-class / request-id trap CLAUDE.md §1 records
 * (the legacy add_address/change_address took customer_id from the request, so a
 * merchant or driver token planted or demoted a shopper's addresses). DeliveryAddress
 * is not a scoped model, so customer_id is the ownership predicate and store_id is
 * applied as defence in depth.
 */
class ProfileController extends V1Controller
{
    public function show(Request $request)
    {
        $c = $this->customer($request);

        return $this->success(['customer' => $this->customerArray($c)], __('Profile loaded.'));
    }

    public function update(Request $request)
    {
        $c = $this->customer($request);

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|required|string|max:255',
            'last_name'  => 'nullable|string|max:255',
            'mobile'     => 'sometimes|required|string|max:40',
        ]);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }

        if ($request->filled('first_name')) {
            $c->first_name = $request->first_name;
        }
        if ($request->has('last_name')) {
            $c->last_name = $request->last_name;
        }
        if ($request->filled('mobile')) {
            $c->mobile = $request->mobile;
        }
        $c->save();

        return $this->success(['customer' => $this->customerArray($c)], __('Profile updated.'));
    }

    public function addresses(Request $request)
    {
        $c = $this->customer($request);

        $rows = DeliveryAddress::where('customer_id', $c->id)
            ->orderByDesc('default_address')->orderByDesc('id')->get();

        return $this->success(['addresses' => $rows->map(fn ($a) => $this->addressArray($a))->all()], __('Addresses loaded.'));
    }

    public function storeAddress(Request $request)
    {
        $c = $this->customer($request);
        $store = $this->store($request);

        if ($fail = $this->validateAddress($request)) {
            return $fail;
        }

        $a = new DeliveryAddress();
        $this->fillAddress($a, $request);
        $a->customer_id = $c->id;      // ownership from the principal, never request input
        $a->store_id = $store->id;
        $a->save();

        $this->reconcileDefault($a, $c->id);

        return $this->success(['address' => $this->addressArray($a->fresh())], __('Address added.'));
    }

    public function updateAddress(Request $request, $slug, $addressId)
    {
        $c = $this->customer($request);

        // The row must belong to THIS customer; otherwise it does not exist for them.
        $a = DeliveryAddress::where('id', (int) $addressId)->where('customer_id', $c->id)->first();
        if (! $a) {
            return $this->error(['code' => 'not_found'], __('Address not found.'), 200);
        }

        if ($fail = $this->validateAddress($request)) {
            return $fail;
        }

        $this->fillAddress($a, $request);
        $a->save();

        $this->reconcileDefault($a, $c->id);

        return $this->success(['address' => $this->addressArray($a->fresh())], __('Address updated.'));
    }

    public function deleteAddress(Request $request, $slug, $addressId)
    {
        $c = $this->customer($request);

        $a = DeliveryAddress::where('id', (int) $addressId)->where('customer_id', $c->id)->first();
        if (! $a) {
            return $this->error(['code' => 'not_found'], __('Address not found.'), 200);
        }
        $a->delete();

        return $this->success(['deleted' => true], __('Address deleted.'));
    }

    // ---- helpers ----------------------------------------------------------

    private function validateAddress(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title'    => 'required|string|max:255',
            'address'  => 'required|string|max:1000',
            // Each place must lie in the one above it: the delivery charge is read from the country and state.
            'country'  => 'bail|required|integer|exists:countries,id',
            'state'    => ['bail', 'required', 'integer', Rule::exists('states', 'id')->where('country_id', (int) $request->input('country'))],
            'city'     => ['bail', 'required', 'integer', Rule::exists('cities', 'id')->where('state_id', (int) $request->input('state'))],
            // The column is a whole number.
            'postcode' => 'bail|required|digits_between:1,9',
        ]);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }
        return null;
    }

    private function fillAddress(DeliveryAddress $a, Request $request): void
    {
        $a->title = $request->title;
        $a->address = $request->address;
        $a->country_id = $request->country;
        $a->state_id = $request->state;
        $a->city_id = $request->city;
        $a->postcode = $request->postcode;
        $a->default_address = $request->boolean('default_address') ? 1 : 0;
        if ($request->filled('full_name')) {
            $a->full_name = $request->full_name;
        }
        if ($request->filled('phone')) {
            $a->phone = $request->phone;
        }
    }

    /** If this row is the default, demote the customer's other addresses — scoped to the owner. */
    private function reconcileDefault(DeliveryAddress $a, int $customerId): void
    {
        if ((int) $a->default_address === 1) {
            DeliveryAddress::where('customer_id', $customerId)
                ->where('id', '!=', $a->id)
                ->update(['default_address' => 0]);
        }
    }

    private function customerArray($c): array
    {
        return [
            'id'         => (int) $c->id,
            'first_name' => $c->first_name,
            'last_name'  => $c->last_name,
            'name'       => trim((string) $c->first_name . ' ' . (string) $c->last_name),
            'email'      => $c->email,
            'mobile'     => $c->mobile,
        ];
    }

    private function addressArray(DeliveryAddress $a): array
    {
        return [
            'id'              => (int) $a->id,
            'title'           => $a->title,
            'address'         => $a->address,
            'country_id'      => $a->country_id !== null ? (int) $a->country_id : null,
            'state_id'        => $a->state_id !== null ? (int) $a->state_id : null,
            'city_id'         => $a->city_id !== null ? (int) $a->city_id : null,
            'country'         => $a->country_name,
            'state'           => $a->state_name,
            'city'            => (string) $a->city_name,
            'postcode'        => $a->postcode,
            'full_name'       => $a->full_name,
            'phone'           => $a->phone,
            'default_address' => (int) $a->default_address,
        ];
    }
}
