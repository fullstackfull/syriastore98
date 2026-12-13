<?php

namespace App\Support\Segments;

use App\Models\Customer;
use App\Models\CustomerSegment;
use Illuminate\Support\Collection;

/**
 * `MKT-005` / `GAP-191` — WHAT A SHOPPER MAY BE TOLD ABOUT THE SEGMENT THEY ARE IN, AND NOTHING MORE.
 *
 * A MEMBERSHIP TIER IS A SEGMENT THE MERCHANT HAS PUBLISHED. `ARCH-002` forbids a second engine and
 * `GAP-191` already settled that the VIP half is a segment RULE (`min_loyalty_points`, `min_spend`,
 * the counts and the dates) rather than a `vip_tiers` table, so assignment is not re-implemented here:
 * {@see CustomerSegment::customers()} answers who is in a segment, statically or by rule, and this
 * class only decides which of those sets has a shopper-facing identity and what that identity says.
 *
 * THE DISCLOSURE RULE IS THE REASON THIS CLASS EXISTS RATHER THAN A `->where('tier_published', 1)`
 * AT EACH CALL SITE. The owner has ruled that a shopper-facing surface must not disclose
 * customer-segment definitions. `customer_segments.name` is a merchant's own label — "Whales",
 * "High refund rate", "Chase in January" are all reasonable internal names — and `definition` is a
 * predicate with the merchant's thresholds in it. Neither was written for a customer to read.
 * {@see self::publicPayload()} therefore builds a NEW array of exactly two authored strings rather
 * than handing a model to a view: a view that receives the model is one `{{ $tier->name }}` away from
 * publishing the internal one, and that mistake would be invisible in review.
 *
 * NOTHING IS PUBLISHED BY DEFAULT, in two independent ways. `tier_published` ships `0`, so every row
 * that predates the feature is private; and a published row with no `tier_public_name` is treated as
 * unpublished, because a tier with no name for shoppers has nothing to show them and falling back to
 * the internal name is the one thing this class may not do.
 *
 * ONE TIER, NOT A LIST, FOR THE SHOPPER. A shopper can match several published tiers at once —
 * "spent at least 500" and "spent at least 5,000" are both true of the same person — so the ladder is
 * ordered by `tier_rank` (highest first, then name) and the top match is the answer. A page that
 * answers "which tier am I in?" with two names has not answered it.
 *
 * THE STORE IS NEVER TAKEN FROM A REQUEST. {@see self::forShopper()} reads `$customer->store_id` off
 * the authenticated shopper's own row; CLAUDE.md records that a tenant predicate built from
 * caller-supplied input is not a tenant check and has produced four separate defects here.
 */
final class ProgrammeTier
{
    /**
     * The store's published tiers, best first.
     *
     * @return Collection<int, CustomerSegment>
     */
    public static function publishedFor(int $storeId): Collection
    {
        if ($storeId <= 0) {
            return collect();
        }

        return CustomerSegment::forStore($storeId)
            ->where('tier_published', true)
            // A published row with no shopper-facing name is NOT a tier: there is nothing honest to
            // show, and the internal name is not a substitute.
            ->whereNotNull('tier_public_name')
            ->where('tier_public_name', '!=', '')
            ->orderByDesc('tier_rank')
            ->orderBy('tier_public_name')
            ->get();
    }

    /**
     * THE TIER THIS SHOPPER IS IN, as the two strings a shopper may read, or null.
     *
     * @return array{name: string, benefit: string}|null
     */
    public static function forShopper(?Customer $customer): ?array
    {
        if (! $customer instanceof Customer) {
            return null;
        }

        $storeId = (int) $customer->store_id;

        if ($storeId <= 0) {
            return null;
        }

        foreach (self::publishedFor($storeId) as $segment) {
            if (self::holds($segment, $customer)) {
                return self::publicPayload($segment);
            }
        }

        return null;
    }

    /**
     * Is this customer in this segment?
     *
     * Asked through the segment's own membership query, so a tier can never disagree with the list
     * the merchant sees on the segment screen. The customer predicate is on `customers.id` AND
     * `customers.store_id`: ids are reused across tenants in a shared database, and
     * `CustomerSegment::customers()` already narrows by store, so this is the belt to that brace.
     */
    public static function holds(CustomerSegment $segment, Customer $customer): bool
    {
        if ((int) $segment->store_id !== (int) $customer->store_id) {
            return false;
        }

        return $segment->customers()
            ->where('customers.id', (int) $customer->id)
            ->exists();
    }

    /**
     * The only shape a shopper-facing surface ever receives.
     *
     * TWO KEYS, BUILT FRESH. Not the model, not `only()` over its attributes, and not a DTO that
     * carries the row: a view cannot print what it was never given.
     *
     * @return array{name: string, benefit: string}
     */
    public static function publicPayload(CustomerSegment $segment): array
    {
        return [
            'name' => (string) $segment->tier_public_name,
            // A merchant may publish a tier without writing a benefit sentence. An empty string is
            // the honest answer; the page then prints the name alone rather than an invented promise.
            'benefit' => trim((string) ($segment->tier_benefit ?? '')),
        ];
    }

    /** Does this store run a membership programme at all? Used to decide whether to offer the link. */
    public static function storeHasPublishedTiers(int $storeId): bool
    {
        return self::publishedFor($storeId)->isNotEmpty();
    }
}
