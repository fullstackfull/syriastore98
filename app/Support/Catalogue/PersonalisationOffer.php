<?php

namespace App\Support\Catalogue;

use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\Store;
use App\Services\ProductCustomisations;
use App\Support\Commerce\VariantOptionTerms;

/**
 * `PRD-003` — EVERYTHING THE SHOPPER'S PERSONALISATION FORM NEEDS, DECIDED BEFORE THE VIEW RUNS.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * The same division of labour `BundleBasket::offer()` and the bundle selector use: this class
 * resolves, the view renders, and the view decides nothing. The reason is not tidiness — a Blade
 * file is not reachable by a unit test, so a rule that lives in one is a rule nothing can measure
 * except by rendering a page.
 *
 * -------------------------------------------------------------------------------------------------
 * `[]` IS THE NORMAL ANSWER AND MEANS "THE PAGE IS UNCHANGED".
 * -------------------------------------------------------------------------------------------------
 *
 * {@see forProduct()} answers an empty array for every product that offers no customisation field,
 * and for every environment whose `PRD-003` migration has not run. The include then renders
 * nothing at all, so a product nobody has personalised is byte-identical to the page before this
 * feature existed — the property `ShopperBundleSelectorTest` asserts in both directions for the
 * bundle selector, asserted here the same way.
 *
 * -------------------------------------------------------------------------------------------------
 * A FILE FIELD IS DELIBERATELY NOT OFFERED, AND THAT IS A STATED RESIDUAL RATHER THAN AN OVERSIGHT.
 * -------------------------------------------------------------------------------------------------
 *
 * `PRD-003` names file customisations and {@see ProductCustomisations::recordFile()} is the hook
 * that stores one, judged by `App\Services\StoredPathPolicy`. What is missing is the COLLECTOR: an
 * upload door on the storefront takes a file from an unauthenticated visitor (a guest may fill a
 * basket, correctly), which is an abuse surface and its own decision rather than a line in this
 * slice. So {@see forProduct()} excludes file fields from `fields`, reports them separately in
 * `files`, and `ProductCustomisations::judge()` never refuses an add for an unanswered file field —
 * which is what stops a merchant's file field making their product unbuyable. The count is
 * reported rather than silently dropped so the gap is visible to whoever picks it up.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STORE COMES FROM THE ROUTE, AND THE ATTRIBUTE ROWS ARE CHECKED AGAINST IT.
 * -------------------------------------------------------------------------------------------------
 *
 * `getCurrentStore()` reads the DEFAULT guard (`web`): null for a shopper, and the WRONG store for
 * a shopper who also holds a panel login. So the caller passes the route's own store, exactly as
 * `HomeController::product_detail()`'s other resolvers are passed it.
 *
 * `products.product_attribute` names attribute ids, and `Utility::ProductAttribute()` — which the
 * shipped variant partial uses — resolves them with a bare `find()`. `ProductAttribute` is outside
 * `config/tenancy.php`'s `scoped_models`, so that reaches every tenant's attribute names. The ids
 * are the merchant's own stored column rather than request input, so this is not an injection
 * point; it is read with the store predicate anyway, on the writer's PROVABLE-MISMATCH rule — a
 * row whose own `store_id` is NULL is accepted, because the column is nullable and refusing those
 * would empty a legitimate chooser, which is the defect `P4-F119` already cost this surface once.
 */
final class PersonalisationOffer
{
    /**
     * What this product lets a shopper choose, or `[]` when it lets them choose nothing.
     *
     * @return array{
     *     product: Product,
     *     fields: \Illuminate\Support\Collection<int, \App\Models\ProductCustomisation>,
     *     files: \Illuminate\Support\Collection<int, \App\Models\ProductCustomisation>,
     *     variants: list<array{name: string, options: list<string>}>,
     *     needsVariant: bool
     * }|array{}
     */
    public static function forProduct(?Store $store, ?Product $product): array
    {
        if (! $store || ! $product || empty($store->id) || empty($product->id)) {
            return [];
        }

        $offered = ProductCustomisations::forProduct($store->id, $product->id);

        $fields = $offered->reject(
            fn ($field) => CustomisationFieldType::storesAFile($field->type)
        )->values();

        if ($fields->isEmpty()) {
            return [];
        }

        return [
            'product' => $product,
            'fields' => $fields,
            'files' => $offered->filter(
                fn ($field) => CustomisationFieldType::storesAFile($field->type)
            )->values(),
            'variants' => self::variantChoices($store, $product),
            'needsVariant' => (int) $product->variant_product === 1,
        ];
    }

    /**
     * THE VARIANT CHOOSER, AS DATA, SO THE FORM CAN CARRY IT.
     *
     * The shipped chooser sits in its own `<form class="variant_form">`, which exists only to be
     * serialised by `front-theme.js` — so its selects are OUTSIDE any form that posts to the
     * server. A personalisation form that did not carry them would add the page's DEFAULT variant
     * however the shopper had set the chooser: they choose red, type a name, and receive the
     * default colour with the right engraving. Rendering the same `varint[<attribute>]` selects
     * inside the posting form, and resolving them with {@see VariantCombination::resolve()}, is
     * what makes one submit mean one thing.
     *
     * THE TERMS COME FROM `VariantOptionTerms::forAttribute()`, the helper written for `P4-F119`:
     * the merchant's CREATE form stores option ids and the EDIT form stores terms, and resolving
     * only one shape is how every edited product's chooser rendered EMPTY — an unsellable product
     * with nothing in the merchant UI to say so. A second resolution here would re-acquire that
     * defect in a new place.
     *
     * @return list<array{name: string, options: list<string>}>
     */
    private static function variantChoices(Store $store, Product $product): array
    {
        if ((int) $product->variant_product !== 1) {
            return [];
        }

        $declared = json_decode((string) $product->product_attribute);

        if (! is_array($declared)) {
            return [];
        }

        $choices = [];

        foreach ($declared as $entry) {
            if (! is_object($entry) || ! isset($entry->attribute_id)) {
                continue;
            }

            $attribute = ProductAttribute::query()
                ->where('product_attributes.id', (int) $entry->attribute_id)
                ->first();

            if (! $attribute) {
                continue;
            }

            if (! empty($attribute->store_id) && (int) $attribute->store_id !== (int) $store->id) {
                continue;
            }

            // The merchant's per-product switch for this attribute: the same key the shipped
            // partial reads, so an attribute hidden there is hidden here.
            $switch = 'for_variation_' . $attribute->id;

            if ((int) ($entry->$switch ?? 0) !== 1) {
                continue;
            }

            $options = VariantOptionTerms::forAttribute(
                $product,
                $attribute->id,
                $entry->values ?? []
            );

            if (! is_array($options) || $options === []) {
                continue;
            }

            $choices[] = [
                'name' => (string) $attribute->name,
                'options' => array_values(array_map('strval', $options)),
            ];
        }

        return $choices;
    }
}
