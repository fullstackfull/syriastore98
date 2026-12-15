<?php

namespace App\Support\Saas;

/**
 * OWNER RULING `D-30` — THE TWO BASES A PLAN'S QUOTA CAN BE SOLD ON, AND THE WORDS FOR BOTH.
 * =================================================================================================
 *
 * `GAP-1415` measured that every product-quota door counts products in ONE storefront, so a plan
 * sold as "50 products" permits 50 *per storefront*. The owner's ruling: the plan declares which
 * basis it sells, defaulting to per-store, which is byte-identical to today for every existing row.
 * This class is the vocabulary — the two values, the words for each in both languages, and the
 * single statement of WHICH quotas the basis can even apply to.
 *
 * -------------------------------------------------------------------------------------------------
 * `normalise()` RESOLVES EVERY UNREADABLE VALUE TO `store`, AND THE DIRECTION IS THE POINT.
 * -------------------------------------------------------------------------------------------------
 *
 * For an account with more than one storefront, a per-store cap is WIDER than a per-account cap of
 * the same number. So an absent column, an empty string, a typo or a value from a future version
 * all resolve to the basis that leaves a merchant the allowance they already had. The opposite
 * default would let a bad value silently reinterpret a subscription somebody has paid for.
 *
 * It is deliberately NOT a refusal. `PlanEntitlements` refuses when it cannot read a LIMIT, because
 * "we cannot say how many you are allowed" has no safe answer. A basis is different: there is a
 * safe answer, it is the status quo, and refusing on it would stop a merchant creating products
 * because of a column they have never heard of.
 *
 * -------------------------------------------------------------------------------------------------
 * `governs()` IS THE ONE PLACE THAT SAYS WHICH QUOTAS HAVE TWO BASES, AND TODAY IT IS ONE.
 * -------------------------------------------------------------------------------------------------
 *
 * Measured at every door before this class was written:
 *
 *   products  `User::countProducts()` -> `where('store_id', getCurrentStore())`  — PER STORE
 *   stores    `Store::where('created_by', creatorId())`                          — per account
 *   staff     `User::where('created_by', $owner->id)`, no store term             — per account
 *   storage   `users.storage_limit`, a column on the ACCOUNT                     — per account
 *
 * So products is the only quota whose basis is a choice; a storefront count cannot be per-storefront
 * at all, and the other two are account columns and account counts. Saying that HERE rather than at
 * four call sites is what stops a future reader applying the plan's basis to the staff seat and
 * silently multiplying it by the merchant's storefront count.
 *
 * **AND THE OPERATOR'S PLAN FORM HAS BEEN CLAIMING OTHERWISE, which is how this was found.** Its
 * `max_users` field is labelled *"Maximum Users Per Store"* while the seat door counts
 * account-wide — a measured falsehood on the screen where the operator decides what to sell. The
 * label is corrected in the same change as this file, and `label()` is now the only source of those
 * words, so the two cannot drift apart again.
 */
final class QuotaScope
{
    /** The cap applies to each storefront separately. The shipped behaviour, and the default. */
    public const STORE = 'store';

    /** The cap applies to everything the account holds, across all of its storefronts. */
    public const ACCOUNT = 'account';

    /**
     * What an unreadable, absent or unknown value means.
     *
     * See the class docblock: this is the WIDER of the two bases, so the default can only fail in
     * the direction of leaving a merchant what they already had.
     */
    public const FALLBACK = self::STORE;

    /**
     * Every basis a plan may be sold on, in the order the operator's form offers them.
     *
     * @var list<string>
     */
    public const ALL = [self::STORE, self::ACCOUNT];

    /**
     * The quotas whose basis this setting decides. See `governs()`.
     *
     * @var list<string>
     */
    private const SCOPED_QUOTAS = [PlanEntitlements::PRODUCTS];

    /**
     * Read a stored or posted value as one of the two bases.
     *
     * Trimmed and lower-cased because the column is written from a form and from imports, and
     * `'Account'` must not read as a different basis from `'account'`.
     */
    public static function normalise(mixed $raw): string
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return self::FALLBACK;
        }

        $value = strtolower(trim((string) $raw));

        return in_array($value, self::ALL, true) ? $value : self::FALLBACK;
    }

    /**
     * Was the value actually one of the two, rather than being defaulted?
     *
     * Separate from `normalise()` on purpose: a validator needs to REFUSE a value it does not
     * recognise, while the product needs to carry on reading one. Both behaviours are correct in
     * their own place, and collapsing them would mean either that a form accepts nonsense or that a
     * merchant is stopped by a column.
     */
    public static function isKnown(mixed $raw): bool
    {
        return is_string($raw) && in_array(strtolower(trim($raw)), self::ALL, true);
    }

    /**
     * Does the plan's basis decide how this quota is counted?
     *
     * False for every quota that has only one possible basis, which is three of the four today.
     */
    public static function governs(string $quota): bool
    {
        return in_array($quota, self::SCOPED_QUOTAS, true);
    }

    /** The short name of a basis, for a form control and a table cell. */
    public static function label(string $scope): string
    {
        return match (self::normalise($scope)) {
            self::ACCOUNT => __('Across the whole account'),
            default => __('For each storefront separately'),
        };
    }

    /**
     * What the OPERATOR is selling, in words, on the plan form.
     *
     * Written with the number in it (`:limit`) because the whole defect is that a number alone does
     * not say what it caps, and the operator is the person choosing.
     */
    public static function operatorSentence(string $scope): string
    {
        return match (self::normalise($scope)) {
            self::ACCOUNT => __('The product limit counts every product in the account. A merchant with several storefronts shares one allowance between them.'),
            default => __('The product limit counts the products in each storefront on its own. A merchant with several storefronts gets the full allowance in each of them.'),
        };
    }

    /**
     * What applies to THIS MERCHANT, in words, on their own subscription screen.
     *
     * `D-30`: *"a limit whose basis is invisible is a support ticket"*. The account sentence names
     * the consequence a merchant would otherwise discover at the door — that opening a second
     * storefront does not come with a second allowance.
     */
    public static function merchantSentence(string $scope): string
    {
        return match (self::normalise($scope)) {
            self::ACCOUNT => __('Your product limit is shared across all of your storefronts.'),
            default => __('Your product limit applies to each storefront on its own.'),
        };
    }
}
