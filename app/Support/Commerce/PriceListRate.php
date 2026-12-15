<?php

namespace App\Support\Commerce;

/**
 * `PRICE-002` — ONE RESOLVED PRICE-LIST ENTRY, AS A VALUE. NO I/O.
 * =================================================================================================
 *
 * The answer `App\Support\Commerce\PriceListReader` returns for a line: the unit price a configured
 * first-party price list sets for one (store, product, variant, customer-group), plus the facts the
 * charge path and `PriceExplanation` need to NAME it to a merchant (`PRICE-006`).
 *
 * It computes nothing and reads nothing — it is constructed from values the reader has already
 * fetched and validated, and only answers questions about them, so it is safe to hand to a Blade
 * view, a price preview or a log line without a query behind it. The reader owns the tenancy
 * predicate and the "is this row applicable" rule, exactly as `SalePriceBase` is a predicate and
 * `WholesaleLinePrice` is the seam over the vendored engine.
 *
 * `customerGroupId` is `null` for a STORE-WIDE list (every customer of the store) and a positive int
 * (a `customer_segments.id`, MKT-004) for a group-specific one — the distinction a merchant screen
 * states and `PriceExplanation` reports.
 */
final class PriceListRate
{
    private function __construct(
        private readonly float $unitPrice,
        private readonly ?int $customerGroupId,
        private readonly int $variantId,
    ) {
    }

    /**
     * A resolved rate. The reader has already established that `$unitPrice` is positive and that the
     * row belongs to the store it asked for.
     */
    public static function of(float $unitPrice, ?int $customerGroupId, int $variantId = 0): self
    {
        return new self(
            $unitPrice,
            // A 0 or negative group id is not a group — it collapses to store-wide, so a caller that
            // passed `(int) null` cannot confuse the two.
            ($customerGroupId !== null && $customerGroupId > 0) ? $customerGroupId : null,
            max(0, $variantId),
        );
    }

    /** The pre-tax unit price this list sets. It REPLACES the product's base; it is not a discount. */
    public function unitPrice(): float
    {
        return $this->unitPrice;
    }

    /** The customer group this rate is for, or `null` when it applies to every customer of the store. */
    public function customerGroupId(): ?int
    {
        return $this->customerGroupId;
    }

    public function variantId(): int
    {
        return $this->variantId;
    }

    /** True when this rate applies to every customer of the store rather than to one segment. */
    public function isStoreWide(): bool
    {
        return $this->customerGroupId === null;
    }
}
