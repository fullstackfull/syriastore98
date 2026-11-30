<?php

namespace App\View\Composers;

use App\Models\Store;
use Illuminate\View\View;

/**
 * `J43` — THE ONE MARKETING CARD THEME THAT PRINTS A STORE'S SUB-TITLE AS MARKUP.
 * =================================================================================================
 *
 * `packages/workdo/Marketing/src/resources/views/card/theme2/index.blade.php` prints
 * `{!!  $store->industry  !!}`. **Eighteen of the other twenty card themes print the same column
 * with `{{ }}`, and the remaining two (`theme4`, `theme8`) do not print it at all**, measured per
 * theme as an exact map by `VendoredModuleRawPrintContainmentTest::test_theme2_is_the_only_card_theme_that_prints_the_sub_title_as_markup`,
 * and the editor behind it is `Form::text('sub_title', $store->industry, …)` in the module's own
 * `store/index.blade.php` — a plain text field, not a rich-text one. So the raw print is an accident
 * of one file, exactly like the three the `J43` census already found and closed
 * (`themes/stylique` and `themes/techzonix` printing a shopper's review description raw while
 * `themes/greentic` printed the identical value with `{{ }}`, and `front_end/pages/faq.blade.php`
 * printing an answer raw nine lines below its question).
 *
 * WHY IT MATTERED. `GET cards/{slug}` (`Workdo\Marketing\app\Http\Controllers\StoreController::getcard()`) carries **no authentication**
 * — it is `storefront` in `App\Support\ModuleRouteManifest` — and MEASURED on this tree before this
 * class existed, a request with no session at all answered **HTTP 200 with
 * `<img src=x onerror=…>` verbatim** out of `stores.industry`
 * (`Tests\Feature\Security\VendoredModuleRawPrintContainmentTest`). The writer is a signed-in
 * merchant or staff member holding `Update Store Data`, which the Marketing module's own
 * `PermissionTableSeeder` grants to the global `admin` role; so the value crosses from a panel
 * principal to an anonymous reader, which is the boundary this is about.
 *
 * ===========================================================================================
 *  WHY A VIEW COMPOSER, AND WHY `e()` RATHER THAN THE SANITIZER
 * ===========================================================================================
 *
 * `packages/workdo/` is vendored and is not edited. The two routes a host has are a verbatim
 * override view under `resources/views/vendor/<namespace>/…` (P1-SEC-75 does that for the two
 * Helpdesk ticket views) and escaping the value where it is built (P1-SEC-80 does that in
 * `ProductVariant::variantlist()`, which is why the two vendored `SkipCart` views that print it
 * carry disposition `E` and not `M`). Neither is available as written here: the value is read
 * straight off a model in the view, so there is no builder to fix; and an override of that view
 * would be a **1,991-line verbatim copy** whose other six raw prints — a merchant's custom JS, a
 * custom HTML block, a flashed message — would be DUPLICATED into `resources/views` as six more
 * census entries, three of them in the `C` class the owner's J43 decision is still open on. A copy
 * that inflates the figure the owner reads, in order to fix one line, is the wrong trade.
 *
 * A composer runs after the handler has handed its data to the view and before the view renders, and
 * `$view->with()` is the last writer of the key — the mechanism
 * `App\View\Composers\CampaignsTenantFilterScope` already uses in this application for the same
 * reason. Registered by NAME from `App\Providers\ViewServiceProvider`: the `marketing::` namespace
 * exists only while the module is loaded, and a composer for a view that never renders costs
 * nothing.
 *
 * `e()` AND NOT `RichText::clean()`, because the question is what the sibling themes do with
 * this column, and `{{ }}` *is* `e()`. The value is still shown; it is shown as text. Using the
 * sanitizer would admit `<b>` here and nowhere else, i.e. it would make theme2 the one theme whose
 * sub-title is rich text, which nothing in the product asks for.
 *
 * TWO RENDERERS, ONE COMPOSER, AND THAT IS WHY IT IS KEYED ON THE VIEW. `marketing::card.<theme>.index`
 * is rendered by `Workdo\Marketing\app\Http\Controllers\StoreController::getcard()` (the public
 * `GET cards/{slug}`) and again by `::cardpdf()` (`GET business/{slug}/get_card`, which unlike the
 * first is inside the module's own `['auth', 'web', 'PlanModuleCheck:Marketing']` group), both
 * passing a `store` key -- measured, by searching both view trees and `app/` for the view name. The
 * anonymous reader is the first route only; the composer covers both, and covers the next one,
 * which a fix inside either handler would not.
 *
 * `$business` IS THE SAME OBJECT, and it does not need composing. `getcard()` ends with
 * `$business = $store;`, so the view holds one model under two keys -- but `theme2` prints
 * `industry` only through `$store`, which the per-theme enumeration in the test asserts as an exact
 * map, so a module update that switched the print to `$business` reddens the build.
 *
 * A COPY, NOT THE MODEL IN HAND. `clone` + `setAttribute` leaves the instance the controller holds
 * (and whatever `getStore()` memoised) untouched — PHP copies the attribute array by value — and
 * `syncOriginal()` makes the copy non-dirty, so even a `save()` somebody adds later cannot write the
 * escaped text back into the column. Nothing in that view saves (checked: it holds no `->save(`,
 * `->update(` or `->delete(`), and this must stay true of any fix that mutates a model for display.
 *
 * THE OTHER THEMES ARE DELIBERATELY NOT COMPOSED. The eighteen that print the column escape it
 * already, so adding
 * them here would print `&amp;` for an ampersand on every one of their card pages. The direction
 * that matters is therefore pinned by a control case, and the premise case asserts that the vendored
 * view still prints the value RAW — so a module update that changes theme2 to `{{ }}` reddens the
 * build instead of silently double-escaping it.
 */
class MarketingCardStoreText
{
    /**
     * The ONE card view that prints `industry` as markup.
     *
     * Named here and not derived, because "every theme" is the wrong answer: see the class docblock.
     */
    public const VIEWS = ['marketing::card.theme2.index'];

    public function compose(View $view): void
    {
        $store = $view->getData()['store'] ?? null;

        if (! $store instanceof Store) {
            return;
        }

        $view->with('store', self::withSubTitleAsText($store));
    }

    /**
     * The store as that one view may print it: `industry` escaped, everything else untouched.
     *
     * SEPARATE FROM `compose()` so the behaviour can be asserted without a rendered page, and
     * returning the SAME instance when there is nothing to escape, so an ordinary store's page is
     * byte-for-byte what it was.
     */
    public static function withSubTitleAsText(Store $store): Store
    {
        $industry = $store->getAttribute('industry');

        if (! is_string($industry) || $industry === '') {
            return $store;
        }

        $copy = clone $store;
        $copy->setAttribute('industry', e($industry));
        $copy->syncOriginal();

        return $copy;
    }
}
