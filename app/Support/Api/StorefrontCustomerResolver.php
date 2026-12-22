<?php

namespace App\Support\Api;

use App\Models\Customer;

/**
 * The single source of truth for "which customer, if any, is the authenticated
 * shopper of THIS store".
 *
 * Phase 07 (App Builder / منشئ تطبيقات المتجر), Amendment 04 — customer-commerce API.
 *
 * This holds the exact predicate that `ApiController::resolveStoreCustomer()` has
 * carried for the WorkDo storefront API. It is extracted here, unchanged, so the
 * new `api/v1/` customer API and the legacy `{slug}/` storefront API share ONE
 * implementation rather than copying the check — CLAUDE.md records copying a
 * tenant check as a defect source, and `ApiController::resolveStoreCustomer()`
 * now delegates to this method so the two surfaces cannot drift.
 *
 * Why it is shaped this way (verbatim from the legacy docblock, which is the
 * authority for every branch):
 *
 *   - `custom.auth` logs a token's owner into the guard matching its tokenable
 *     class, so a merchant (`User`) or driver (`DeliveryBoy`) token passes
 *     `custom.auth` while `auth('customers')` stays null. The `instanceof`
 *     test is therefore the control that keeps a non-customer principal out of
 *     a customer endpoint — never request input.
 *   - A customer whose row carries NO `store_id` passes (nullable column,
 *     importer-written rows are plausible); the same permissive branch is in
 *     `change_password` and `user_delete`, so it is a consistent decision. No
 *     first-party insert path produces such a row.
 *   - A customer whose `store_id` is set must match the resolved store exactly,
 *     so the slug cannot be used to pivot into another tenant.
 *
 * Fails closed: returns null for an unauthenticated caller, a non-customer
 * principal, an empty store, and a customer of a different store.
 */
class StorefrontCustomerResolver
{
    public static function resolve($store): ?Customer
    {
        $customer = auth('customers')->user();

        if (! $customer instanceof Customer) {
            return null;
        }

        if (empty($store)) {
            return null;
        }

        if ($customer->store_id !== null && (int) $customer->store_id !== (int) $store->id) {
            return null;
        }

        return $customer;
    }
}
