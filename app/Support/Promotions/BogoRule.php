<?php

namespace App\Support\Promotions;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `MKT-003` — THE MERCHANT'S BUY-X-GET-Y RULE, FIRST PARTY AND VARIANT-AWARE.
 *
 * «اشترِ واحصل على هدية» — buy some, get some free. The approved requirement is *"coupons,
 * automatic discounts and BOGO"*, and the matrix row recorded for a year that **BOGO does not apply
 * to variant products at all**, with the exclusion sitting in two first-party gates:
 *
 *     isset($plan->modules) && strpos($plan->modules, 'ProductPricing') !== false
 *       && count($productPricingRules) != 0
 *       && empty($cart_value->variant_id) && $cart_value->variant_id == 0
 *
 * in `Cart::cart_list_cookie()` and `ApiController::cart_list()`.
 *
 * THE OBVIOUS FIX IS REFUTED BY MEASUREMENT, AND THIS IS THE REASON THIS CLASS EXISTS. Deleting
 * `&& empty($cart_value->variant_id)` would hand variant lines to the vendored engine --
 * `Workdo\ProductPricing\app\Models\ProductPricingRule::productPricingApply()`, 8,707 lines inside a
 * 9,051-line model. Comment-stripped census of that file: the string `variant` occurs **ZERO**
 * times. The engine cannot see a variant at all, so it prices a variant line from the PRODUCT row:
 * a shopper buying a 200.00 large size would be discounted against the 100.00 base price. The gate
 * is not an oversight, it is a guard, and removing it would turn a missing promotion into a wrong
 * charge. (`packages/workdo/` is vendored and must not be edited, so correcting the engine is not
 * available either.)
 *
 * SO THE RULE IS FIRST PARTY, AND THERE IS STILL EXACTLY ONE AUTHORITY PER BASKET.
 * {@see self::standsDownFor()} — where the plan carries `ProductPricing` AND the store has rules,
 * this rule does not run and the merchant's screen says so, which is the same boundary
 * `LoyaltyProgramme::substrateAvailable()` draws against the vendored points balance. Two engines
 * discounting one line is worse than one engine discounting none of them.
 *
 * ---------------------------------------------------------------------------------------------
 * POLICY DECISIONS. Each is a business rule, taken under the owner's ruling of 2026-12-06, and the
 * ruling's own four rules are marked as such.
 *
 *  1. OWNER'S RULE — THE FREE UNIT IS THE LOWEST-PRICED QUALIFYING UNIT. Not the first added, not
 *     the last, not the one the shopper picks. A "first added" rule is gameable by reordering a
 *     basket; this one is not, and it is what shoppers expect. {@see BogoBasketAllocator}.
 *  2. OWNER'S RULE — VARIANTS ARE DISTINCT UNITS FOR QUALIFICATION. Two sizes of one shirt are two
 *     units toward a buy-two, because that is what the shopper bought. Same-variant-only is a
 *     configurable NARROWING ({@see self::SCOPE_VARIANT}), never the default.
 *  3. OWNER'S RULE — IT IS EXPRESSED THROUGH THE EXISTING PRICING PATH, in the line figure the
 *     basket readers already carry and the coupon allocator already consumes. There is no second
 *     discount engine and the checkout reads no new concept to charge correctly.
 *  4. OWNER'S RULE — BOGO RESOLVES FIRST, THEN A COUPON APPLIES TO WHAT REMAINS PAYABLE. That is
 *     also what the existing stacking order already says: the basket readers accumulate the line
 *     subtotal, and the coupon's spend gate and `flat` allowance are computed from it afterwards
 *     ({@see \App\Services\Commerce\CouponBasketAllocator}). A coupon resolved first would be
 *     measured against a subtotal the shopper is not going to pay.
 *  5. THE DEFAULT SCOPE IS THE PRODUCT, not the basket. "Buy two shirts, get one free" is what a
 *     merchant means by a BOGO; pooling across unrelated products gives away the cheapest thing in
 *     a basket for buying two of something else, which no merchant asked for. The basket-wide
 *     widening is offered because a few merchants do want it, and it is never the default.
 *  6. A GROUP IS `buy + free` UNITS. Buy two get one free means every THREE units yield one free
 *     one, which is the reading on every promotion a shopper has seen. Taking a free unit per two
 *     bought (without counting the free one) is the merchant paying twice for the same sentence.
 *  7. THERE IS ALWAYS A CAP, AND ZERO IS NOT "UNLIMITED". Owner ruling `J181` made exactly that
 *     mistake expensive on `coupons.maximum_spend`: a stored zero that reads as no limit. The cap
 *     here is a positive integer with a default, and "no cap" cannot be expressed at all.
 *  8. THE SHIPPED STATE GIVES NOTHING AWAY. Every rule has a default, the toggle does not, and
 *     {@see self::givesAnythingAway()} requires the toggle AND a positive buy quantity AND a
 *     positive free quantity -- so no merchant starts discounting because a migration ran.
 */
