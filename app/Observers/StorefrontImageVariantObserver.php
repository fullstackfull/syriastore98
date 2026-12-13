<?php

namespace App\Observers;

use App\Models\Blog;
use App\Models\Category;
use App\Models\ProductBrand;
use App\Models\Testimonial;
use App\Services\ImageVariants;

/**
 * RESPONSIVE VARIANTS FOR THE STOREFRONT IMAGES THAT ARE NOT A PRODUCT'S.  GAP-274 / `P03-A-03`.
 * =================================================================================================
 *
 * `ProductImageVariantObserver` covers `products.cover_image_path` and `product_images.image_path`,
 * and its docblock argues at length for keying on the DATA rather than on the upload path. Every
 * word of that argument applies to the other four tables a storefront picture is stored in, and
 * nothing covered them -- so a category tile, a brand logo, a blog cover and a reviewer's avatar
 * had no variant to offer, whatever the markup asked for.
 *
 * THE FOUR, AND WHY THESE FOUR. Measured by reading every `<img>` in the four storefront view trees
 * and taking the ones whose `src` is a MERCHANT-OWNED stored path (the same set
 * `StorefrontImageFallbackTest` already governs for its own question):
 *
 *     categories.image_path    the collection tile on the home page and on /collections
 *     categories.icon_path     the category icon in a header and a home-page tile
 *     product_brands.logo      the brand strip
 *     blogs.cover_image_path   the article card and the article page's own banner
 *     testimonials.avatar      the reviewer's face in all three themes
 *
 * A theme-SETTING image (a logo, a favicon, a hero slide, an offer banner) is deliberately not
 * here: those are `settings` rows rather than a model, so there is no Eloquent event to hang this
 * on, and `StorefrontImageFallbackTest`'s standing decision already treats them as branding rather
 * than catalogue content.
 *
 * THE EVENT PAIR IS THE ONE ITS SIBLING MEASURED, and the reasoning is not re-derived here: after an
 * insert Laravel's `performInsert()` never calls `syncChanges()`, so `wasChanged()` is FALSE on a
 * freshly created row and a `saved`-only hook would generate nothing for a new category;
 * `wasRecentlyCreated` is not a substitute, because it stays true on that model INSTANCE for every
 * later save of the same object. So: `created` always, `saved` only when the column really changed.
 *
 * THE STORE COMES FROM THE ROW, NEVER FROM THE REQUEST -- `$model->store_id` as persisted, not
 * `$request->store_id`, which CLAUDE.md records as the shape of four separate defects. A null or
 * non-numeric value is passed as null, which `ImageVariants::generate()` reads as "do not check the
 * folder's owner" and which still confines the write to the folder the PATH names.
 *
 * COST. Up to five `gd` resizes per changed column, skipping any rung already on disk, capped at 40
 * megapixels of source, and `generate()` cannot throw -- a category save must not fail because an
 * image could not be resized. `Category` carries TWO columns, so a save that changes both costs
 * both; that is the upper bound and it is bounded per row.
 */
final class StorefrontImageVariantObserver
{
    /**
     * WHICH COLUMN HOLDS THE PICTURE, PER MODEL.
     *
     * Declared rather than branched so that a model added to `AppServiceProvider` without an entry
     * here fails loudly in the test that pins this map, instead of silently generating nothing --
     * which is what "no variants" and "this feature was never wired up" look like from a storefront.
     *
     * @var array<class-string, list<string>>
     */
    public const COLUMNS = [
        Category::class => ['image_path', 'icon_path'],
        ProductBrand::class => ['logo'],
        Blog::class => ['cover_image_path'],
        Testimonial::class => ['avatar'],
    ];

    public function created(object $model): void
    {
        foreach (self::columnsFor($model) as $column) {
            $this->generateFor($model, $column);
        }
    }

    public function saved(object $model): void
    {
        foreach (self::columnsFor($model) as $column) {
            if ($model->wasChanged($column)) {
                $this->generateFor($model, $column);
            }
        }
    }

    private function generateFor(object $model, string $column): void
    {
        ImageVariants::generate(
            is_string($model->{$column} ?? null) ? $model->{$column} : null,
            self::storeOf($model->store_id ?? null)
        );
    }

    /** @return list<string> */
    private static function columnsFor(object $model): array
    {
        return self::COLUMNS[$model::class] ?? [];
    }

    /** A store id that is actually a store id, or null. */
    private static function storeOf($value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($id) && $id > 0 ? $id : null;
    }
}
