<?php

namespace App\Support\Commerce;

use Illuminate\Support\Facades\DB;

/**
 * `PRICE-002` / `GAP-186` — THE FIRST-PARTY PRICE-LIST READER.
 * =================================================================================================
 *
 * Reads `price_lists` and answers "what base does the store's configured list set for this line",
 * returning an `App\Support\Commerce\PriceListRate` or `null`. It is the host-side seam the ONE
 * central engine consults (`Product::ProductPrice()`, the `WholesaleLinePrice` quantity-tier seam,
 * `DiscountStackPolicy::higherPriorityLayersFor()`, `PriceExplanation`), the way `WholesaleLinePrice`
 * is the seam over the vendored quantity-tier engine. It is a LAYER of the one engine, not a second
 * engine: it computes no discount, no window, no tier — it answers which base replaces the base.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY `DB::table()` AND NOT AN ELOQUENT MODEL
 * -------------------------------------------------------------------------------------------------
 * `CLAUDE.md` §1: most `app/Models/` are `Cachable`, and a cached read serves a pre-write row —
 * route-model binding included — a measured money-path hazard; a new model also forces an edit to
 * the model-caching census paragraph and its ratchet. A raw `DB::table()` reader reaches the model
 * layer at no point, so a price a merchant just saved is the price the next line is charged.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY — THE SCOPE HELPS WITH NOTHING, SO EVERY STATEMENT ASKS (money path, highest scrutiny)
 * -------------------------------------------------------------------------------------------------
 * `price_lists.store_id` and `customer_segment_members.store_id` are named in the two statements
 * below, because `Product` is NOT in `config/tenancy.php`'s `scoped_models` and a `DB::table()` read
 * is seen by no global scope. `$storeId` is a value the CALLER derives from the route's store or the
 * authenticated principal, never from request input.
 *
 * **THE CUSTOMER-GROUP OR IS INSIDE A PARENTHESISED CLOSURE — the `GAP-341` lesson executed, not
 * quoted:** an ungrouped `->orWhereIn('customer_group_id', …)` would annihilate the `store_id` /
 * `product_id` predicates above it (the measured shape of `GAP-341` / `GAP-338`), so the OR is
 * wrapped in a `where(Closure)` and the tenant predicate survives it.
 *
 * **THE SHOPPER'S GROUPS ARE SERVER-AUTHORITATIVE AND NEVER FROM THE CLIENT.** {@see shopperGroupsFor()}
 * reads `auth('customers')->user()?->id` — the shopper's own session, set by the Sanctum token's
 * tokenable class — with NO request fallback. By the guard-class rule (`CLAUDE.md` §1) a merchant's
 * or driver's token leaves `auth('customers')` NULL, so this can only ever be the logged-in shopper
 * or nobody; it cannot be steered to another customer by request input, which is the trap that whole
 * paragraph is about. A guest or a non-shopper session resolves no groups and is charged the
 * store-wide list. STATIC segment memberships only (`customer_segment_members`); DYNAMIC-segment
 * pricing on the hot path is a recorded follow-up (`PHASE-04-PRICE-002-FIRST-PARTY-PRICE-LISTS.md`).
 *
 * -------------------------------------------------------------------------------------------------
 * OFF BY DEFAULT, AND INERT WHERE THE TABLE IS ABSENT
 * -------------------------------------------------------------------------------------------------
 * Both reads are wrapped in `try`/`catch` returning the empty answer, so a store with no rows, and a
 * PRODUCTION database where the dev/test-only migration has not run, both answer "no list" — exactly
 * today's charge. A stored `unit_price <= 0` or `is_active = 0` reads as "not configured" (the `J17`
 * discipline: a stray 0 must not make a product free).
 *
 * @see \App\Support\Commerce\PriceListRate
 * @see \App\Support\Commerce\DiscountStackPolicy::LAYER_PRICE_LIST
 * @see \Tests\Feature\Commerce\Price002FirstPartyPriceListTest
 */
final class PriceListReader
{
    /**
     * The configured price-list rate for this line, or `null` when none applies.
     *
     * "Most specific wins": a row for one of `$customerGroupIds` beats a store-wide (`NULL`) row,
     * and among rows of equal specificity the one with the highest `priority` (then the newest `id`)
     * wins — resolved in PHP so there is no raw ORDER BY fragment and no reliance on cross-engine
     * NULL ordering.
     *
     * @param  list<int>  $customerGroupIds  the segments the caller's shopper belongs to; `[]` for a
     *                                       store-wide resolution
     */
    public static function rateFor(int $storeId, int $productId, int $variantId = 0, array $customerGroupIds = []): ?PriceListRate
    {
        if ($storeId <= 0 || $productId <= 0) {
            return null;
        }

        $groupIds = self::sanitiseGroups($customerGroupIds);

        try {
            $rows = DB::table('price_lists')
                ->where('store_id', $storeId)
                ->where('product_id', $productId)
                ->where('variant_id', $variantId)
                ->where('is_active', 1)
                ->where(function ($query) use ($groupIds) {
                    // STORE-WIDE always matches; GROUP rows match only the caller's segments. Grouped
                    // so the store_id/product_id predicates above are not annihilated (GAP-341).
                    $query->whereNull('customer_group_id');

                    if ($groupIds !== []) {
                        $query->orWhereIn('customer_group_id', $groupIds);
                    }
                })
                ->get();
        } catch (\Throwable) {
            return null;
        }

        $best = null;

        foreach ($rows as $row) {
            $unit = (float) $row->unit_price;

            // A stored 0 or negative is not a configured price. See the header (J17 discipline).
            if ($unit <= 0.0) {
                continue;
            }

            $group = $row->customer_group_id === null ? null : (int) $row->customer_group_id;

            if ($best === null || self::beats($row, $group, $best)) {
                $best = (object) ['row' => $row, 'group' => $group, 'unit' => $unit];
            }
        }

        if ($best === null) {
            return null;
        }

        return PriceListRate::of($best->unit, $best->group, $variantId);
    }

