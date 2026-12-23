<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Store;
use App\Models\Product;
use Illuminate\View\FileViewFinder;
use Illuminate\View\ViewServiceProvider as ConcreteViewServiceProvider;
use DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\App;
use App\Models\Utility;
use App\Models\User;
use App\Models\Setting;
use App\Models\ThemeCustomize;
use Qirolab\Theme\Theme;

class ViewServiceProvider extends ConcreteViewServiceProvider
{
    public function boot()
    {
        /*
         * P1-SEC-69 (b). The Campaigns module builds its store, product and user lists inline in
         * its own controller, with the bare `created_by = creatorId()` predicate this branch has
         * been removing everywhere else -- so for a principal rooted at the OPERATOR the screen
         * offered the operator's stores and products. `packages/workdo/` is not edited, and a
         * composer is the last writer of a key the handler set, so this narrows those lists without
         * touching the module. Registered by NAME: the `campaigns::` namespace exists only while
         * the module is loaded, and a composer for a view that never renders costs nothing.
         */
        View::composer(\App\View\Composers\CampaignsTenantFilterScope::VIEWS, \App\View\Composers\CampaignsTenantFilterScope::class);

        /*
         * J43 -- `Marketing/card/theme2/index.blade.php` is the ONE of the twenty-one card themes
         * that prints `$store->industry` with `{!! !!}`; `GET cards/{slug}` carries no
         * authentication, so a merchant's sub-title reached an anonymous visitor as markup
         * (measured). Registered by NAME for the same reason as the line above: the `marketing::`
         * namespace exists only while the module is loaded. See the composer for why this is not an
         * override view and why `e()` rather than the sanitizer.
         */
        View::composer(\App\View\Composers\MarketingCardStoreText::VIEWS, \App\View\Composers\MarketingCardStoreText::class);

        /*
         * `P03-C-02` -- THE OFFICIAL STORE SYRIA SITE IS AN UNREFERENCED ISLAND, AND THIS IS THE
         * LINK TO IT.
         *
         * The row's gap is "seven well-built, well-tested pages that no visitor path reaches". Its
         * `Next action` names two branches -- `/platform` becomes what `/` serves, or the landing
         * page links to it -- and this is the second. The first is already a one-switch operator
         * choice (`platform_front_door`, `HomeController::Landing`) and is the owner's to take;
         * this one moves nothing, so it needs no decision. `PHASE-03-C-FAMILY-DISPOSITIONS.md` §2
         * records both halves.
         *
         * Registered by NAME for the same reason as the two composers above, and the composer
         * pushes into the `@stack('campaignsPage')` that the vendored layout already renders --
         * `packages/workdo/` is not edited, and the Campaigns module reaches the same stack the
         * same way from its own provider. The composer's own docblock has the rest.
         */
        View::composer(\App\View\Composers\LandingPageOfficialSiteLink::VIEWS, \App\View\Composers\LandingPageOfficialSiteLink::class);

        View::composer(['front_end.layouts.app', 'main_file', 'front_end.pages.*', 'front_end.Auth.*'], function ($view) {
            // PHASE 03 M0 -- THE GUARD BELOW USED TO SIT FOUR LINES FURTHER DOWN, AND SO HAD NEVER
            // ONCE EXECUTED.
            //
            // `abort(404)` was already written for a null store. But `getThemeSetting($store->id,
            // ...)`, `getAdminAllSetting($store->created_by, ...)` and the `Category` query all
            // dereferenced `$store` BEFORE it. On PHP 8 "Attempt to read property on null" is a
            // warning, and Laravel's handler promotes a warning to an ErrorException -- so a
            // storefront page requested with an unknown slug answered 500 and the 404 three lines
            // later was unreachable code.
            //
            // MEASURED on the dev fixture, unknown slug, no Referer: `/about`, `/address`,
            // `/order` and `/wishlist` all answered 500 while answering 200 for a real slug. One
            // reordering fixes all four, because the composer -- not any controller -- is where
            // they crashed; `about_page()` does not even look the store up.
            //
            // `$store` is initialised because it is otherwise UNASSIGNED when a request carries
            // neither `storeSlug` nor `theme` (a console render, or a view name that matches these
            // patterns from an unexpected route). That was an undefined-variable warning promoted
            // the same way, i.e. another 500. Fail closed instead.
            $store = null;

            // `!== null`, NOT truthiness: `request()->route('storeSlug')` is the STRING '0' for a
            // store whose slug is `0`, and '0' is falsy in PHP. Under the old truthiness test this
            // branch was skipped, `$store` stayed null, and the guard below -- now that it can
            // actually fire -- answered 404 for a store that EXISTS. The same falsy-string rule
            // made `storeSlug()` answer 403 for it. Found by the regression test, not by reading.
            if (request()->route('storeSlug') !== null && !request()->route('theme')) {
                $store = Store::where('slug', request()->route('storeSlug'))->first();
            } else if (request()->route('theme')) {
                $store = Store::find(getCurrentStore());
                if ($store) {
                    $store->theme_id = request()->route('theme');
                } 
            }

            if (!$store) {
                abort(404);
            }

            $customer = auth('customers')->user() ?? null;
            $customer_name = $customer ? $customer->first_name . ' ' . $customer->last_name : null;
            $themeSettings = getThemeSetting($store->id, $store->theme_id);
            $adminSetting = getAdminAllSetting($store->created_by, $store->id);
            $CategoryList = Category::where('status', 1)->where('store_id', $store->id)->get();

            /*
             * CUST-003 — «بحث ذكي ومرادفات وفلاتر ديناميكية». `where('status', 1)`, AND THE LINE
             * ABOVE IS THE EVIDENCE IT WAS AN OMISSION RATHER THAN A DECISION.
             *
             * This is the dataset all three themes' `front_end/partison/header.blade.php` iterate
             * into the storefront search dropdown, so it is embedded in the SOURCE OF EVERY
             * STOREFRONT PAGE whether or not anybody searches. Without the predicate it carried the
             * names of the merchant's UNPUBLISHED products — measured by rendering
             * `/{slug}/home` and finding an inactive product's name in the body.
             *
             * `$CategoryList` two lines up is already `Category::where('status', 1)`, and
             * `HomeController::product_page_filter` — the storefront's own filter panel — is already
             * `->where('status', 1)`. So the rule exists in this requirement's surface and three
             * doors skipped it; this applies the existing rule rather than inventing one.
             *
             * `products.status` is `integer default 1 comment '0 => Inactive, 1 => Active'`, so a
             * store that has never deactivated anything sees no change at all.
             *
             * BOUNDED AS OF `CUST-003`'s typeahead slice, on the SAME number the live endpoint
             * uses (`HomeController::SEARCH_SUGGESTION_LIMIT`). It was reported rather than taken
             * when this share was last touched, because dropping products out of a dropdown is a
             * UX decision; the decision has since been made and the constant carries it.
             *
             * WHAT THIS SHARE IS: the `<datalist id="products">` every theme header renders before
             * a shopper has typed anything. Unbounded, it was the whole published catalogue
             * serialised into EVERY page of the storefront -- the heavier half of the typeahead's
             * cost, and invisible because it is a view variable rather than a request.
             *
             * THE CAP IS SAFE ONLY BECAUSE THE DROPDOWN IS LIVE IN ALL THREE THEMES. The initial
             * twelve are a starting set; `front-theme.js`'s `search_data()` replaces them from
             * `search.product` as the shopper types, and the same slice that capped this gave
             * greentic and stylique the `.search_input` class their inputs lacked, without which
             * their lists never refreshed. Capping this WITHOUT that would have been a real
             * reduction: a shopper would have been offered twelve products and no way to reach the
             * thirteenth from the box.
             *
             * `orderBy('name')` for the same reason the endpoint has it: a `limit` with no order is
             * whichever rows the engine produced, which differs between MySQL and SQLite.
             */
            $search_products = Product::where('store_id', $store->id)
            ->where('status', 1)
            ->orderBy('name')
            ->limit(\App\Http\Controllers\HomeController::SEARCH_SUGGESTION_LIMIT)
            ->pluck('name', 'id');
            $languages = Utility::languages();
            
            $slug =  $store->slug;

            /*
             * GAP-118 / P03-MP-02 -- THE MERCHANT'S SEO META, WHICH WAS WIRED TO NOTHING.
             *
             * `POST /seo-setting` (`AppSettingController::seoSettings`, route `seo.settings`) has
             * always stored `metakeyword`, `metadesc` and `metaimage` into `settings` under the
             * merchant's own `store_id`. No reader existed. MEASURED before this change, on four
             * stores each with all three values stored and on all twelve storefront pages that
             * answer 200: ten of the twelve `<meta>` tags carried `config('app.name')` -- the
             * PLATFORM's name -- on every page of every store, `og:image` included, where a URL
             * belongs. Only `og:url` and `twitter:url` were per-store, because `$slug` was the one
             * argument the layout passed.
             *
             * THIS IS THE RIGHT PLACE and not a controller: all FOUR copies of
             * `front_end/layouts/app.blade.php` (one per installed theme plus the `resources/views`
             * fallback) already call
             *
             *     {!! metaKeywordSetting($metakeyword ?? null, $metadesc ?? null, $metaimage ?? null, $slug) !!}
             *
             * and a composer is keyed on the view NAME, under which all four resolve. So one
             * registration feeds every copy and no Blade file had to change -- which matters,
             * because a layout-level storefront change made in fewer than four places silently
             * does nothing for the other themes.
             *
             * `$store->id` IS PASSED EXPLICITLY, AND THAT IS THE WHOLE TENANCY CONTROL.
             * `Utility::GetValueByName($name)` with no store id defaults to
             * `getCurrentStore() ?: getRouteStoreId()`, and `getCurrentStore()` reads
             * `current_store` off the DEFAULT (`web`) guard. Storefront routes are inside the `web`
             * group and the session cookie path is '/', so a merchant with a live panel session is
             * a populated web-guard principal on every storefront request -- other merchants'
             * storefronts included. The default would therefore have printed store A's SEO metadata
             * into store B's <head> for that visitor. `$store` here is the row this composer
             * already resolved from `request()->route('storeSlug')`, which is the only correct
             * answer for a storefront page.
             * Driven by Tests\Feature\Storefront\StorefrontSeoMetaPerStoreTest.
             *
             * '' IS NORMALISED TO NULL because the helper's `?? config('app.name')` fallback only
             * fires on null. `settings.value` has no length or NOT NULL constraint and several
             * handlers write `$request->all()`, so an empty string is a state the table reaches --
             * and it would otherwise render an empty title on every page of that store.
             *
             * THE IMAGE BECOMES AN ABSOLUTE URL. `og:image` and `twitter:image` are read off-site,
             * where the stored relative path resolves against nothing; `get_file()` is what the
             * merchant settings screen already uses on this same value (AppSettingController:139).
             *
             * The values are merchant-supplied and `GetValueByName` applies no filter to these
             * names, so they arrive verbatim at a `{!! !!}` print: the escaping inside
             * `metaKeywordSetting()` is the whole of the defence and is a precondition of this
             * wiring, not a separate concern (tests/Unit/Security/MetaKeywordSettingEscapingTest).
             */
            $storeMeta = static function (string $name) use ($store) {
                $value = Utility::GetValueByName($name, $store->id);

                return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
            };

            $metakeyword = $storeMeta('metakeyword');
            $metadesc = $storeMeta('metadesc');
            $metaimage = $storeMeta('metaimage');
            if ($metaimage !== null) {
                /*
                 * `get_file()` ends in `catch (\Throwable) { return ''; }`, so a store whose
                 * platform operator has `storage_setting = 'wasabi'` with any of the four wasabi
                 * keys unset gets '' back -- an undefined-array-key warning that Laravel promotes
                 * and this function swallows. That is a reachable state, not a hypothetical: none
                 * of those keys is NOT NULL and the settings screen writes them only when remote
                 * storage is configured. '' would print `content=''` rather than falling back, so
                 * it is normalised to null and the helper's existing fallback applies instead.
                 */
                $resolved = get_file($metaimage);
                $metaimage = is_string($resolved) && trim($resolved) !== '' ? $resolved : null;
            }

            // PHASE 03 M0 -- `$currentTheme` reaches the layout, which builds every stylesheet and
            // script URL as `asset('themes/' . $currentTheme . '/assets/...')`. For a store with no
            // theme chosen `theme_id` is the empty STRING, so SIX asset URLs came out as
            // `themes//assets/...` -- measured on a themeless fixture store, and all six 404.
            // `Theme::set('')` on the next line also undid the view root the middleware had just
            // resolved.
            //
            // Same existing configuration as the middleware and `getThemeSetting()` use, so all
            // three now agree on one answer for a themeless store instead of three different ones.
            $currentTheme = (string) $store->theme_id !== ''
                ? $store->theme_id
                : (string) config('theme.active');

            Theme::set($currentTheme);

            /*
             * `P03-MP-01(a)` — THE URL'S OWN LOCALE, AND THIS IS THE RESOLVER THAT DECIDES A PAGE.
             *
             * There are three locale resolvers on the public surface and this composer is the LAST
             * one to run on a page render: `SetLocate` (appended to the whole `web` group), then
             * `ThemeLanguage` (route middleware), then this. `ThemeLanguage`'s own docblock records
             * what that ordering cost — a cross-tenant locale defect in the middleware was masked
             * for months because this composer overwrote it on every page, and only a JSON route,
             * which composes no view, exposed it.
             *
             * So a locale-addressable URL that taught only the middleware would have changed
             * `<html lang>` and left `$currantLang` — and with it the `dir` attribute all three
             * theme layouts build from it — answering with the store's default. The Arabic page
             * would have been laid out left to right.
             * `MultilingualLocaleResolutionTest` asserts `lang` and `dir` on every locale case for
             * exactly that reason, and its first draft's wrong oracle is recorded there.
             *
             * `forRequest()` answers null for every URL that names no locale and for every route
             * that is not public content, so the existing cookie-then-store ladder is untouched on
             * every request that reaches it today.
             */
            $currantLang = \App\Support\Seo\PublicLocales::forRequest()
                ?? \Cookie::get('LANGUAGE')
                ?? $store->default_language;

            /*
             * `GAP-117`. THE COOKIE AND THE COLUMN ARE BOTH UNVALIDATED, AND THIS LINE IS THE ONE
             * THAT DECIDES A PAGE.
             *
             * `$currantLang` also becomes the view's own `dir` source below, so the guard has to be
             * here and not only at `setLocale()`: a value the translator refuses used to throw out
             * of this composer and answer HTTP 500 for the whole storefront -- measured for
             * `stores.default_language` holding `'not a language!!'`, `'a!'` or `'ar/../en'`, which
             * the merchant's own settings form stores without validation. An empty column, a real
             * state in the fixture data, rendered `<html lang="">`.
             *
             * `SafeLocale::orFallback()` passes an acceptable value through untouched, so no store
             * that renders today changes language; `PublicLocales::effectiveDefault()` is NOT used
             * here because it answers the different question of which locale the BARE URL serves
             * and would resolve the platform default even for a value this page can serve.
             */
            $currantLang = \App\Support\Localization\SafeLocale::orFallback($currantLang);

            App::setLocale($currantLang);
            $data = [
                'languages' => $languages,
                'currentTheme' => $currentTheme,
                'currantLang' => $currantLang,
                'store' => $store,
                'themeSettings' => \App\Support\Theme\ShippedThemeText::forShopper($themeSettings, $store->theme_id), // GAP-259
                'slug' => $slug,
                'search_products' => $search_products,
                'MainCategoryList'=> $CategoryList,
                'customer_name' => $customer_name,
                'customer' => $customer,
                'adminSetting' => $adminSetting,
                'metakeyword' => $metakeyword,     // GAP-118: the store's own SEO meta, by store id
                'metadesc' => $metadesc,
                'metaimage' => $metaimage,
            ];
            $view->with($data);
        });

        
        /*
         * `PRD-005` / `GAP-184` -- THE HISTORICAL BUNDLE READ.
         * `BundleProductMemberOwnershipGuard` closed the write side; a `bundle_products` row
         * written before it existed can still name another tenant's products, and the vendored
         * `Workdo\BundleProduct\app\Providers\ViewComposer::boot()` reads BOTH the row and its
         * members with no `store_id` predicate -- on a page that needs no login. Registered by
         * NAME for the same reason as the two registrations at the top of this method: the
         * `bundle-product::` namespace exists only while the module is loaded. See the composer
         * for why this is not an override view, and why neither of its two arms can widen what
         * the page shows.
         *
         * LAST IN THIS METHOD ON PURPOSE, not beside its two siblings: eleven files cite this one
         * by LINE (`ViewServiceProvider:23`, `:50-55`, `:63-68`, `:65`, `:89-106`, `:101,128`,
         * `:173` and more), so a registration added at the top would have made every one of them
         * stale -- CLAUDE.md's line-keyed-citation hazard, arriving in the file that carries the
         * most of them. Composer order is observable only among composers of the SAME view name,
         * and this view name is shared with nothing, so the position costs nothing behaviourally.
         * Measured: lines 1-252 are byte-identical to the previous revision.
         */
        View::composer(
            \App\View\Composers\BundleProductStorefrontScope::VIEWS,
            \App\View\Composers\BundleProductStorefrontScope::class
        );
    }

