<?php

namespace App\Support\Commerce;

/**
 * OWNER DIRECTIVE `J62` / `PRD-005` CLAUSE (ii) — ONE SENTENCE PER REFUSAL REASON, IN THE SHOPPER'S
 * OWN LANGUAGE. NEVER A GENERIC "INVALID".
 * =================================================================================================
 *
 * The directive is explicit about this half: *"Each refusal constant (`NOT_ELIGIBLE`,
 * `EMPTY_SELECTION`, `BELOW_SELECT_MINIMUM`, `ABOVE_SELECT_MAXIMUM`, `BELOW_MEMBER_MINIMUM`,
 * `ABOVE_MEMBER_MAXIMUM`) must reach the shopper as its own sentence in both languages. Never a
 * generic 'invalid'."*
 *
 * It is the same rule `ProductBundleDefinitionController::answer()` follows for the merchant, and
 * `ProductBundle::refusalForSelection()`'s own docblock gives the reason it exists at all:
 *
 * > *"each has its own reason because a refusal without one is indistinguishable from a crash, from
 * > an earlier rule and from a rule that never ran… A mutant that changes WHICH rule refuses rather
 * > than whether is invisible to a test that asks only 'whether'."*
 *
 * -------------------------------------------------------------------------------------------------
 * THIS CLASS DECIDES NOTHING. IT IS A TRANSLATION OF A DECISION ALREADY TAKEN.
 * -------------------------------------------------------------------------------------------------
 *
 * Every caller passes a reason it got from `ProductBundle::refusalForSelection()` (or from
 * {@see \App\Services\Commerce\BundleBasket}, for the two reasons the engine cannot produce because
 * they are about the definition rather than the selection). Nothing here re-checks a selection,
 * and `ShopperBundleSelectorTest` asserts over this file's source that it performs no comparison
 * against a bound — the same shape of ratchet `FlexibleBundleThroughTheExistingEngineTest` puts on
 * the pricing line, because a second validator drifts from the first and the shopper is then told
 * one thing while the server does another.
 *
 * {@see offendingMember()} is the one method that looks at quantities, and it is a LOCATOR rather
 * than a check: it answers *which* member the engine's already-returned reason is about, so the
 * sentence can name a product instead of saying "one of the items". If it cannot find one — which
 * would mean this file and the engine disagree, i.e. a bug — the sentence falls back to the
 * member-less wording and nothing crashes. A test drives both halves.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REASON IS NAMED, AND AN UNKNOWN ONE IS NOT SILENTLY SWALLOWED.
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forReason()} has no `default` arm that returns `''`. A reason it does not know produces the
 * last-resort sentence AND is distinguishable from a known one by {@see knows()}, which the test
 * uses to assert — in both directions — that the map covers exactly the constant set. An unmapped
 * constant would otherwise reach a shopper as a blank toast, which is the generic refusal the
 * directive forbids wearing a different costume.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ARABIC IS NOT A TRANSLITERATION OF THE ENGLISH SENTENCE STRUCTURE.
 * -------------------------------------------------------------------------------------------------
 *
 * `resources/lang/ar.json` carries a real sentence for each key. Two of them need a count, and
 * Arabic's agreement differs from English's, so the placeholder sentences are written so that the
 * number reads naturally in both (`:count` after a noun phrase rather than inside one). The keys
 * are appended to both catalogues without re-sorting, which `CLAUDE.md` requires — a re-sort
 * produced a 10,680-line diff once.
 */
final class BundleRefusalMessages
{
    /**
     * THE MERCHANT WITHDREW THE BUNDLE AFTER THE LINES WERE ADDED.
     *
     * Not a `ProductBundle` constant and deliberately not one: `ProductBundle` is the definition,
     * and "there is no definition" is not a fact a definition can state. The two reasons below
     * belong to the basket re-validation, which is the only thing that can observe them, and they
     * live here so that the sentence map is complete in one file.
     */
    public const DEFINITION_WITHDRAWN = 'bundle_definition_withdrawn';