final class BogoRule
{
    public const SETTING_ENABLED = 'bogo_enabled';

    public const SETTING_BUY_QTY = 'bogo_buy_qty';

    public const SETTING_FREE_QTY = 'bogo_free_qty';

    public const SETTING_SCOPE = 'bogo_scope';

    public const SETTING_MAX_FREE_UNITS = 'bogo_max_free_units';

    /** Units of the same product qualify together, whatever variant. Policy decision 5. */
    public const SCOPE_PRODUCT = 'product';

    /** The narrowing of policy decision 2: only units of the SAME variant qualify together. */
    public const SCOPE_VARIANT = 'variant';

    /** The widening: every unit in the basket is in one pool. */
    public const SCOPE_BASKET = 'basket';

    public const DEFAULT_BUY_QTY = 2;

    public const DEFAULT_FREE_QTY = 1;

    public const DEFAULT_SCOPE = self::SCOPE_PRODUCT;

    public const DEFAULT_MAX_FREE_UNITS = 10;

    public const MAX_BUY_QTY = 100;

    public const MAX_FREE_QTY = 100;

    public const MAX_MAX_FREE_UNITS = 1000;

    private function __construct(
        public readonly int $storeId,
        public readonly bool $enabled,
        public readonly int $buyQty,
        public readonly int $freeQty,
        public readonly string $scope,
        public readonly int $maxFreeUnits,
    ) {
    }

    /** @return list<string> */
    public static function settingNames(): array
    {
        return [
            self::SETTING_ENABLED,
            self::SETTING_BUY_QTY,
            self::SETTING_FREE_QTY,
            self::SETTING_SCOPE,
            self::SETTING_MAX_FREE_UNITS,
        ];
    }

    /** @return array<string, string> scope => its own description, for the merchant's form. */
    public static function scopes(): array
    {
        return [
            self::SCOPE_PRODUCT => 'Units of the same product, any variant',
            self::SCOPE_VARIANT => 'Units of the same variant only',
            self::SCOPE_BASKET => 'Any units in the basket',
        ];
    }

    public static function off(int $storeId): self
    {
        return new self(
            $storeId,
            false,
            self::DEFAULT_BUY_QTY,
            self::DEFAULT_FREE_QTY,
            self::DEFAULT_SCOPE,
            self::DEFAULT_MAX_FREE_UNITS,
        );
    }

    public static function forStore(int $storeId): self
    {
        if ($storeId <= 0) {
            return self::off($storeId);
        }

        $rows = Setting::where('store_id', $storeId)
            ->whereIn('name', self::settingNames())
            ->pluck('value', 'name')
            ->all();

        $scope = (string) ($rows[self::SETTING_SCOPE] ?? '');

        return new self(
            $storeId,
            trim((string) ($rows[self::SETTING_ENABLED] ?? '')) !== '',
            self::readBoundedInt($rows[self::SETTING_BUY_QTY] ?? null, 1, self::MAX_BUY_QTY, self::DEFAULT_BUY_QTY),
            self::readBoundedInt($rows[self::SETTING_FREE_QTY] ?? null, 1, self::MAX_FREE_QTY, self::DEFAULT_FREE_QTY),
            /*
             * RE-SANITISED ON READ, because the row outlives the code that wrote it -- the
             * discipline `SavedView` and `SegmentDefinition` already apply. An unrecognised scope
             * falls back to the DEFAULT rather than to the widest reading: a stored value nobody
             * can account for must not become "give away the cheapest thing in the basket".
             */
            array_key_exists($scope, self::scopes()) ? $scope : self::DEFAULT_SCOPE,
            self::readBoundedInt($rows[self::SETTING_MAX_FREE_UNITS] ?? null, 1, self::MAX_MAX_FREE_UNITS, self::DEFAULT_MAX_FREE_UNITS),
        );
    }

