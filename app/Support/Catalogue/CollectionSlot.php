<?php

namespace App\Support\Catalogue;

/**
 * `PRD-006`'s "ربطها بالثيمات" — THE NAMED REGIONS A COLLECTION CAN BE PLACED IN.
 * =================================================================================================
 *
 * A slot is a CONTRACT BETWEEN THE MERCHANT'S SCREEN AND A THEME: the merchant says *"Summer goes
 * in the home page's featured row"*, and a theme that renders `home_featured` shows it. The
 * vocabulary is first-party and closed, so a merchant cannot invent a slot no theme renders — a
 * placement nobody draws is the F237 shape this repository keeps re-finding, and it is invisible
 * because nothing errors.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE SLOTS ARE THE SAME FOR ALL THREE THEMES
 * -------------------------------------------------------------------------------------------------
 *
 * `themes/` holds `stylique`, `techzonix` and `greentic`, and there are FOUR copies of
 * `front_end/layouts/app.blade.php` — one per theme plus the `resources/views` fallback — with the
 * theme's own winning through `Theme::set()` → `prependLocation()`. Giving each theme its own slot
 * names would mean a merchant's placements silently emptying when they switch theme, which is the
 * opposite of what "linked to themes" should feel like. So the NAMES are shared and the PLACEMENT
 * is per theme: switching theme keeps the merchant's intent and lets them place differently if they
 * want to.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS DOES NOT DO, STATED PLAINLY
 * -------------------------------------------------------------------------------------------------
 *
 * **No theme template is edited by this change, so nothing renders yet.** Editing the storefront
 * layouts is Phase 03's lane and would have to be done four times; doing it from here would put a
 * catalogue change into three themes' markup with no owner decision about where the row goes or
 * what it looks like. What is delivered is the LINK: the merchant can place a collection, and
 * `ProductCollectionResolver::placements()` answers a theme's question in one call. A theme adds
 * one include when Phase 03 takes it.
 *
 * That is a deliberate boundary and not an omission — the alternative is a half-designed row
 * appearing on live shop fronts.
 */
final class CollectionSlot
{
    /** The main row on the shop's front page. */
    public const HOME_FEATURED = 'home_featured';

    /** A second row further down the front page. */
    public const HOME_SECONDARY = 'home_secondary';

    /** Beside the catalogue listing. */
    public const SHOP_SIDEBAR = 'shop_sidebar';

    /** Under a single product — "goes well with". */
    public const PRODUCT_RELATED = 'product_related';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::HOME_FEATURED, self::HOME_SECONDARY, self::SHOP_SIDEBAR, self::PRODUCT_RELATED];
    }

    /** @return array<string,string> slot => translation key for the merchant's form */
    public static function labels(): array
    {
        return [
            self::HOME_FEATURED => 'Home page, featured row',
            self::HOME_SECONDARY => 'Home page, second row',
            self::SHOP_SIDEBAR => 'Shop page, sidebar',
            self::PRODUCT_RELATED => 'Product page, goes well with',
        ];
    }

    /** NULL for an unknown slot, never a default: a misplaced row is worse than a refused save. */
    public static function normalise(mixed $slot): ?string
    {
        if (! is_string($slot)) {
            return null;
        }

        $token = strtolower(trim($slot));

        return in_array($token, self::all(), true) ? $token : null;
    }
}