    /** The parent product itself is gone, or no longer this store's. */
    public const PARENT_GONE = 'bundle_parent_gone';

    /** A member product row is gone, or is not this store's. */
    public const MEMBER_GONE = 'bundle_member_gone';

    /** A member product cannot be sold right now. */
    public const MEMBER_UNAVAILABLE = 'bundle_member_unavailable';

    /**
     * A member is a variant product, and a definition cannot name WHICH variant.
     *
     * `BundleBasket` §5(a) carries the decision: the merchant's composer collects a `product_id`
     * and quantities and no variant, and `CartController::product_cartlist()` refuses a variant
     * product with no variant chosen — so such a member is un-addable by construction and this
     * reason makes that legible instead of reporting it as a stock problem.
     */
    public const MEMBER_NEEDS_VARIANT = 'bundle_member_needs_variant';

    /**
     * The grouping column is absent, so a bundle cannot be recorded at all.
     *
     * Production, until an owner authorises the migration there. The sentence is deliberately not
     * about a column: a shopper is told the feature is not available in this shop, which is the
     * true and useful statement.
     */
    public const STORAGE_ABSENT = 'bundle_storage_absent';

    /** No signed-in shopper and no usable guest basket identifier. */
    public const NO_BASKET = 'bundle_no_basket';

    /** Every reason this class can put a sentence to. @return list<string> */
    public static function reasons(): array
    {
        return [
            ProductBundle::NOT_ELIGIBLE,
            ProductBundle::EMPTY_SELECTION,
            ProductBundle::BELOW_SELECT_MINIMUM,
            ProductBundle::ABOVE_SELECT_MAXIMUM,
            ProductBundle::BELOW_MEMBER_MINIMUM,
            ProductBundle::ABOVE_MEMBER_MAXIMUM,
            self::DEFINITION_WITHDRAWN,
            self::PARENT_GONE,
            self::MEMBER_GONE,
            self::MEMBER_UNAVAILABLE,
            self::MEMBER_NEEDS_VARIANT,
            self::STORAGE_ABSENT,
            self::NO_BASKET,
        ];
    }

    /** Is this a reason with a sentence of its own? */
    public static function knows(string $reason): bool
    {
        return in_array($reason, self::reasons(), true);
    }

    /**
     * The sentence for a reason, translated, with the bundle's own limits filled in.
     *
     * `$bundle` is optional because two of the reasons are about a definition that is GONE, so
     * there is nothing to read a limit from. Where it is present, the numbers come off the bundle's
     * own accessors (`selectMinimum()`, `selectMaximum()`, `allowedRangeOf()`) and never from a
     * figure this file worked out.
     *
     * @param  array<int|string, int|string>  $selection  what the shopper chose; only read by the
     *                                                    LOCATOR, to name a product in the sentence
     * @param  array<int, string>  $names  product id => name, for the two member sentences
     */
    public static function forReason(
        string $reason,
        ?ProductBundle $bundle = null,
        array $selection = [],
        array $names = []
    ): string {
        if ($reason === ProductBundle::EMPTY_SELECTION) {
            return __('Choose what you would like in this bundle before adding it to your basket.');
        }

        if ($reason === ProductBundle::NOT_ELIGIBLE) {
            return __('One of the items you chose is not offered in this bundle. Please choose again from the items shown.');
        }

        if ($reason === ProductBundle::BELOW_SELECT_MINIMUM) {
            return __('This bundle needs at least :count different items. Please choose more.', [
                'count' => $bundle?->selectMinimum() ?? 1,
            ]);
        }

        if ($reason === ProductBundle::ABOVE_SELECT_MAXIMUM) {
            return __('This bundle takes at most :count different items. Please remove one.', [
                'count' => $bundle?->selectMaximum() ?? 1,
            ]);
        }

        if ($reason === ProductBundle::BELOW_MEMBER_MINIMUM) {
            return self::memberSentence($reason, $bundle, $selection, $names);
        }

        if ($reason === ProductBundle::ABOVE_MEMBER_MAXIMUM) {
            return self::memberSentence($reason, $bundle, $selection, $names);
        }

        if ($reason === self::DEFINITION_WITHDRAWN) {
            return __('This store has changed this bundle since you added it. The items are still in your basket on their own, and you can remove them together if you would rather not keep them.');
        }

        if ($reason === self::PARENT_GONE) {
            return __('The bundle these items came from is no longer on sale. The items are still in your basket on their own.');
        }

        if ($reason === self::MEMBER_GONE) {
            return __('One of the items in this bundle is no longer sold in this shop.');
        }

        if ($reason === self::MEMBER_UNAVAILABLE) {
            return __('One of the items in this bundle is out of stock, so the bundle cannot be completed right now.');
        }

        if ($reason === self::MEMBER_NEEDS_VARIANT) {
            return __('One of the items in this bundle is sold in several options, so it has to be bought on its own page.');
        }

        if ($reason === self::STORAGE_ABSENT) {
            return __('Bundles are not available in this shop yet.');
        }

        if ($reason === self::NO_BASKET) {
            return __('Your basket could not be found. Please reload the page and try again.');
        }

        /*
         * THE LAST RESORT, and it is still a sentence about a bundle rather than the word
         * "invalid". `knows()` is what a test uses to prove this arm is unreachable for every
         * constant the feature can produce; this exists because a reason could arrive from a
         * future definition shape, and a blank toast is worse than a vague one.
         */
        return __('That choice does not match this bundle. Please choose again from the items shown.');
    }

