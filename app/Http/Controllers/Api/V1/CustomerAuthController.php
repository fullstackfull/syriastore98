<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Customer;
use App\Scopes\StoreScope;
use App\Support\Accounts\AccountSuspension;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * api/v1 customer identity — register, login, logout.
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — Stream A, A2.
 *
 * Reuses Store Syria's existing Customer model, `customers` guard and Sanctum
 * tokens — no new auth system (Amendment 04 §5). Register and login are
 * STORE-SCOPED by construction: both resolve the account only within the
 * route-resolved store, closing the legacy storefront login's reliance on a
 * global `Auth::guard('customers')->attempt(['email'=>…])` (which, with
 * null_tenant=>'open' adding no predicate during an unauthenticated attempt,
 * matches by email across every tenant — CLAUDE.md §1). Password recovery is
 * served by the existing, already store-scoped and throttled
 * Api\AuthController::forgot_password_* handlers, reached by v1 route delegation
 * so there is a single OTP implementation.
 *
 * A newly-registered account ALWAYS carries store_id = the resolved store, so
 * this surface can never produce the null-store_id row that the resolver treats
 * permissively.
 */
class CustomerAuthController extends V1Controller
{
    private const TOKEN_NAME = 'v1_customer';

    // A fixed, valid bcrypt hash (of the literal 'timing-equaliser') used to
    // equalise login timing on the "no such account" path. It authenticates
    // nothing — no supplied password can be this literal's hash by accident.
    private const DUMMY_HASH = '$2y$10$mgcAHPSs60x2kKbY51EmWupPUcYg7XMXkGvay28y7j8jNkGUbgWZu';

    public function register(Request $request)
    {
        $store = $this->store($request);

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name'  => 'nullable|string|max:255',
            'email'      => 'required|string|email|max:255',
            'mobile'     => 'required|string|max:40',
            'password'   => 'required|string|min:6',
        ]);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }

        // Per-store email uniqueness, checked EXPLICITLY against this store (the
        // global scope adds no predicate for an unauthenticated request). Trashed
        // rows count as taken so recovery stays unambiguous.
        $taken = Customer::withoutGlobalScope(StoreScope::class)
            ->withTrashed()
            ->where('store_id', $store->id)
            ->where('email', $request->email)
            ->exists();
        if ($taken) {
            return $this->error(['code' => 'email_taken'], __('An account already exists for this email address.'), 200);
        }

        $customer = new Customer();
        $customer->first_name = $request->first_name;
        $customer->last_name  = $request->last_name;
        $customer->email      = $request->email;
        $customer->mobile     = $request->mobile;
        $customer->type       = 'customer';
        $customer->register_type = 'email';
        $customer->password   = bcrypt($request->password);
        // Tenant and owner come from the resolved store, never from the request.
        $customer->store_id   = $store->id;
        $customer->created_by = $store->created_by;
        $customer->save();

        return $this->success(
            $this->issue($customer),
            __('Registered successfully.')
        );
    }

    public function login(Request $request)
    {
        $store = $this->store($request);

        $validator = Validator::make($request->all(), [
            'email'    => 'required|string|email',
            'password' => 'required|string',
        ]);
        if ($validator->fails()) {
            return $this->error(['code' => 'validation', 'message' => $validator->errors()->first()], $validator->errors()->first(), 200);
        }

        // STORE-SCOPED lookup — the account must belong to THIS store.
        $customer = Customer::withoutGlobalScope(StoreScope::class)
            ->where('store_id', $store->id)
            ->where('email', $request->email)
            ->first();

        if (! $customer || ! Hash::check($request->password, (string) $customer->password)) {
            // One generic refusal for "no such account" and "wrong password" so the
            // endpoint cannot be used to enumerate which emails exist in a store. On a
            // miss we still run one bcrypt comparison against a fixed dummy hash so the
            // "no such account" path costs about the same as "wrong password", closing
            // the timing side-channel the reviewer flagged.
            if (! $customer) {
                Hash::check($request->password, self::DUMMY_HASH);
            }
            return $this->error(['code' => 'invalid_credentials'], __('Invalid login details.'), 200);
        }

        if (AccountSuspension::isSuspended($customer)) {
            return $this->error(['code' => 'account_suspended'], __('This account is suspended.'), 200);
        }

        if (! empty($request->token)) {
            $customer->firebase_token = $request->token;
            $customer->save();
        }

        return $this->success(
            $this->issue($customer),
            __('Login successfully.')
        );
    }

    public function logout(Request $request)
    {
        $customer = $this->customer($request);

        // Only the authenticated shopper's own tokens are ended; no request id is read.
        $customer->tokens()->where('name', self::TOKEN_NAME)->delete();

        return $this->success(['logged_out' => true], __('Logged out.'));
    }

    /**
     * Mint a fresh v1 token (replacing any prior v1 token for this device-less client)
     * and return the shopper summary the app needs. Legacy and web tokens are left
     * alone — the White-Label app is a separate client.
     */
    private function issue(Customer $customer): array
    {
        auth('customers')->login($customer);
        $customer->tokens()->where('name', self::TOKEN_NAME)->delete();
        $token = $customer->createToken(self::TOKEN_NAME, ['storefront'])->plainTextToken;

        return [
            'token'      => $token,
            'token_type' => 'Bearer',
            'customer'   => [
                'id'         => (int) $customer->id,
                'first_name' => $customer->first_name,
                'last_name'  => $customer->last_name,
                'name'       => trim((string) $customer->first_name . ' ' . (string) $customer->last_name),
                'email'      => $customer->email,
                'mobile'     => $customer->mobile,
            ],
        ];
    }
}