    public static function saveFor(
        int $storeId,
        int $actorId,
        bool $enabled,
        int $buyQty,
        int $freeQty,
        string $scope,
        int $maxFreeUnits,
    ): self {
        Setting::putForStore(self::SETTING_ENABLED, $enabled ? '1' : '', $storeId, $actorId);
        Setting::putForStore(self::SETTING_BUY_QTY, (string) $buyQty, $storeId, $actorId);
        Setting::putForStore(self::SETTING_FREE_QTY, (string) $freeQty, $storeId, $actorId);
        Setting::putForStore(self::SETTING_SCOPE, $scope, $storeId, $actorId);
        Setting::putForStore(self::SETTING_MAX_FREE_UNITS, (string) $maxFreeUnits, $storeId, $actorId);

        return self::forStore($storeId);
    }

    /**
     * IS THE VENDORED PRICING ENGINE THE AUTHORITY FOR THIS STORE?
     *
     * The two basket readers run `ProductPricingRule::productPricingApply()` when the plan carries
     * the module AND the store has at least one rule row. Where that is true the vendored engine
     * owns line discounts for this store's non-variant lines, and this rule stands down COMPLETELY
     * -- including for the variant lines the engine cannot price -- because a basket in which some
     * lines are discounted by one engine and some by another is a basket nobody can explain to a
     * shopper or reconcile for a merchant.
     *
     * THE TABLE IS READ RAW AND THROUGH `Schema`. The module is vendored and plan-gated, so its
     * model class may not be loaded and its table may not exist; `DB::table()` after
     * `Schema::hasTable()` asks the question without depending on either. The read is predicated on
     * the store because the vendored model carries no global scope here.
     */
    public static function standsDownFor(int $storeId): bool
    {
        if ($storeId <= 0) {
            return false;
        }

        if (! Schema::hasTable('product_pricing_rules')) {
            return false;
        }

        /*
         * THE PLAN IS RESOLVED HERE AND NOT PASSED IN, so that both basket readers can ask this
         * question in one line and cannot ask it two different ways. The chain is the one the
         * readers already walk inline: the store's owner, their plan, its module list. Read raw,
         * because `Plan` and `User` are `Cachable` and this is a predicate on a money path that a
         * merchant may have just changed -- and because it costs two indexed reads either way.
         */
        $ownerId = (int) (DB::table('stores')->where('id', $storeId)->value('created_by') ?? 0);

        if ($ownerId <= 0) {
            return false;
        }

        $planId = (int) (DB::table('users')->where('id', $ownerId)->value('plan_id') ?? 0);

        if ($planId <= 0) {
            return false;
        }

        $modules = (string) (DB::table('plans')->where('id', $planId)->value('modules') ?? '');

        if (! str_contains($modules, 'ProductPricing')) {
            return false;
        }

        return DB::table('product_pricing_rules')->where('store_id', $storeId)->exists();
    }

    /**
     * IS THIS RULE GOING TO DISCOUNT ANYTHING?
     *
     * The toggle and both quantities, for the reason `LoyaltyProgramme::rewardsAnything()` records:
     * a surface must not promise a shopper something that resolves to nothing, and a rule that
     * gives away zero units is off however the toggle reads.
     */
    public function givesAnythingAway(): bool
    {
        return $this->enabled
            && $this->storeId > 0
            && $this->buyQty > 0
            && $this->freeQty > 0
            && $this->maxFreeUnits > 0;
    }

    /** How many units make one group. Policy decision 6. */
    public function groupSize(): int
    {
        return $this->buyQty + $this->freeQty;
    }

    /** The sentence the merchant and the shopper both read, in one place. */
    public function sentence(): string
    {
        return __('Buy :buy, get :free free', [
            'buy' => $this->buyQty,
            'free' => $this->freeQty,
        ]);
    }

    private static function readBoundedInt($raw, int $min, int $max, int $fallback): int
    {
        if ($raw === null || trim((string) $raw) === '') {
            return $fallback;
        }

        $parsed = filter_var(trim((string) $raw), FILTER_VALIDATE_INT);

        if ($parsed === false) {
            return $fallback;
        }

        return max($min, min($max, $parsed));
    }
}