    /**
     * Register the view finder implementation.
     *
     * @return void
     */
    public function registerViewFinder()
    {
        if(file_exists(storage_path() . "/installed"))
        {
            $local = parse_url(config('app.url'))['host'];
            // Get the request host
            $remote = request()->getHost();
            // Get the remote domain
            // remove WWW
            $remote = str_replace('www.', '', $remote);
         
            try {
            // P1-SEC-29: only a row whose own store has the matching flag on counts (App\Services\HostClaims).
            $subdomain = \App\Services\HostClaims::row('subdomain', $remote);
            $domain = \App\Services\HostClaims::row('domains', $remote);
    
            if ($subdomain || $domain ) {
                if ($subdomain) {
                    $enable_subdomain = DB::table('settings')->where('name','enable_subdomain')->where('value','on')->where('store_id',$subdomain->store_id)->first();
                    if ($enable_subdomain) {
                    $admin = DB::table('users')->find($enable_subdomain->created_by);
                        if ($enable_subdomain->value == 'on' &&  $enable_subdomain->store_id == $admin->current_store) {
                            $store = DB::table('stores')->find($admin->current_store);
                            if ($store) {                              
                                \Config::set('view.paths',[resource_path('views'), base_path('themes/'.$store->theme_id.'/views')]);
                            }
                        } else {
                            if (request()->segments()) {
                                $slug =request()->segments()[0];                    
                                if ($slug != 'admin' && $slug != 'logout' && $slug != 'install' && $slug != 'api') {
                                    $store = DB::table('stores')->where('slug',$slug)->first();                                    
                                    if ($store) {
                                        \Config::set('view.paths',[
                                            resource_path('views'),
                                            base_path('themes/'.$store->theme_id.'/views')
                                        ]);
                                    }
                                }
                            }
                        }
                    }
                }
    
                if ($domain) {
                    $enable_domain = DB::table('settings')->where('name','enable_domain')->where('value','on')->where('store_id',$domain->store_id)->first();
                    if( $enable_domain) {
                        $admin = DB::table('users')->find($enable_domain->created_by);
                        if ($enable_domain->value == 'on' &&  $enable_domain->store_id == $admin->current_store){
                            $store = DB::table('stores')->find($admin->current_store);
                            
                            if ($store) {
                                \Config::set('view.paths',[resource_path('views'), base_path('themes/'.$store->theme_id.'/views')]);
                            }
                        } else {
                            if (request()->segments()) {
                                $slug =request()->segments()[0];                    
                                if ($slug != 'admin' && $slug != 'logout' && $slug != 'install' && $slug != 'api') {
                                    $store = DB::table('stores')->where('slug',$slug)->first();                                    
                                    if ($store) {
                                        \Config::set('view.paths',[
                                            resource_path('views'),
                                            base_path('themes/'.$store->theme_id.'/views')
                                        ]);
                                    }
                                }
                            } else {
                                if (isset($admin)) {
                                    $store = DB::table('stores')->where('id', $admin->current_store)->first();
                                    
                                    if($store)
                                    {
                                        \Config::set('view.paths',[
                                            resource_path('views'),
                                            base_path('themes/'.$store->theme_id.'/views')
                                        ]);
                                    }
                                }
                               
                            }
                        }
                    }
                }
            } else {
                if (request()->segments()) {
                    $slug =request()->segments()[0];        
                    if ($slug != 'admin' && $slug != 'logout' && $slug != 'install' && $slug != 'api') {
                        $store = DB::table('stores')->where('slug',$slug)->first();                        
                        if ($store) {
                            \Config::set('view.paths',[
                                resource_path('views'),
                                base_path('themes/'.$store->theme_id.'/views')
                            ]);
                        }
                    }
                } else {
                    if (isset($admin)) {
                        $store = DB::table('stores')->where('id', $admin->current_store)->first();                        
                        if ($store) {
                            \Config::set('view.paths',[
                                resource_path('views'),
                                base_path('themes/'.$store->theme_id.'/views')
                            ]);
                        }
                    }
                }
            }
            } catch (\Exception $e) {
                if (request()->segments()) {
                    $slug =request()->segments()[0];                    
                    if ($slug != 'admin' && $slug != 'logout' && $slug != 'install' && $slug != 'api') {
                        $store = DB::table('stores')->where('slug',$slug)->first();                        
                        if ($store) {
                            \Config::set('view.paths',[
                                resource_path('views'),
                                base_path('themes/'.$store->theme_id.'/views')
                            ]);
                        }
                    }
                }
            }
        }
    }
}