    /**
     * The rate for the CURRENT SHOPPER (server-authoritative), resolving their segment memberships.
     * This is the entry point the central engine uses, so a group-specific list reaches the shopper's
     * basket, checkout and order totals without a customer id threaded from request input.
     */
    public static function rateForShopper(int $storeId, int $productId, int $variantId = 0): ?PriceListRate
    {
        return self::rateFor($storeId, $productId, $variantId, self::shopperGroupsFor($storeId));
    }

    /** The pre-tax unit price a configured list sets for the current shopper's line, or `null`. */
    public static function unitPriceForShopper(int $storeId, int $productId, int $variantId = 0): ?float
    {
        return self::rateForShopper($storeId, $productId, $variantId)?->unitPrice();
    }

    /**
     * The STORE-WIDE (customer_group_id IS NULL) unit price for this line, or `null` — ignoring any
     * customer segment. The non-shopper paths (POS till, SEO offer) use this: there is no
     * `auth('customers')` shopper to resolve, and a public/cacheable price must not carry one
     * customer's segment rate. Resolved with empty groups, so only the store-wide row can match.
     */
    public static function storeWideUnitPriceFor(int $storeId, int $productId, int $variantId = 0): ?float
    {
        return self::rateFor($storeId, $productId, $variantId, [])?->unitPrice();
    }

    /** Is a STORE-WIDE list configured for this line (ignoring segments)? */
    public static function storeWideApplies(int $storeId, int $productId, int $variantId = 0): bool
    {
        return self::storeWideUnitPriceFor($storeId, $productId, $variantId) !== null;
    }

    /** Is there any applicable list row for the current shopper's (store, product, variant)? */
    public static function appliesForShopper(int $storeId, int $productId, int $variantId = 0): bool
    {
        return self::rateForShopper($storeId, $productId, $variantId) !== null;
    }

    /**
     * The STATIC-segment ids the current shopper belongs to in this store, or `[]`.
     *
     * Server-authoritative: the shopper is `auth('customers')->user()`, never a request value. A
     * merchant/driver token leaves that guard null (the guard-class rule), as does a guest, so each
     * resolves no groups and is priced store-wide.
     *
     * @return list<int>
     */
    public static function shopperGroupsFor(int $storeId): array
    {
        $shopper = auth('customers')->user();

        if ($shopper === null || $storeId <= 0) {
            return [];
        }

        return self::staticSegmentsForCustomer($storeId, (int) $shopper->id);
    }

    /**
     * The STATIC-segment ids `$customerId` belongs to in `$storeId`. Public so a merchant surface and
     * the shopper path ask the same question. Dynamic segments are excluded on this hot path by
     * design — a recorded follow-up.
     *
     * @return list<int>
     */
    public static function staticSegmentsForCustomer(int $storeId, int $customerId): array
    {
        if ($storeId <= 0 || $customerId <= 0) {
            return [];
        }

        try {
            return DB::table('customer_segment_members')
                ->where('store_id', $storeId)
                ->where('customer_id', $customerId)
                ->pluck('segment_id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  list<int>  $customerGroupIds
     * @return list<int>
     */
    private static function sanitiseGroups(array $customerGroupIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $customerGroupIds),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * Does the candidate row beat the current best? A GROUP-specific row beats a store-wide one;
     * then higher `priority`; then the newer `id`. A total order, so the answer never depends on the
     * order the driver returned the rows in.
     *
     * @param  object{group:int|null,row:object}  $best
     */
    private static function beats(object $candidate, ?int $candidateGroup, object $best): bool
    {
        $candidateSpecific = $candidateGroup !== null ? 1 : 0;
        $bestSpecific = $best->group !== null ? 1 : 0;

        if ($candidateSpecific !== $bestSpecific) {
            return $candidateSpecific > $bestSpecific;
        }

        if ((int) $candidate->priority !== (int) $best->row->priority) {
            return (int) $candidate->priority > (int) $best->row->priority;
        }

        return (int) $candidate->id > (int) $best->row->id;
    }
}
