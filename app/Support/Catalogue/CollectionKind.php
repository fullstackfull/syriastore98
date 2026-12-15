<?php

namespace App\Support\Catalogue;

/**
 * `PRD-006` — "يدوية وذكية": the two kinds of product collection.
 *
 * A plain string in the column rather than a database enum, for `order_fulfilment_stages.stage`'s
 * reason: an enum needs a migration to gain a value and the vocabulary belongs to the application.
 */
final class CollectionKind
{
    /** The merchant picks the products, one by one, in their own order. */
    public const MANUAL = 'manual';

    /** A rule set picks them, re-evaluated on every read — `CollectionRule`. */
    public const SMART = 'smart';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::MANUAL, self::SMART];
    }

    /** @return array<string,string> token => translation key for the merchant's form */
    public static function labels(): array
    {
        return [
            self::MANUAL => 'Manual collection',
            self::SMART => 'Smart collection',
        ];
    }

    /**
     * NULL FOR AN UNKNOWN KIND, never a default.
     *
     * A collection that silently became `manual` would select nothing and read to the merchant as
     * a bug in their rules rather than as a refused save.
     */
    public static function normalise(mixed $kind): ?string
    {
        if (! is_string($kind)) {
            return null;
        }

        $token = strtolower(trim($kind));

        return in_array($token, self::all(), true) ? $token : null;
    }
}