    /**
     * The two per-member sentences, naming the product and the bound where it can be located.
     *
     * @param  array<int|string, int|string>  $selection
     * @param  array<int, string>  $names
     */
    private static function memberSentence(
        string $reason,
        ?ProductBundle $bundle,
        array $selection,
        array $names
    ): string {
        $member = $bundle === null ? null : self::offendingMember($reason, $bundle, $selection);

        if ($member === null) {
            return $reason === ProductBundle::BELOW_MEMBER_MINIMUM
                ? __('One of the items in this bundle is below the quantity this store requires for it.')
                : __('One of the items in this bundle is above the quantity this store allows for it.');
        }

        $name = $names[$member] ?? '';
        $range = $bundle->allowedRangeOf($member);

        if ($name === '') {
            return $reason === ProductBundle::BELOW_MEMBER_MINIMUM
                ? __('One of the items in this bundle needs at least :count of it.', ['count' => $range['min']])
                : __('One of the items in this bundle allows at most :count of it.', ['count' => $range['max']]);
        }

        return $reason === ProductBundle::BELOW_MEMBER_MINIMUM
            ? __('This bundle needs at least :count of :name.', ['count' => $range['min'], 'name' => $name])
            : __('This bundle allows at most :count of :name.', ['count' => $range['max'], 'name' => $name]);
    }

    /**
     * WHICH member the engine's reason is about — a LOCATOR, never a check. See the class docblock.
     *
     * It walks the bundle's members in `ProductBundle::productIds()` order, which is the order
     * `refusalForSelection()` itself walks `$this->bounds`, and stops at the first one whose chosen
     * quantity is outside the range the bundle reports for it in the DIRECTION the reason names.
     * Reading the direction off the reason is what keeps this from being a second decision: it
     * cannot answer "this selection is fine" and it cannot answer a reason the engine did not give.
     *
     * Null when nothing matches, which means this file and the engine disagree. The caller then
     * prints the member-less sentence and the shopper still gets a real reason.
     *
     * @param  array<int|string, int|string>  $selection
     */
    public static function offendingMember(string $reason, ProductBundle $bundle, array $selection): ?int
    {
        $chosen = CartBundleSelection::selectionMap($selection);

        foreach ($bundle->productIds() as $id) {
            $range = $bundle->allowedRangeOf($id);
            $have = $chosen[$id] ?? 0;

            if ($reason === ProductBundle::BELOW_MEMBER_MINIMUM && $have < $range['min']) {
                return $id;
            }

            if ($reason === ProductBundle::ABOVE_MEMBER_MAXIMUM && $have > $range['max']) {
                return $id;
            }
        }

        return null;
    }
}
