<?php

namespace App\Support\Catalogue;

/**
 * `PRD-006` — the order a collection's products come back in.
 *
 * A CLOSED VOCABULARY MAPPED TO A COLUMN, never a column name taken from input. An `ORDER BY`
 * target is the one part of a query that is SPELLED into the SQL rather than bound as a parameter,
 * so a sort that arrived as a string and was interpolated would be an injection site — and this
 * repository has already found a live cross-tenant injection among its dynamic raw-SQL sites
 * (`GAP-338` / `GAP-341`). {@see normalise()} answers a declared token or the default; it never
 * answers the caller's own string.
 */
final class CollectionSort
{
    /** The merchant's own order, from `product_collection_products.position`. Manual only. */
    public const MANUAL = 'manual';

    /** Newest product first. The fallback, because every collection can answer it. */
    public const NEWEST = 'newest';

    public const PRICE_LOW = 'price_low';

    public const PRICE_HIGH = 'price_high';

    public const NAME = 'name';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::MANUAL, self::NEWEST, self::PRICE_LOW, self::PRICE_HIGH, self::NAME];
    }

    /** @return array<string,string> token => translation key */
    public static function labels(): array
    {
        return [
            self::MANUAL => 'My own order',
            self::NEWEST => 'Newest first',
            self::PRICE_LOW => 'Price, lowest first',
            self::PRICE_HIGH => 'Price, highest first',
            self::NAME => 'Name, A to Z',
        ];
    }

    /**
     * A declared token, or {@see NEWEST}.
     *
     * FALLS BACK RATHER THAN RETURNING NULL, unlike {@see CollectionKind::normalise()}, and the
     * difference is deliberate: an unreadable KIND changes what a collection *is* and must be
     * refused, while an unreadable SORT changes only the order of a correct answer. Refusing the
     * whole read over an ordering would hide products a merchant really did select.
     */
    public static function normalise(mixed $sort): string
    {
        if (! is_string($sort)) {
            return self::NEWEST;
        }

        $token = strtolower(trim($sort));

        return in_array($token, self::all(), true) ? $token : self::NEWEST;
    }

    /**
     * The `(column, direction)` this token means — the ONLY place a sort becomes SQL.
     *
     * `manual` answers null: it is not a column on `products` but an ordering of the membership
     * pivot, which only {@see \App\Services\ProductCollectionResolver} can apply, and only for a
     * manual collection.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function column(string $token): ?array
    {
        return match (self::normalise($token)) {
            self::NEWEST => ['products.id', 'desc'],
            self::PRICE_LOW => ['products.price', 'asc'],
            self::PRICE_HIGH => ['products.price', 'desc'],
            self::NAME => ['products.name', 'asc'],
            default => null,
        };
    }
}
