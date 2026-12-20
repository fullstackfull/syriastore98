<?php
use App\Models\Themes\{ThemeSection, ThemeBestProductSection, ThemeArticelBlogSection, ThemeArticelBlogSectionDraft, ThemeTopProductSection, ThemeTopProductSectionDraft, ThemeModernProductSection, ThemeModernProductSectionDraft, ThemeBestProductSectionDraft, ThemeBestProductSecondSection, ThemeBestProductSecondSectionDraft, ThemeBestSellingSection, ThemeBestSellingSectionDraft, ThemeLogoSliderSection, ThemeLogoSliderSectionDraft, ThemeBestsellerSliderSection, ThemeBestsellerSliderSectionDraft, ThemeBestsellerSection, ThemeBestsellerSectionDraft, ThemeHeaderSection, ThemeSliderSection, ThemeCategorySection, ThemeReviewSection, ThemeSectionDraft, ThemeHeaderSectionDraft, ThemeSliderSectionDraft, ThemeCategorySectionDraft, ThemeReviewSectionDraft, ThemeSectionMap, ThemeBlogSection, ThemeBlogSectionDraft, ThemeDiscountSection, ThemeDiscountSectionDraft, ThemeProductCategorySection, ThemeProductCategorySectionDraft, ThemeFooterSection, ThemeFooterSectionDraft, ThemeProductSection, ThemeProductSectionDraft, ThemeSubscribeSection, ThemeSubscribeSectionDraft, ThemeVariantBackgroundSection, ThemeVariantBackgroundSectionDraft, ThemeProductBannerSliderSection, ThemeProductBannerSliderSectionDraft, ThemeNewestCateorySectionDraft, ThemeNewestCateorySection, ThemeServiceSection, ThemeServiceSectionDraft, ThemeVideoSection, ThemeVideoSectionDraft, ThemeNewestProductSection, ThemeNewestProductSectionDraft};
use App\Models\ProductAttributeOption;
use App\Models\Product;
use App\Models\Testimonial;
use App\Models\Page;
use App\Models\Category;
use App\Models\Setting;
use App\Models\User;
use App\Models\TaxOption;
use App\Models\Store;
use Illuminate\Support\Facades\Artisan;
use App\Models\Role;
use App\Models\Permission;
use App\Models\Utility;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use App\Models\{Currency, PixelFields};
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Addon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Hashids\Hashids;
use App\Facades\ModuleFacade as Module;
use App\Models\userActiveModule;
use Illuminate\Support\Facades\Session;
use App\Models\AddOnManager;
use App\Models\AppSetting;
use App\Models\Plan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Workdo\SidebarCustomization\app\Models\SideMenuOption;
use Workdo\SidebarCustomization\app\Models\SideMenuOrder;
use Yajra\DataTables\Html\Column;
use App\Models\ThemeCustomize;
use Illuminate\Support\Str;
use App\Models\Blog;

if (!function_exists('module_path')) {
    function module_path($name, $path = '')
    {
        return base_path('packages/Workdo/' . $name . '/' . $path);
    }
}

if (!function_exists('getMenu')) {
    function getMenu()
    {
        $user = auth()->user();
        $role = $user->type ?? null;
        $menu = new \App\Classes\Menu($user);
        if ($role && $role == 'super admin') {
            event(new \App\Events\SuperAdminMenuEvent($menu));
        } else {
            event(new \App\Events\CompanyMenuEvent($menu));
        }
        return generateMenu($menu->menu, null);
    }
}

if (!function_exists('menuTree')) {
    /**
     * The merchant / Super Admin navigation as DATA, for a view to render.
     *
     * This is the seam `docs/design-system/ADMIN-LAYOUT-ARCHITECTURE.md` §0
     * asks for, and it is the thing that was blocking every navigation item in
     * Phase 02: the sidebar was a hand-concatenated HTML string built in this
     * file, so no Blade view and no stylesheet could reach it. Only the
     * rendering moves. Nothing about WHO SEES WHAT changes.
     *
     * THE TWO GATES ARE NOT HERE, AND MUST NOT MOVE HERE. `App\Classes\Menu::add()`
     * filters on module entitlement (`ActivatedModule()`) AND Laratrust
     * `isAbleTo($item['permission'])` before an item ever reaches `$menuItems`.
     * That is a security property, not a convenience: an item that bypasses
     * `Menu::add()` bypasses both gates. This function receives what survived
     * them and re-shapes it; it decides nothing.
     *
     * Ordering, the `mobilescreensetting` exclusion and the `#!` fallback href
     * are reproduced exactly from the string builder this replaces.
     *
     * @param  array      $menuItems  the flat registry, post-gates
     * @param  mixed      $parent     parent `name`, or null for the top level
     * @return array<int, array{name:string,title:string,icon:?string,href:string,isTop:bool,children:array}>
     */
    function menuTree($menuItems, $parent = null)
    {
        $filteredItems = array_filter($menuItems, function ($item) use ($parent) {
            return $item['parent'] == $parent;
        });
        usort($filteredItems, function ($a, $b) {
            return $a['order'] - $b['order'];
        });

        $nodes = [];
        foreach ($filteredItems as $item) {
            if ($item['name'] == 'mobilescreensetting' && config('platform.is_mobile') != 'yes') {
                continue;
            }

            $nodes[] = [
                'name'     => $item['name'],
                'title'    => __($item['title']),
                'icon'     => $item['icon'] ?? null,
                // route() is called here exactly where the string builder
                // called it, so a missing route still throws in the same place
                // rather than failing later inside a view.
                'href'     => !empty($item['route']) ? route($item['route']) : '#!',
                'isTop'    => $item['parent'] == null,
                'children' => hasChildren($menuItems, $item['name'])
                    ? menuTree($menuItems, $item['name'])
                    : [],
            ];
        }

        return $nodes;
    }
}

if (!function_exists('generateMenu')) {
    /**
     * Unchanged signature, unchanged callers, unchanged DOM contract.
     *
     * `partision/sidebar.blade.php` still does `{!! getMenu() !!}`, and
     * getSideMenu() still falls back to this, so every call site is untouched.
     * What changed is that the markup now lives in a Blade partial a designer
     * can read, instead of in string concatenation in a helper.
     *
     * The emitted DOM stays SELECTOR-COMPATIBLE and that is load-bearing: the
     * inline sidebar search at layouts/app.blade.php:421-461 selects
     * `.dash-navbar > .dash-item` with a DIRECT-CHILD combinator, so wrapping
     * an item in any new element breaks search with no error at all. The
     * classes `dash-item`, `dash-hasmenu`, `dash-link`, `dash-mtext` and
     * `dash-submenu` are therefore fixed, as is the nesting depth.
     *
     * Parity is asserted by tests/Support/Security/bin/verify-menu-render-parity.php,
     * which parses this renderer's output and the old string builder's output
     * into DOM trees and compares them element by element.
     */
    function generateMenu($menuItems, $parent = null)
    {
        $nodes = menuTree($menuItems, $parent);

        /* P2-01-11: zones. Three conditions, each for its own reason.
         *
         * 1. TOP LEVEL ONLY. A submenu is already a group; `$parent !== null`
         *    means we are rendering one, so it stays a flat <li> list or the
         *    nesting depth the sidebar search depends on changes.
         *
         * 2. MERCHANTS ONLY. config/merchant-navigation.php maps the 21
         *    top-level entries CompanyMenuListener registers. The platform
         *    operator's sidebar comes from SuperAdminMenuListener and shares
         *    almost none of those names -- only `plan` and `settings` -- and
         *    its landing entry is `dashboard`, not `admin_dashboard`. Zoning
         *    it with the merchant map drew "Administration" (order 60) FIRST
         *    and pushed the operator's own Dashboard, Users, Plan Request,
         *    Country and Currency under a heading called "More" (order 900).
         *    Not a leak, but wrong on every page the operator opens. A
         *    super-admin map can be added later; until one exists the operator
         *    keeps the flat list, which is what they have today.
         *
         * 3. config() DEFENSIVELY, because getSideMenu() can run where the
         *    config repository is not bound. A missing config means the flat
         *    list -- the pre-P2-01-11 behaviour, and the same thing the kill
         *    switch produces.
         */
        $ssUser = function_exists('auth') ? auth()->user() : null;
        $ssIsOperator = $ssUser && class_exists(\App\Policies\UserPolicy::class)
            && \App\Policies\UserPolicy::isOperator($ssUser);

        $zoned = $parent === null
            && ! $ssIsOperator
            && function_exists('config')
            && (bool) config('merchant-navigation.zones_enabled', false);

        if ($zoned) {
            return view('partision.menu-zones', ['zones' => menuZones($nodes)])->render();
        }

        return view('partision.menu-tree', ['nodes' => $nodes])->render();
    }
}

if (!function_exists('menuZones')) {
    /**
     * Group already-built top-level nodes into the zones of
     * config/merchant-navigation.php. P2-01-11.
     *
     * DELIBERATELY SEPARATE FROM menuTree(). menuTree() and
     * partision/menu-tree.blade.php are pinned by
     * tests/Support/Security/bin/verify-menu-render-parity.php, which proves the
     * Blade renderer emits the same DOM as the string builder it replaced.
     * Folding grouping into menuTree() would make that proof compare a tree
     * against a differently-shaped tree, and the guarantee would quietly become
     * worthless. So this is a pure function over menuTree()'s OUTPUT: it
     * reorders and labels, it never builds a node and never drops one.
     *
     * IT GRANTS NOTHING. Every node here already passed Menu::add()'s module
     * and permission gates. An item whose gate refused it is not in $nodes, so
     * no arrangement of this function can surface it.
     *
     * A ZONE WITH NO ITEMS IS NOT RETURNED. The gates run per item, so a
     * narrowly-scoped employee can leave a whole zone empty -- and a heading
     * over nothing reads as a loading failure. Same reasoning as the empty
     * <ul> the arrow fix removed in P2-01-10.
     *
     * @param  array $nodes  top-level nodes from menuTree($items, null)
     * @return array<int, array{key:string,title:?string,nodes:array}>
     */
    function menuZones(array $nodes)
    {
        $config    = function_exists('config') ? (array) config('merchant-navigation', []) : [];
        $zoneDefs  = $config['zones'] ?? [];
        $ungrouped = $config['ungrouped'] ?? [];

        // name => zone key, built once rather than scanned per node.
        $zoneOf = [];
        foreach ($zoneDefs as $key => $def) {
            foreach ($def['items'] ?? [] as $name) {
                $zoneOf[$name] = $key;
            }
        }

        $lead    = [];
        $buckets = [];
        foreach ($nodes as $node) {
            if (in_array($node['name'], $ungrouped, true)) {
                $lead[] = $node;
                continue;
            }
            // An unmapped name lands in 'other' rather than vanishing.
            $key = $zoneOf[$node['name']] ?? 'other';
            $buckets[$key][] = $node;
        }

        // Zones in their declared order; an undeclared key sorts last.
        uksort($buckets, function ($a, $b) use ($zoneDefs) {
            $oa = $zoneDefs[$a]['order'] ?? PHP_INT_MAX;
            $ob = $zoneDefs[$b]['order'] ?? PHP_INT_MAX;
            return $oa === $ob ? strcmp($a, $b) : $oa - $ob;
        });

        $out = [];
        if ($lead) {
            // No title: the dashboard is where the merchant lands, not a
            // category of work. The partial renders no heading for a null.
            $out[] = ['key' => 'lead', 'title' => null, 'nodes' => $lead];
        }
        foreach ($buckets as $key => $bucket) {
            if (!$bucket) {
                continue;
            }
            $title = $zoneDefs[$key]['title'] ?? null;
            $out[] = [
                'key'   => $key,
                'title' => $title === null ? null : __($title),
                'nodes' => $bucket,
            ];
        }

        return $out;
    }
}

if (!function_exists('hasChildren')) {
    function hasChildren($menuItems, $name)
    {
        foreach ($menuItems as $item) {
            if ($item['parent'] === $name) {
                return true;
            }
        }
        return false;
    }
}


if (!function_exists('SetNumberFormat')) {
    function SetNumberFormat($number = 0)
    {
        $settings = getAdminAllSetting();
        $currency = \App\Support\Money\CurrencySymbol::clean($settings['defult_currancy_symbol'] ?? ($settings['CURRENCY'] ?? '$')); // P1-SEC-80 round 4: a stored symbol is printed raw in lists and at the till
        $number_output = number_format($number, 2);
        return $currency . str_replace(',', '', $number_output);
    }
}

if (!function_exists('SetNumber')) {
    function SetNumber($number = 0)
    {
        if (is_string($number)) {
            preg_match('/\d+/', $number, $matches);
            $number = (float) $matches[0];
        }
        $number_output = number_format($number, 2);
        return str_replace(',', '', $number_output);
    }
}

if (!function_exists('paid_download_url')) {
    /**
     * F217 / D-29.6 — the entitlement-checked URL for a paid downloadable.
     *
     * **WHY THIS EXISTS, and it is a gap in my own F217 work rather than a new idea.** An
     * independent audit found that F217 fixed THE MAIL and not THE PAGE. `downloadable_prodcut()`
     * now mails a grant-protected route, but eight first-party storefront blade sites still
     * rendered `href="{{ get_file($x->downloadable_product) }}"` on the buyer's own order and
     * refund pages — and `get_file()`'s local limb is `url($path)`, the raw public URL. So the UI
     * was handing out the unprotected link beside the protected one, and those anchors are not
     * decoration: they are the element the download button's JS activates.
     *
     * Worse, the URL does not even have to be clicked to leak. It is in the page's HTML, so view
     * source, a browser extension, a shared screenshot of devtools, or anything that scrapes the
     * page gets a link that needs no order, no session and no entitlement — because
     * `public/uploads` is a symlink to `../uploads` and `public/.htaccess` only routes to
     * `index.php` when the requested file does NOT exist, so an existing file is served by the web
     * server with PHP never running.
     *
     * **WHAT IT RETURNS.** The `paid.download` route carrying a `DownloadGrant` — an opaque
     * server-held record bound to order + store + customer + the resolved path, with a TTL. Not a
     * signed URL: `APP_KEY` is in git history and unrotated, so `URL::temporarySignedRoute` would
     * be forgeable.
     *
     * **REMOTE STORAGE KEEPS `get_file()`,** the same branch the mail takes, and for the same
     * measured reason: on wasabi or s3 the file was never in this application's document root, and
     * `PaidDownloadController` serves local files only — `response()->download()` cannot serve an
     * object in a bucket, so routing a remote-storage merchant through it would 404 every paid
     * download they have ever sold. The residual there (an unexpiring bucket URL is still a
     * guessable link) is recorded, not closed: closing it needs a signed temporary URL that cannot
     * be verified without bucket credentials.
     *
     * @param  mixed   $order  an Order model, or the array `Order::order_detail()` returns
     * @param  ?string $path   the stored `downloadable_product` path
     * @return ?string         null when there is nothing to protect OR the viewer is not the
     *                         signed-in buyer -- so a caller skips the link rather than
     *                         rendering an unprotected one. See the predicate below.
     */
    function paid_download_url($order, $path)
    {
        $path = is_string($path) ? trim($path) : '';

        if ($path === '' || empty($order)) {
            return null;
        }

        $orderId = is_array($order) ? ($order['id'] ?? null) : ($order->id ?? null);

        if (empty($orderId)) {
            return null;
        }

        /*
         * Remote storage: unchanged behaviour. See the docblock -- this is not a fallback for
         * convenience, it is the only thing that works for a bucket-backed installation.
         */
        if (! \App\Services\DownloadGrant::servesFromLocalDocumentRoot()) {
            return get_file($path);
        }

        try {
            $store = \App\Models\Store::withoutGlobalScopes()->find(
                is_array($order) ? ($order['store_id'] ?? null) : ($order->store_id ?? null)
            );

            if (! $store) {
                return null;
            }

            $orderModel = is_array($order)
                ? \App\Models\Order::withoutGlobalScopes()->find($orderId)
                : $order;

            if (! $orderModel) {
                return null;
            }

            /*
             * ===============================================================================
             * THE SIGNED-IN BUYER ONLY, READ FROM THE ORDER ROW AND NOT FROM THE VIEW ARRAY.
             * ===============================================================================
             *
             * THIS READ WAS `$order['customer_id']` AND THAT MADE THE FUNCTION RETURN NULL FOR
             * EVERY BUYER. `Order::order_detail()` hand-builds its array key by key — `id`,
             * `store_id`, `is_guest`, `order_id` and forty others — and **never sets
             * `customer_id`**. So the comparison was `(int) 7 !== (int) null`, which is true, and
             * all eight call sites rendered no link at all. I had removed the unsafe public URL and
             * replaced it with nothing: a functional regression for the one person entitled to the
             * file. Found by an independent review of my own change.
             *
             * The row is the authoritative source and it is already loaded here, so the comparison
             * belongs after the load rather than before it. This is also the codebase's own rule --
             * derive from the authenticated principal and the persisted row, never from data the
             * caller handed in.
             *
             * WHY THE PREDICATE EXISTS AT ALL. Issuing a grant is handing over a capability, so it
             * must not be minted on a page whose access control does not establish who is looking.
             * One of the four pages it is called from is `OrderController::orderDetails` (route
             * `{storeSlug?}/order/{id}`), which is reachable without a customer session and
             * authorises with `decrypt()` plus a STORE predicate — and CLAUDE.md records that the
             * encoding is not a control, because `APP_KEY` is in git history and unrotated.
             *
             * WHAT A GUEST GETS INSTEAD: no link, and the download BUTTON beside it is untouched.
             * It posts to `AccountProfileController::downloadable_prodcut()`, which resolves the
             * order through `ownedOrder()`'s `customer_id` predicate and MAILS the grant to the
             * address on the order — a stronger proof of entitlement than a page anyone can open.
             *
             * SEC-INTAKE #188 CORRECTION. That button is not reachable for an ORDINARY guest
             * either, so "what a guest gets instead" overstates it. `ownedOrder()` requires a
             * signed-in customer whose id matches, so a `customer_id = 0` order has no path to a
             * grant at all -- which
             * `PaidDownloadLinkInPagesTest::test_the_guest_limb_of_the_controller_is_now_recorded_as_unreachable`
             * already measures. The button's behaviour for other order shapes is tracked in the
             * intake record rather than here.
             */
            $signedInCustomerId = auth('customers')->id();

            /*
             * SEC-INTAKE #188: `is_guest`, not just `customer_id`. An adopted guest order carries
             * a real customer id with `is_guest = 1` (`app/Services/PaymentService.php:3019-3033`),
             * so the matched customer passed the id test and had a capability MINTED for them --
             * `DownloadGrant::issue()` below is a cache WRITE, not a read.
             */
            if (empty($signedInCustomerId)
                || (int) $signedInCustomerId !== (int) ($orderModel->customer_id ?? 0)
                || (int) ($orderModel->is_guest ?? 0) !== 0) {
                return null;
            }

            return route('paid.download', [
                'storeSlug' => $store->slug,
                'order' => $orderId,
                \App\Services\DownloadGrant::FIELD => \App\Services\DownloadGrant::issue(
                    $orderModel,
                    $path,
                    $orderModel->customer_id
                ),
            ]);
        } catch (\Throwable $theGrantCouldNotBeIssued) {
            /*
             * Fail to NO LINK rather than to the public URL. A missing download button is a support
             * ticket; a public URL to paid goods is the defect this function exists to remove.
             */
            \Illuminate\Support\Facades\Log::warning('paid download url not issued', [
                'order_id' => $orderId,
                'reason' => $theGrantCouldNotBeIssued->getMessage(),
            ]);

            return null;
        }
    }
}

if (!function_exists('get_file')) {
    function get_file($path)
    {
        $admin = User::where('type', 'super admin')->first();

        // NULL GUARD -- NEW-get-file-500-on-missing-super-admin.
        //
        // This read was `$admin->current_store` with no guard, so `get_file()` raised
        // "Attempt to read property \"current_store\" on null" and turned every page that
        // calls it into a 500 on any database that has no `type = 'super admin'` row. That is
        // not a test artefact: `users.type` is a plain string column, so a deployment whose
        // super admin was renamed, soft-deleted or never seeded hits it, and `get_file()` is
        // called from the shared layout partials, so the whole panel goes down at once.
        // Measured: 7 of the 13 Feature failures on p1b/integration @ 17cb2f91 were this one
        // line (AuthenticationTest, EmailVerificationTest, PasswordConfirmationTest,
        // PasswordResetTest x2, RegistrationTest, ProfileTest).
        //
        // An absent super admin means no remote-storage settings can be resolved, and the
        // correct fallback for that is local storage -- which is exactly what the `else` limb
        // below already does for an empty `$settings`. So the guard yields `[]` rather than
        // inventing a store id. When a super admin DOES exist the behaviour is byte-identical.
        $settings = $admin
            ? Setting::where('store_id', $admin->current_store)->pluck('value', 'name')->toArray()
            : [];

        if (empty($path)) {
            return $path;
        }

        try {
            // UNDEFINED-KEY GUARD -- NEW-get-file-blanks-every-url-without-storage-setting, the third
            // sibling of the two null guards above and MEASURED, not inferred
            // (tests/Feature/Security/StoredFileUrlResolutionTest.php).
            //
            // This read was `$settings['storage_setting']`, unguarded, behind nothing but
            // `count($settings) > 0`. Those are different questions: `$settings` is EVERY settings row of
            // the super admin's current store, so one row of any name satisfies the count while
            // `storage_setting` is absent. PHP 8 raises "Undefined array key", Laravel's error handler
            // promotes a warning to ErrorException, and this function's own `catch (\Throwable)` swallows
            // it and returns ''. So `get_file()` answers an EMPTY STRING for every path -- every logo,
            // avatar, product image and invoice mark in the panel at once -- instead of the local URL the
            // `else` limb below is there to produce. `storage_setting` is not NOT NULL anywhere and the
            // settings screen writes it only when storage is configured, so a store that never visited
            // that screen is in exactly this state.
            //
            // Byte-identical whenever the key exists; the fallback is local storage, which is what an
            // unset `storage_setting` means.
            $storageSetting = (string) ($settings['storage_setting'] ?? '');

            if ($storageSetting === 'wasabi') {
                config(
                    [
                        'filesystems.disks.wasabi.key' => $settings['wasabi_key'],
                        'filesystems.disks.wasabi.secret' => $settings['wasabi_secret'],
                        'filesystems.disks.wasabi.region' => $settings['wasabi_region'],
                        'filesystems.disks.wasabi.bucket' => $settings['wasabi_bucket'],
                        // 'filesystems.disks.wasabi.endpoint' => 'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com'
                    ]
                );

                $bucket = $settings['wasabi_bucket'];
                $region = $settings['wasabi_region'];
                $endpoint =  'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com';

                // Construct the correct URL manually
                return "{$endpoint}/{$bucket}/{$path}";
                // return \Storage::disk($settings['storage_setting'])->url($path);
            } elseif ($storageSetting === 's3') {
                config(
                    [
                        'filesystems.disks.s3.key' => $settings['s3_key'],
                        'filesystems.disks.s3.secret' => $settings['s3_secret'],
                        'filesystems.disks.s3.region' => $settings['s3_region'],
                        'filesystems.disks.s3.bucket' => $settings['s3_bucket'],
                        'filesystems.disks.s3.use_path_style_endpoint' => false,
                    ]
                );
                return \Storage::disk($settings['storage_setting'])->url($path);
            } else {
                $path = url($path);
                return $path;
            }
        } catch (\Throwable $th) {
            return '';
        }
    }
}

if (!function_exists('getEnableSetting')) {
    function getEnableSetting($remote)
    {
        // P1-SEC-29: only a row whose own store has the matching flag on counts (App\Services\HostClaims).
        $subdomain = \App\Services\HostClaims::row('subdomain', $remote);
        $domain = \App\Services\HostClaims::row('domains', $remote);

        return $subdomain ? $subdomain : $domain;
    }
}

if (!function_exists('isEnabled')) {
    function isEnabled($enableSetting)
    {
        $admin = User::find($enableSetting->created_by);

        // NULL GUARD -- NEW-is-enabled-500-on-orphaned-setting, the sibling of the defect in
        // get_file() above and found while fixing it. `User::find()` returns null for a
        // setting whose creator was deleted, and the `$admin->current_store` read then 500s
        // the domain/subdomain resolution for every request on that host.
        //
        // FAILS CLOSED on purpose: a custom domain whose owning user no longer exists cannot
        // be confirmed enabled, so the answer is "not enabled" rather than an exception. The
        // return value is unchanged in every case where `$admin` is non-null.
        if (! $admin) {
            return false;
        }

        return $enableSetting->value == 'on' && $enableSetting->store_id == $admin->current_store;
    }
}

if (!function_exists('getStoreIdFromUser')) {
    function getStoreIdFromUser($userId)
    {
        $user = User::find($userId);

        return $user ? $user->current_store : 1;
    }
}

if (!function_exists('getStoreIdFromSlugOrUser')) {
    function getStoreIdFromSlugOrUser($slug, $userId)
    {
        if ($slug) {
            return Store::where('slug', $slug)->value('id');
        }

        $userId = $userId ?? auth()->user()->id ?? 1;
        $user = User::find($userId);

        if (!$user) {
            return 1;
        }

        if ($user->type != 'admin' && $user->type != 'super admin') {
            $user = User::find($user->created_by);
        }

        return $user->current_store ?? Store::where('created_by', $user->id)->value('id') ?? 1;
    }
}

// setConfigEmail ( SMTP )
if (!function_exists('SetConfigEmail')) {
    function SetConfigEmail($request)
    {
        try {
            config(
                [
                    'mail.driver' => $request->mail_driver,
                    'mail.host' => $request->mail_host,
                    'mail.port' => $request->mail_port,
                    'mail.encryption' => $request->mail_encryption,
                    'mail.username' => $request->mail_username,
                    'mail.password' => $request->mail_password,
                    'mail.from.address' => $request->mail_from_address,
                    'mail.from.name' => $request->mail_from_name,
                ]
            );
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}

if (!function_exists('upload_theme_image')) {
    /**
     * Store one uploaded IMAGE and report where it went: under `uploads/<store id>/` when a store is named or the caller is a
     * panel user with a current store, and loose in `uploads/` when neither is true (a panel account with no store of its own --
     * the store-less place `StoredUpload`'s tenant rule cannot judge; unchanged, and recorded in P01-SECURITY-WORK-QUEUE).
     *
     * P1-SEC-72. This used to store whatever it was handed, under the extension the CLIENT named, below the application root --
     * and its first caller is reachable by anyone who registers on a storefront. What may be stored, and under which extension,
     * is now decided by App\Services\ThemeImageUpload for all seven call sites (two are vendored and cannot be edited, which is
     * why the rule is here and not at the callers). Read that class before changing anything below.
     *
     * THE ORDER IS THE SECOND HALF OF THE FIX: decide -> store -> charge.
     *   - It used to charge the plan's storage FIRST, so a refused file would still have been billed -- and for the avatar the
     *     bill goes to the merchant, on a stranger's request.
     *   - It then reported success whatever `putFileAs()` answered (the `theme` disk does not throw), so a failed write handed the
     *     caller `image_path => false`. A write that fails now charges nothing and reports failure.
     *
     * THE STORED NAME IS THE SERVER'S: a sanitised `$key`, the date, the time, twelve random hex characters and the extension
     * ThemeImageUpload derived from the file's BYTES. The random part replaces `rand(0, 100)`, with which two uploads in the same
     * second landed on the same name once in 101 and the second silently replaced the first.
     *
     * A FOLDER THIS CREATES IS MADE READABLE. The `theme` disk declares no visibility, so the framework creates a missing
     * directory 0700 -- and since an avatar now goes to its store's folder, a customer's upload can be the first file a store
     * ever has. On a host where the web server reads static files as another user that folder could not be served from until
     * the platform's other uploader next forced it to 0777 (measured by the review: 0700). A folder created here is set to
     * 0755; an existing folder's mode is never touched.
     *
     * @param  mixed  $theme_image  whatever the request carried: only a valid uploaded image is stored
     * @param  int|string  $key  a caller-chosen prefix for the stored name
     * @param  int  $user_id  whose plan storage is charged. 0 charges NOBODY, and six of the seven callers pass nothing: the
     *                        `??` below never reaches its right-hand side, because 0 is not null. Recorded, not changed here --
     *                        what a merchant's plan is charged for is the owner's (P01-SECURITY-WORK-QUEUE, storage counters)
     * @param  int|null  $store_id  the folder to store under when the caller is not a panel user: `getCurrentStore()` reads the
     *                              panel's guard and answers nothing for a storefront customer, whose avatar therefore used to
     *                              land loose in `uploads/`, beside every other store's
     * @param  bool  $for_customer  true for a storefront customer's upload: raster images only, and a fixed size ceiling
     * @return array{status: bool, image_url: string, image_path: string, message: string, reason: string}  `reason` says why
     *         nothing was stored -- `empty`, `invalid` (not an accepted image), `write` (the disk refused) or `plan` (the plan's
     *         storage is full) -- so that a caller can choose what to tell whom; it is '' on success
     */
    function upload_theme_image($theme_image, $key = 0, $user_id = 0, $store_id = null, $for_customer = false)
    {
        $return['status'] = false;
        $return['image_url'] = '';
        $return['image_path'] = '';
        $return['message'] = __('Something went wrong.');
        $return['reason'] = 'empty';

        if (empty($theme_image)) {
            return $return;
        }

        $folder = (int) $store_id > 0 ? (int) $store_id : getCurrentStore();
        $refusal = \App\Services\ThemeImageUpload::refusal($theme_image, (bool) $for_customer);
        $extension = $refusal === null ? \App\Services\ThemeImageUpload::storedExtension($theme_image, (bool) $for_customer) : null;

        if ($refusal !== null || $extension === null) {
            // Written for whoever asks, afterwards, whether anybody tried: what was refused, never the file's name or its bytes.
            \Illuminate\Support\Facades\Log::warning('an image upload was refused', \App\Services\ThemeImageUpload::describe($theme_image) + [
                'customer_upload' => (bool) $for_customer,
                'store' => is_numeric($folder) ? (int) $folder : null,
            ]);
            $return['message'] = $refusal ?? $return['message'];
            $return['reason'] = 'invalid';

            return $return;
        }

        $dir = rtrim('uploads/' . $folder, '/');
        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $key) . date('Ymd') . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
        $disk = Storage::disk('theme');

        if (! $disk->exists($dir)) {
            $disk->makeDirectory($dir);
            @chmod($disk->path($dir), 0755);
        }

        $save = $disk->putFileAs($dir, $theme_image, $name);

        if (! is_string($save) || $save === '') {
            $return['reason'] = 'write';

            return $return;
        }

        try {
            $result = Utility::updateStorageLimit($user_id ?? \Auth::user()->creatorId(), $theme_image->getSize());
        } catch (\Throwable $e) {
            // The file is on disk and nobody was charged for it: without this it would stay there, named by no row.
            $disk->delete($save);

            throw $e;
        }

        if ($result != 1) {
            // Over the plan's storage: the file just written is this request's own, so removing it is not a tenancy question.
            $disk->delete($save);
            $return['message'] = __('Plan storage limit is over so please upgrade the plan.');
            $return['reason'] = 'plan';

            return $return;
        }

        $return['status'] = true;
        $return['image_url'] = url('uploads/' . $save);
        $return['image_path'] = $save;
        $return['message'] = __('Image upload succcessfully.');
        $return['reason'] = '';

        return $return;
    }
}

if (!function_exists('getSuperAdminAllSetting')) {
    function getSuperAdminAllSetting()
    {
        // Laravel cache
        // return Cache::rememberForever('admin_settings',function () {
        $super_admin = Cache::remember('super_admin_details', 3600, function () {
            return User::where('type', 'super admin')->first();
        });

        $settings = [];
        if ($super_admin) {
            $settings =  Setting::where('created_by', $super_admin->id)->where('store_id', $super_admin->current_store)->pluck('value', 'name')->toArray();
        }
        return $settings;
        // });
    }
}

if (!function_exists('withoutPageExposedCredentials')) {
    /**
     * A settings bag without the one key that a vendored view prints into a public page.  P1-SEC-22 (c).
     *
     * TRACED, which is what that criterion asked for, and the answer is NOT "public, no change".
     *
     *   WHAT THE VALUE IS. `Workdo\Marketing`'s business-card screen has a "page password" field
     *   (store/index.blade.php:2014) whose write VALIDATES IT WITH `Rules\Password::defaults()`
     *   (`Workdo\Marketing\...\Http\Controllers\StoreController::domainsetting()`, the VENDORED one under
     *   `packages/workdo/Marketing/src/app/` -- this read `StoreController.php:1726-1735`, a bare filename
     *   and a line range, until 2026-12-13, and `app/`'s OWN `StoreController` holds no
     *   `Password::defaults` at all, so a reader checking the claim in the obvious file found nothing and
     *   would have concluded the claim was false) and stores it in `settings` under the name `password`. So it is a
     *   real, strength-checked password that a merchant chose -- and therefore one they may well reuse.
     *
     *   WHERE IT WENT. Two vendored views print it into a JavaScript variable:
     *   layouts/theme_script.blade.php:108 (`Appoinment::Marketing("password")`, which is
     *   `getAdminAllSetting()[$var]`) and card/theme2/index.blade.php:1374 (`$company_setting["password"]`,
     *   from that same vendored `StoreController::index()`). The browser then compares the typed value to that variable
     *   (theme_script.blade.php:127), so the "protection" was always readable in View Source.
     *
     *   WHO COULD SEE IT. `GET /cards/{slug}` is declared in a `Route::middleware(['web'])` group with NO
     *   `auth` and NO `PlanModuleCheck` (Marketing/src/routes/web.php:62-66) -- anonymous. And the print is
     *   inside `@if (!Auth::check())`, so it was shown to ANONYMOUS VISITORS ONLY and never to the merchant
     *   looking at their own card, which is why it went unnoticed.
     *
     * WHY THE FIX IS HERE AND IS THIS NARROW. The views are vendored and cannot be edited; this helper is
     * the host-side chokepoint both read sites pass through. The key is dropped BY EXACT NAME rather than by
     * the project's credential-name predicate, because `getAdminAllSetting()` is how `PaymentService` reads
     * gateway credentials at thirty call sites and guest checkout is anonymous -- a predicate here would
     * empty those and break the storefront, which this phase is told not to do. Measured: the only consumers
     * of a SETTINGS key named `password` are the six Marketing view lines above.
     *
     * WHAT CHANGES FOR A MERCHANT, disclosed: the card's password modal now compares against an empty
     * string, so an empty input passes it. No real protection is lost -- the value was in the page source,
     * so the modal was bypassable by anyone who looked -- but the modal is now bypassable without looking.
     * Whether that feature should exist at all, or be checked server-side, is a question about a vendored
     * module's behaviour and belongs with the owner. The merchant's own settings FORM renders an empty field
     * behind its `****` placeholder, and saving without retyping PRESERVES the stored value, because the
     * writer is guarded on `if ($request->password && $request->is_password_enabled)`.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    function withoutPageExposedCredentials(array $settings): array
    {
        unset($settings['password']);

        return $settings;
    }
}

if (!function_exists('getAdminAllSetting')) {
    function getAdminAllSetting($user_id = null, $store_id = null)
    {
        if (!empty($user_id)) {
            $user = Cache::remember("user_{$user_id}", 3600, function () use ($user_id) {
                return User::find($user_id);
            });
        } else {
            $user =  auth()->user();
        }
        // Check if the user is not 'company' or 'super admin' and find the creator
        if (isset($user->type) && !in_array($user->type, ['admin', 'super admin'])) {
            // P1-SEC-67c. "The merchant who employs this staff member" is only that when `created_by` names a MERCHANT. For a principal whose `created_by` is
            // the platform operator -- a merchant who demoted their own `type`, or staff the operator created -- it is the OPERATOR, and the Settings tabs
            // that call this helper printed the platform's own mail, storage and gateway fields (executed in OperatorRootedSettingsTest). Fail CLOSED with
            // no settings, and NOT with "no user": a missing user falls through below to the guest branches, the last of which serves the lowest-id
            // merchant's settings (P1-SEC-18 F4) -- a worse leak than the one being closed. Staff of a real merchant resolve exactly as before.
            //
            // ONLY FOR A `User`. A `Customer` on the default guard (a test's `actingAs($customer, 'customers')`, or any `Auth::shouldUse('customers')`) also reaches this
            // branch, and its `created_by` is the owner of ITS store -- the operator, for a customer of the platform's own storefront -- so "the creator" is the intended
            // answer there and the merchant-root rule is a rule about admin-panel principals. (The first draft passed any principal to `merchantTenantRoot(?User)`:
            // a TypeError for a Customer, caught by the full Feature run in PaidDownloadLinkInPagesTest, not by the targeted tests.)
            //
            // ONE READ, as before: "the employer" is loaded once, and the merchant rule (`UserPolicy::isMerchantRow()`, the same definition `merchantTenantRoot()` uses)
            // is asked of the row in hand. Asking `merchantTenantRoot($user)` and then `User::find($root)` read the employer twice on a path that runs per priced cell.
            if ($user instanceof User) {
                $creator = User::find($user->created_by);

                if (! \App\Policies\UserPolicy::isMerchantRow($creator)) {
                    return [];
                }

                $user = $creator;
            } else {
                $user = User::find($user->created_by);
            }
        }
        // P1-SEC-18 F4: with no user and no store named, the last branch below serves the LOWEST-ID MERCHANT ON THE PLATFORM
        // to whoever asked. A shopper's request is addressed to a store -- use it; null keeps the old behaviour.
        if (empty($user) && empty($store_id)) {
            $store_id = getRouteStoreId();
        }
        if (!empty($user)) {
            $store_id = $store_id ?? $user->current_store;
            $store = Store::find($store_id);
            $settings = [];
            $settings = Setting::where('created_by', $user->id)->where('store_id', $store_id)->pluck('value', 'name')->toArray();

            return withoutPageExposedCredentials($settings);
        } elseif (!empty($store_id)) {
            $settings = [];
            $settings = Setting::where('store_id', $store_id)->pluck('value', 'name')->toArray();
            return withoutPageExposedCredentials($settings);
        } else {
            $settings = [];
            $user = User::where('type', 'admin')->first();
            $settings = Setting::where('created_by', $user->id)->pluck('value', 'name')->toArray();
            return withoutPageExposedCredentials($settings);
        }
        return [];
    }
}

if (!function_exists('getCurrentStore')) {
    function getCurrentStore($user_id = null)
    {
        // Get the user
        if (!empty($user_id)) {
            $user = User::find($user_id);
        } else {
            $user = auth()->user();
        }

        if ($user) {
            // Check if user has a current store
            $storeId = $user->current_store;
            if (!empty($storeId)) {
                return $storeId;
            } else {
                // Handle super admin case
                if ($user->type == 'super admin') {
                    return 1; // Default store for super admin
                } else {
                    $store = Store::where('created_by', $user->id)->first();
                    return $store ? $store->id : null;
                }
            }
        }
    }
}

if (!function_exists('APP_THEME')) {
    function APP_THEME($user_id = null)
    {
        // Get the user
        if (!empty($user_id)) {
            $user = Cache::remember("user_{$user_id}", 3600, function () use ($user_id) {
                return User::find($user_id);
            });
        } else {
            $user = auth()->user();
        }

        if ($user) {
            // Check if user has a current store
            $storeId = $user->current_store;

            if (!empty($storeId)) {
                // Cache the store's theme ID to reduce calls
                $store = Store::find($storeId);

                if (!$store) {
                    /*
                     * THE OPERATOR IS NOT SIGNED OUT FOR A SELECTION THAT NO LONGER EXISTS.
                     *
                     * This helper runs from the LAYOUT, so the sign-out below happened in the
                     * middle of rendering every page. For a merchant that is the designed answer
                     * to losing their store. For the platform operator it was a trap with no exit:
                     * `StoreController::destroy()` re-points only the DELETING user's
                     * `current_store`, so when a merchant deleted a store the operator happened to
                     * have selected, the operator's selection dangled -- and from then on each
                     * sign-in rendered one page and signed them out again while drawing it. The
                     * session ended while the page was being drawn.
                     * Measured 2026-11-22: `OperatorDashboardWithoutAStoreTest`.
                     *
                     * WHAT THIS DOES AND DOES NOT REPAIR -- corrected after independent review,
                     * because the first version of this comment claimed two things that are false.
                     *
                     * It removes the LOCKOUT: the operator gets the same theme the store-less
                     * operator gets two branches below, and stays signed in.
                     *
                     * IT DOES NOT GIVE THEM A WAY TO CHOOSE ANOTHER STORE FROM THE SCREEN. Neither
                     * switcher renders for this principal: the header's is `type == 'admin'` only
                     * (`partision/header.blade.php`), and the workspace chip renders only when
                     * `getStoreById($user->current_store)` resolves
                     * (`partision/workspace-chip.blade.php`) -- which is exactly what does not.
                     * The way out is still a hand-made `POST /change-store/{id}`, or repairing
                     * the pointer at its source.
                     *
                     * AND THE OPERATOR'S SELECTION IS NOT IRRELEVANT TO THEIR OWN SCREENS.
                     * Platform-level settings and file-storage settings are looked up by the
                     * operator's `current_store` (`getSuperAdminAllSetting()` and the storage
                     * resolver in this file), so while the pointer dangles those resolve to
                     * nothing -- for everybody, signed in or not. That is older than this change
                     * and independent of it; signing the operator out never repaired it.
                     *
                     * THE ROOT CAUSE IS UPSTREAM AND IS NOT FIXED HERE: deleting a store leaves
                     * every OTHER user's `current_store` pointing at it. Recorded on the gap
                     * register (`GAP-162`) rather than widened into this change.
                     */
                    if (\App\Policies\UserPolicy::isOperator($user)) {
                        return 'stylique';
                    }

                    if (auth()->check()) {
                        auth()->logout();
                    }

                    return redirect()->route('login')->with('message', 'You have been logged out.');
                }
                return $store->theme_id ?? null;
            } else {
                // Handle super admin case
                return 'stylique';
            }
        }
    }
}

if (!function_exists('currency')) {
    function currency($code = null)
    {
        if ($code == null) {
            $c = Currency::get();
        } else {
            $c = Currency::where('code', $code)->first();
        }
        return $c;
    }
}


if (!function_exists('getProductCategory')) {
    /**
     * GAP-356 / CUST-003 — A STOREFRONT CATEGORY BLOCK LISTS ONLY PUBLISHED PRODUCTS, AND ONLY
     * THIS STORE'S.
     *
     * `Category::product_details()` is `hasMany(Product::class, 'category_id', 'id')` with neither
     * predicate, so both have to be added where the storefront asks the question. They are NOT on
     * the relation on purpose: `Category::getTotalProductAttribute()` counts the same relation for
     * a MERCHANT, whose "how many products are in this category" must still include the ones they
     * have unpublished.
     *
     * THE STORE PREDICATE IS NOT A PRECAUTION. `Product` is not in `config/tenancy.php`'s
     * `scoped_models`, so `StoreScope` adds no predicate for any principal (CLAUDE.md §1), the
     * relation keys on `category_id` alone, and `products.category_id` carries no foreign key --
     * measured: a store-B product moved on to a store-A category id was listed on store A's page.
     * `$storeId` is the caller's own store, already the predicate on the categories themselves.
     */
    function getProductCategory($categoryId, $storeId, $themeId)
    {
        $published = function ($query) use ($storeId) {
            $query->where('status', 1)->where('store_id', $storeId);
        };

        if (count($categoryId) > 0) {
            $categories = Category::with(['product_details' => $published])->where('status', 1)->whereIn('id', $categoryId)->where('store_id', $storeId)->get();
        } else {
            $categories = Category::with(['product_details' => $published])->where('status', 1)->where('store_id', $storeId)->get();
        }

        return $categories;
    }
}

if (!function_exists('GetCurrenctTheme')) {
    function GetCurrenctTheme($storeSlug)
    {

        if ($storeSlug == null) {
            $uri = url()->full();
            $segments = explode('/', str_replace('' . url('') . '', '', $uri));
            $segments = $segments[1] ?? null;

            $local = parse_url(config('app.url'))['host'];
            // Get the request host
            $remote = request()->getHost();
            // Get the remote domain
            // remove WWW
            $remote = str_replace('www.', '', $remote);
            $settingQuery = Setting::query();
            // P1-SEC-29: only a row whose own store has the matching flag on counts (App\Services\HostClaims).
            $subdomain = \App\Services\HostClaims::row('subdomain', $remote);
            $domain = \App\Services\HostClaims::row('domains', $remote);

            $enable_subdomain = "";
            $enable_domain = "";

            if ($subdomain || $domain) {
                if ($subdomain) {
                    $enable_subdomain = (clone $settingQuery)->where('name', 'enable_subdomain')->where('value', 'on')->where('store_id', $subdomain->store_id)->first();
                }

                if ($domain) {
                    $enable_domain = (clone $settingQuery)->where('name', 'enable_domain')->where('value', 'on')->where('store_id', $domain->store_id)->first();
                }
            }
            if ($enable_domain || $enable_subdomain) {
                $userQuery = User::query();
                if ($enable_subdomain) {
                    $admin = (clone $userQuery)->find($enable_subdomain->created_by);
                    if ($enable_subdomain->value == 'on' && $enable_subdomain->store_id == $admin->current_store) {
                        if (auth()->user() && getCurrentStore()) {
                            $store_id = getCurrentStore() ?? auth()->user()->current_store;
                        } else {
                            $store_id = $admin->current_store;
                        }
                    } else {
                        $store_id = $admin->current_store;
                    }
                } elseif ($enable_domain) {
                    $admin = (clone $userQuery)->find($enable_domain->created_by);
                    if ($enable_domain->value == 'on' && $enable_domain->store_id == $admin->current_store) {
                        if (auth()->user() && getCurrentStore()) {
                            $store_id = getCurrentStore() ?? auth()->user()->current_store;
                        } else {
                            $store_id = $admin->current_store;
                        }
                    } else {
                        $store_id = $admin->current_store;
                    }
                }
            }


            $store = getStoreById($store_id);
            $theme_id = $store->theme_id;
        } else {
            $store = getStore($storeSlug);
            $theme_id = $store->theme_id ?? '';
        }
        return $theme_id;
    }
}

if (!function_exists('getCurrenctStoreId')) {
    function getCurrenctStoreId($storeSlug)
    {
        if ($storeSlug == null) {
            $store_id = getCurrentStore();
            $store = getStoreById($store_id);
            $id = $store->id;
        } else {
            $store = getStore($storeSlug);
            $id = $store->id ?? '';
        }
        return $id;
    }
}

// Convert the array to an object recursively
if (!function_exists('arrayToObject')) {
    function arrayToObject($array)
    {
        if (is_array($array)) {
            $obj = new stdClass();
            foreach ($array as $key => $value) {
                $obj->$key = arrayToObject($value);
            }
            return $obj;
        } else {
            return $array;
        }
    }
}


if (!function_exists('SetDateFormat')) {
    function SetDateFormat($date = '')
    {
        $date_format = Utility::GetValueByName('date_format');
        if (empty($date_format)) {
            $date_format = 'Y-m-d';
        }
        if (empty($date)) {
            $date = date('Y-m-d');
        }
        try {
            $date_new = date($date_format, strtotime($date));
        } catch (\Throwable $th) {
            $date_new = $date;
        }
        return $date_new;
    }
}

if (!function_exists('pixelSourceCode')) {
    function pixelSourceCode($platform, $pixelId)
    {
        // Facebook Pixel script
        if ($platform === 'facebook') {
            $script = "
                <script>
                    !function(f,b,e,v,n,t,s)
                    {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
                    n.callMethod.apply(n,arguments):n.queue.push(arguments)};
                    if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
                    n.queue=[];t=b.createElement(e);t.async=!0;
                    t.src=v;s=b.getElementsByTagName(e)[0];
                    s.parentNode.insertBefore(t,s)}(window, document,'script',
                    'https://connect.facebook.net/en_US/fbevents.js');
                    fbq('init', '%s');
                    fbq('track', 'PageView');
                </script>

                <noscript><img height='1' width='1' style='display:none' src='https://www.facebook.com/tr?id=%s&ev=PageView&noscript=1'/></noscript>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Twitter Pixel script
        if ($platform === 'twitter') {
            $script = "
                <script>
                !function(e,t,n,s,u,a){e.twq||(s=e.twq=function(){s.exe?s.exe.apply(s,arguments):s.queue.push(arguments);
                },s.version='1.1',s.queue=[],u=t.createElement(n),u.async=!0,u.src='https://static.ads-twitter.com/uwt.js',
                a=t.getElementsByTagName(n)[0],a.parentNode.insertBefore(u,a))}(window,document,'script');
                twq('config','%s');
                </script>
            ";

            return sprintf($script, $pixelId);
        }

        // LinkedIn Pixel script
        if ($platform === 'linkedin') {
            // Sanitize the pixelId
            $pixelId = htmlspecialchars($pixelId, ENT_QUOTES, 'UTF-8');
            $script = "
                <script type='text/javascript'>
                    _linkedin_data_partner_id = \"%s\";
                </script>
                <script type='text/javascript'>
                    (function () {
                        var s = document.getElementsByTagName('script')[0];
                        var b = document.createElement('script');
                        b.type = 'text/javascript';
                        b.async = true;
                        b.src = 'https://snap.licdn.com/li.lms-analytics/insight.min.js';
                        s.parentNode.insertBefore(b, s);
                    })();
                </script>
                <noscript><img height='1' width='1' style='display:none;' alt='' src='https://dc.ads.linkedin.com/collect/?pid=%s&fmt=gif'/></noscript>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Pinterest Pixel script
        if ($platform === 'pinterest') {
            $script = "
                <!-- Pinterest Tag -->
                <script>
                !function(e){if(!window.pintrk){window.pintrk = function () {
                window.pintrk.queue.push(Array.prototype.slice.call(arguments))};var
                n=window.pintrk;n.queue=[],n.version='3.0';var
                t=document.createElement('script');t.async=!0;t.src=e;var
                r=document.getElementsByTagName('script')[0];
                r.parentNode.insertBefore(t,r)}}('https://s.pinimg.com/ct/core.js');
                pintrk('load', '%s');
                pintrk('page');
                </script>
                <noscript>
                <img height='1' width='1' style='display:none;' alt=''
                src='https://ct.pinterest.com/v3/?event=init&tid=%s&noscript=1' />
                </noscript>
                <!-- end Pinterest Tag -->
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Quora Pixel script
        if ($platform === 'quora') {
            $script = "
                <script>
                !function (q, e, v, n, t, s) {
                    if (q.qp) return;
                    n = q.qp = function () {
                        n.qp ? n.qp.apply(n, arguments) : n.queue.push(arguments);
                    };
                    n.queue = [];
                    t = document.createElement(e);
                    t.async = !0;
                    t.src = v;
                    s = document.getElementsByTagName(e)[0];
                    s.parentNode.insertBefore(t, s);
                }(window, 'script', 'https://a.quora.com/qevents.js');
                qp('init', '%s');
                qp('track', 'ViewContent');
                </script>

                <noscript><img height='1' width='1' style='display:none' src='https://q.quora.com/_/ad/%s/pixel?tag=ViewContent&noscript=1'/></noscript>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Bing Pixel script
        if ($platform === 'bing') {
            $script = "
                <script>
                (function(w,d,t,r,u){var f,n,i;w[u]=w[u]||[],f=function(){var o={ti:'%s'}; o.q=w[u],w[u]=new UET(o),w[u].push('pageLoad')},n=d.createElement(t),n.src=r,n.async=1,n.onload=n.onreadystatechange=function(){var s=this.readyState;s&&s!=='loaded'&&s!=='complete'||(f(),n.onload=n.onreadystatechange=null)},i=d.getElementsByTagName(t)[0],i.parentNode.insertBefore(n,i)})(window,document,'script','https://bat.bing.com/bat.js','uetq');
                </script>
                <noscript><img src='https://bat.bing.com/action/0?ti=%s&Ver=2' height='0' width='0' style='display:none; visibility:hidden;' /></noscript>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Google AdWords Pixel script
        if ($platform === 'google-adwords') {
            $script = "
                <script type='text/javascript'>
                    var google_conversion_id = '%s';
                    var google_custom_params = window.google_tag_params;
                    var google_remarketing_only = true;
                </script>
                <script type='text/javascript' src='//www.googleadservices.com/pagead/conversion.js'></script>
                <noscript>
                <div style='display:inline;'>
                    <img height='1' width='1' style='border-style:none;' alt='' src='//googleads.g.doubleclick.net/pagead/viewthroughconversion/%s/?guid=ON&script=0'/>
                </div>
                </noscript>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Google Analytics Pixel script
        if ($platform === 'google-analytics') {
            $script = "
                <script async src='https://www.googletagmanager.com/gtag/js?id=%s'></script>
                <script>
                    window.dataLayer = window.dataLayer || [];
                    function gtag(){dataLayer.push(arguments);}
                    gtag('js', new Date());
                    gtag('config', '%s');
                </script>
            ";

            return sprintf($script, $pixelId, $pixelId);
        }

        // Snapchat Pixel script
        if ($platform === 'snapchat') {
            $script = "
                <script type='text/javascript'>
                (function(e,t,n){if(e.snaptr)return;var a=e.snaptr=function()
                {a.handleRequest?a.handleRequest.apply(a,arguments):a.queue.push(arguments)};
                a.queue=[];var s='script';r=t.createElement(s);r.async=!0;
                r.src=n;var u=t.getElementsByTagName(s)[0];
                u.parentNode.insertBefore(r,u);})(window,document,
                'https://sc-static.net/scevent.min.js');

                snaptr('init', '%s', {
                'user_email': '__INSERT_USER_EMAIL__'
                });

                snaptr('track', 'PAGE_VIEW');
                </script>
            ";

            return sprintf($script, $pixelId);
        }

        // TikTok Pixel script
        if ($platform === 'tiktok') {
            $script = "
                <script>
                !function (w, d, t) {
                w.TiktokAnalyticsObject=t;
                var ttq=w[t]=w[t]||[];
                ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie'],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};
                for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;
                n++)ttq.setAndDefer(e,ttq.methods[n]);
                return e},ttq.load=function(e,n){var i='https://analytics.tiktok.com/i18n/pixel/events.js';
                ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=i,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};
                var o=document.createElement('script');o.type='text/javascript',o.async=!0,o.src=i+'?sdkid='+e+'&lib='+t;
                var a=document.getElementsByTagName('script')[0];a.parentNode.insertBefore(o,a)};
                ttq.load('%s');
                ttq.page();
                }(window, document, 'ttq');
                </script>
            ";

            return sprintf($script, $pixelId);
        }

        return ''; // Return empty string if platform not matched
    }
}

if (!function_exists('metaKeywordSetting')) {
    function metaKeywordSetting($metakeyword = null, $metadesc = null, $metaimage = null, $slug = null)
    {
        $url = route('landing_page', $slug);

        /*
         * `P03-MP-01`, THE PER-PAGE LIMB — WHAT THIS PARTICULAR PAGE IS ABOUT.
         *
         * `GAP-118` made these four values per-STORE. They were still per-store on every page of
         * the catalogue, which left three measured defects in the output below:
         *
         *   * `$url` is `route('landing_page', $slug)` — the shop's FRONT DOOR — so `og:url` and
         *     `twitter:url` named the home page on every page. A shopper sharing a product link
         *     published the front door instead of the product.
         *   * `og:type` was the literal `website` on a product page.
         *   * `<meta name="description">` carried the store's single configured line on every
         *     product, and the product's own text reached nothing.
         *
         * `App\Support\Storefront\StorefrontPageMeta` answers null for every page that has no
         * subject of its own and for every render that is not a storefront request, so each `??`
         * below leaves the existing per-store value exactly where it was — which is what keeps
         * `P03-MP-02`'s twelve-page assertions measuring what they were written to measure. It
         * takes its store from the ROUTE, never from this function's arguments and never from the
         * guard; see that class's docblock for what either would have published.
         *
         * NO TAG IS ADDED HERE. The output below is asserted at exactly twelve `<meta>` elements
         * by `MetaKeywordSettingEscapingTest`, whose cases call this function directly with no
         * request; only VALUES move. The one extra tag this limb emits — the merchant's own
         * keywords for a CMS page — is appended at the bottom, where it is conditional.
         */
        $pageMeta = \App\Support\Storefront\StorefrontPageMeta::forRequest();

        $metakeyword = $pageMeta?->metaTitle() ?? $metakeyword ?? config('app.name');
        $metadesc = $pageMeta?->metaDescription() ?? $metadesc ?? config('app.name');
        $metaimage = $pageMeta?->metaImage() ?? $metaimage ?? config('app.name');
        $url = $pageMeta?->pageUrl() ?? $url;
        $ogType = $pageMeta?->ogType() ?? 'website';
        $slug = $slug ?? config('app.name');
        // GAP-118 / P03-MP-02, TWO defects in the statement below. See
        // tests/Unit/Security/MetaKeywordSettingEscapingTest.
        //
        // 1. ESCAPE ON OUTPUT. Every value here was interpolated raw into a single-quoted HTML
        //    attribute, and all four storefront layouts print this string with `{!! !!}`. An
        //    apostrophe terminates the attribute: `XSS-1' onerror='XSS-1` put a handler on three
        //    of these elements, and `'><img src=x onerror=…>` closed the tag and injected three
        //    images -- measured. `e()` is ENT_QUOTES (the apostrophe is the character that
        //    matters) and ENT_SUBSTITUTE, so a bad byte becomes U+FFFD instead of blanking the
        //    whole value; Arabic codepoints are untouched. The `(string)` cast is deliberate:
        //    `e()` returns a Htmlable's markup UNESCAPED, and the cast matches what interpolation
        //    already did for every other type.
        //
        //    The merchant half of this feature is live (`POST /seo-setting` stores metakeyword /
        //    metadesc / metaimage per store) but NOTHING reads those values back into this helper
        //    today, so the three arguments are always null and the injection is not reachable by a
        //    real request yet. Wiring the read-back is Phase 03 SEO scope, deliberately not done
        //    here; this is so the plumbing connects to a sink that is already safe.
        //
        // 2. THE FORMAT STRING, which IS reachable today and is an ARABIC defect. The return was
        //    `sprintf($script)` -- the fully interpolated markup passed as the FORMAT argument
        //    with nothing after it, so any `%` in a value is read as a conversion specification.
        //    `$url` comes from `route('landing_page', $slug)`, which percent-encodes, and
        //    `User::slugs()` keeps `\p{L}`, so an Arabic store name yields an Arabic slug:
        //    `متجر-سوريا` becomes `%D9%85%D8%AA…` and PHP 8 raised
        //    `ArgumentCountError: 37 arguments are required, 1 given` -- HTTP 500 in the `<head>`
        //    of every storefront page of that store. `e()` does not neutralise `%`, so the
        //    escaping above is only a fix with this line changed too. `sprintf()` returned its
        //    format unchanged whenever it did not throw, so returning the string directly is
        //    behaviour-preserving for every input that worked.
        $script = "
        <meta name='title' content='" . e((string) $metakeyword) . "'>
        <meta name='description' content='" . e((string) $metadesc) . "'>

        <meta property='og:type' content='" . e((string) $ogType) . "'>
        <meta property='og:url' content='" . e((string) $url) . "'>
        <meta property='og:title' content=' " . e((string) $metakeyword) . "'>
        <meta property='og:description' content='" . e((string) $metadesc) . "'>
        <meta property='og:image' content=' " . e((string) $metaimage) . "'>

        <meta property='twitter:card' content='summary_large_image'>
        <meta property='twitter:url' content='" . e((string) $url) . "'>
        <meta property='twitter:title' content=' " . e((string) $metakeyword) . "'>
        <meta property='twitter:description' content=' " . e((string) $metadesc) . "'>
        <meta property='twitter:image' content=' " . e((string) $metaimage) . "'>
        ";

        /*
         * GAP-117 / P03-MP-01 — THE CANONICAL URL, THE INDEXING DIRECTIVE AND THE STRUCTURED DATA.
         *
         * Appended here, and the reason is the four-copy problem rather than a preference. The
         * owner-approved plan's Phase 03 bullet (`master-plan/MASTER-PRODUCT-PLAN-v1.0-BASE.md:222`,
         * "تحسين SEO والفهرسة والأداء والصور والبيانات المنظمة") was never built; measured before
         * this line, a storefront page carried zero `rel=canonical`, zero `<meta name="robots">`
         * and zero `application/ld+json`.
         *
         * THIS FUNCTION IS THE ONLY SEAM CALLED BY ALL FOUR COPIES of
         * `front_end/layouts/app.blade.php` — line 12 of each of the stylique, greentic and
         * techzonix copies and of the `resources/views` fallback. The other candidate,
         * `@include('front_end.partials.appearance')`, is in only THREE of the four (the fallback
         * copy omits it, recorded in its own header). CLAUDE.md records that a layout-level
         * storefront change made in fewer than four places silently does nothing for the other
         * themes, so the four-of-four seam is the one to use — and it keeps the change out of
         * `themes/`. `StorefrontSeoIndexingTest::test_every_theme_emits_the_seo_block` drives each
         * installed theme so that is measured rather than reasoned.
         *
         * The function's NAME is now narrower than what it emits. That is the acknowledged cost of
         * the above; the SEO facts themselves live in `App\Support\Storefront\StorefrontSeo`, which
         * is where to read and change them.
         *
         * IT TAKES ITS STORE FROM THE ROUTE AND NOT FROM THIS FUNCTION'S ARGUMENTS OR FROM THE
         * GUARD. `$slug` here is whatever the layout passed; `getCurrentStore()` reads the DEFAULT
         * (`web`) guard, which for a visitor holding a merchant panel login answers for THAT
         * merchant on every storefront request. Either would have published store A's canonical URL
         * and organization name inside store B's `<head>`. It returns '' for any render that is not
         * a storefront request, so a console or panel render emits nothing.
         */
        $script .= \App\Support\Storefront\StorefrontSeo::markupForCurrentRequest();

        /*
         * `P03-MP-01` — THE MERCHANT'S OWN KEYWORDS FOR THIS PAGE, which the twelve tags above have
         * no slot for. Conditional: it emits nothing unless the merchant wrote keywords for the CMS
         * page being rendered, which is why it is here rather than in the block above, whose
         * element count `MetaKeywordSettingEscapingTest` holds at exactly twelve on a direct call.
         */
        $script .= \App\Support\Storefront\StorefrontPageMeta::extraMarkupForCurrentRequest();

        return $script;
    }
}

if (!function_exists('multi_upload_file')) {
    function multi_upload_file($request, $key_name, $name, $path, $custom_validation = [])
    {
        try {
            $storage_settings = getAdminAllSetting();
            if (isset($storage_settings['storage_setting'])) {
                if ($storage_settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $storage_settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $storage_settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $storage_settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $storage_settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.root' => $storage_settings['wasabi_root'],
                            'filesystems.disks.wasabi.endpoint' => $storage_settings['wasabi_url']
                        ]
                    );
                    $max_size = !empty($storage_settings['wasabi_max_upload_size']) ? $storage_settings['wasabi_max_upload_size'] : '2048';
                    $mimes =  !empty($storage_settings['wasabi_storage_validation']) ? $storage_settings['wasabi_storage_validation'] : 'jpeg,jpg,png,svg,zip,txt,gif,docx';
                } else if ($storage_settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $storage_settings['s3_key'],
                            'filesystems.disks.s3.secret' => $storage_settings['s3_secret'],
                            'filesystems.disks.s3.region' => $storage_settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $storage_settings['s3_bucket'],
                            // 'filesystems.disks.s3.url' => $storage_settings['s3_url'],
                            // 'filesystems.disks.s3.endpoint' => $storage_settings['s3_endpoint'],
                        ]
                    );
                    $max_size = !empty($storage_settings['s3_max_upload_size']) ? $storage_settings['s3_max_upload_size'] : '2048';
                    $mimes =  !empty($storage_settings['s3_storage_validation']) ? $storage_settings['s3_storage_validation'] : 'jpeg,jpg,png,svg,zip,txt,gif,docx';
                } else {
                    $max_size = !empty($storage_settings['local_storage_max_upload_size']) ? $storage_settings['local_storage_max_upload_size'] : '2048';
                    $mimes =  !empty($storage_settings['local_storage_validation']) ? $storage_settings['local_storage_validation'] : 'jpeg,jpg,png,svg,zip,txt,gif,docx';
                }
                $file = $request;
                // P1-SEC-73 (multi_upload_file): ONE decision for every caller -- see App\Services\PlatformUploadPolicy. This was `mimes:<list>` and `max:` alone, built only
                // `if (empty($image))`: the sixth argument skipped it, the CLIENT'S extension was never looked at (the stored name keeps it, and a
                // server acts on the name), and an empty list parsed to `mimes:[null]` and passed everything.
                $refusal = \App\Services\PlatformUploadPolicy::refusal($file, (string) $name, (string) $mimes, $max_size, $custom_validation);
                if ($refusal !== null) {
                    $res = [
                        'flag' => 0,
                        'msg' => $refusal,
                    ];
                    return $res;
                } else {
                    // P1-SEC-71 (multi_upload_file): a stranger's upload never replaces a file that is already there -- see PlatformUploadPolicy::nonReplacingName().
                    $name = \App\Services\PlatformUploadPolicy::nonReplacingName((string) $storage_settings['storage_setting'], (string) $path, $name);
                    $save = Storage::disk($storage_settings['storage_setting'])->putFileAs(
                        $path,
                        $file,
                        $name
                    );
                    // P1-SEC-73: a failed write is a failure, not a URL for a file that does not exist.
                    if (! is_string($save) || $save === '') {
                        return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                    }
                    if ($storage_settings['storage_setting'] == 'wasabi') {
                        $url = $save;
                    } elseif ($storage_settings['storage_setting'] == 's3') {
                        $url = $save;
                    } else {
                        $url = 'uploads/' . $save;
                    }
                    $res = [
                        'flag' => 1,
                        'msg'  => 'success',
                        'url'  => $url
                    ];
                    return $res;
                }
            } else {
                $res = [
                    'flag' => 0,
                    'msg' => 'not set configration',
                ];
                return $res;
            }
        } catch (\Exception $e) {
            $res = [
                'flag' => 0,
                'msg' => $e->getMessage(),
            ];
            return $res;
        }
    }
}

if (!function_exists('GetCurrency')) {
    function GetCurrency()
    {
        return Utility::GetValueByName('CURRENCY');
    }
}

if (!function_exists('getProductSlug')) {
    function getProductSlug($productId)
    {
        $product = Product::where('id', $productId)->select('id', 'name', 'slug')->first();

        return $product->slug ?? null;
    }
}
if (!function_exists('pageDefaultData')) {
    function pageDefaultData($store_id = null)
    {
        $defaultPages = [
            ['page_name' => 'Blog', 'page_slug' => 'blog'],
            ['page_name' => 'FAQs', 'page_slug' => 'faq'],
            ['page_name' => 'Order Tracking', 'page_slug' => 'track-order'],
            ['page_name' => 'About Us', 'page_slug' => 'about'],
            ['page_name' => 'Privacy Policy', 'page_slug' => 'privacy-policy'],
            ['page_name' => 'Product List Page', 'page_slug' => 'product-list'],
            ['page_name' => 'Category Collection', 'page_slug' => 'collections'],
            ['page_name' => 'Contact Us', 'page_slug' => 'contact-us'],
        ];

        foreach ($defaultPages as $page) {
           $page = Page::firstOrCreate(
                [
                    'page_slug' => $page['page_slug'],
                    'store_id' => $store_id,
                ],
                [
                    'page_name' => $page['page_name'],
                    'page_content' => '',
                    'page_status' => 1,
                    'is_default' => 1,
                ]
            );
        }
    }
}


if (!function_exists('defaultSetting')) {
    function defaultSetting($storeId, $type, $user)
    {
        $settingQuery = Setting::query();
        if ($type == 'super admin') {
            $settings = [
                "logo_dark" => "storage/uploads/logo/logo-dark.png",
                "logo_light" => "storage/uploads/logo/logo-light.png",
                "favicon" => "storage/uploads/logo/favicon.png",
                "title_text" => !empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS',
                "footer_text" => "Copyright © " . (!empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS'),
                "site_date_format" => "M j, Y",
                "site_time_format" => "g:i A",
                "SITE_RTL" => "off",
                "display_landing" => "on",
                "SIGNUP" => "on",
                "email_verification" => "off",
                "color" => "theme-3",
                "cust_theme_bg" => "on",
                "cust_darklayout" => "off",

                "storage_setting" => "local",
                "local_storage_validation" => "jpg,jpeg,png,csv,svg,pdf",
                "local_storage_max_upload_size" => "2048000",
                's3_key' => '',
                's3_secret' => '',
                's3_region' => '',
                's3_bucket' => '',
                's3_endpoint' => '',
                's3_max_upload_size' => '',
                's3_storage_validation' => '',
                'wasabi_key' => '',
                'wasabi_secret' => '',
                'wasabi_region' => '',
                'wasabi_bucket' => '',
                'wasabi_url' => '',
                'wasabi_root' => '',
                'wasabi_max_upload_size' => '',
                'wasabi_storage_validation' => '',

                "CURRENCY_NAME" => "USD",
                "CURRENCYCURRENCY" => "$",
                "currency_format" => "1",
                "defult_currancy" => "USD",
                "defult_language" => "en",
                "defult_timezone" => "Asia/Kolkata",

                // for cookie
                'enable_cookie' => 'on',
                'cookie_logging' => 'on',
                'necessary_cookies' => 'on',
                'cookie_title' => 'We use cookies!',
                'cookie_description' => 'Hi, this website uses essential cookies to ensure its proper operation and tracking cookies to understand how you interact with it',
                'strictly_cookie_title' => 'Strictly necessary cookies',
                'strictly_cookie_description' => 'These cookies are essential for the proper functioning of my website. Without these cookies, the website would not work properly',
                'more_information_description' => 'For any queries in relation to our policy on cookies and your choices, please contact us',
                "more_information_title" => "",
                'contactus_url' => '#',

            ];
        } else {
            $superAdmin = User::where('type', 'super admin')->first();
            if ($superAdmin) {
                $superAdminSetting = (clone $settingQuery)->where('created_by', $superAdmin->id)->pluck('value', 'name')->toArray();
                $logo_dark = $superAdminSetting['logo_dark'] ?? "storage/uploads/logo/logo-dark.png";
                $logo_light = $superAdminSetting['logo_light'] ?? "storage/uploads/logo/logo-light.png";
                $favicon = $superAdminSetting['favicon'] ?? "storage/uploads/logo/favicon.png";
                $title_text = $superAdminSetting['title_text'] ?? (!empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS');
                $footer_text = $superAdminSetting['footer_text'] ?? ("Copyright © " . (!empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS'));
                $site_date_format = $superAdminSetting['site_date_format'] ?? "M j, Y";
                $site_time_format = $superAdminSetting['site_time_format'] ?? "g:i A";
                $SITE_RTL = $superAdminSetting['SITE_RTL'] ?? "off";
                $color = $superAdminSetting['color'] ?? "theme-3";
                $cust_theme_bg = $superAdminSetting['cust_theme_bg'] ?? "on";
                $cust_darklayout = $superAdminSetting['cust_darklayout'] ?? "off";
                $CURRENCY_NAME = $superAdminSetting['CURRENCY_NAME'] ?? "USD";
                $CURRENCYCURRENCY = $superAdminSetting['CURRENCYCURRENCY'] ?? "$";
                $currency_format = $superAdminSetting['currency_format'] ?? "1";
                $defult_language = $superAdminSetting['defult_language'] ?? "en";
                $defult_currancy = $superAdminSetting['defult_currancy'] ?? "USD";
                $defult_timezone = $superAdminSetting['defult_timezone'] ?? "Asia/Kolkata";

                // $user->update(['language' => ($superAdmin->language ?? 'en')]);
            } else {
                $logo_dark = "storage/uploads/logo/logo-dark.png";
                $logo_light = "storage/uploads/logo/logo-light.png";
                $favicon = "storage/uploads/logo/favicon.png";
                $title_text = (!empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS');
                $footer_text = ("Copyright © " . (!empty(env('APP_NAME')) ? env('APP_NAME') : 'eCommerceGo SaaS'));
                $site_date_format = "M j, Y";
                $site_time_format = "g:i A";
                $SITE_RTL = "off";
                $color = "theme-3";
                $cust_theme_bg = "on";
                $cust_darklayout = "off";
                $CURRENCY_NAME = "USD";
                $CURRENCYCURRENCY = "$";
                $currency_format = "1";
                $defult_language = "en";
                $defult_currancy = "USD";
                $defult_timezone = "Asia/Kolkata";
                //$user->update(['language' => 'en']);
            }
            $settings = [
                "logo_dark" => $logo_dark,
                "logo_light" => $logo_light,
                "favicon" => $favicon,
                "title_text" => $title_text,
                "footer_text" => $footer_text,
                "site_date_format" => $site_date_format,
                "site_time_format" => $site_time_format,
                "SITE_RTL" => $SITE_RTL,
                "display_landing" => "on",
                "SIGNUP" => "on",
                "email_verification" => "off",
                "color" => $color,
                "cust_theme_bg" => $cust_theme_bg,
                "cust_darklayout" => $cust_darklayout,

                "CURRENCY_NAME" => $CURRENCY_NAME,
                "CURRENCYCURRENCY" => $CURRENCYCURRENCY,
                "currency_format" => $currency_format,
                "defult_currancy" => $defult_currancy,
                "defult_language" => $defult_language,
                "defult_timezone" => $defult_timezone,

                // for cookie
                'enable_cookie' => 'on',
                'cookie_logging' => 'on',
                'necessary_cookies' => 'on',
                'cookie_title' => 'We use cookies!',
                'cookie_description' => 'Hi, this website uses essential cookies to ensure its proper operation and tracking cookies to understand how you interact with it',
                'strictly_cookie_title' => 'Strictly necessary cookies',
                'strictly_cookie_description' => 'These cookies are essential for the proper functioning of my website. Without these cookies, the website would not work properly',
                'more_information_description' => 'For any queries in relation to our policy on cookies and your choices, please contact us',
                "more_information_title" => "",
                'contactus_url' => '#',

                /*
                 * `PRICE-002` / `PRICE-003` — owner Decision 4
                 * (`docs/development/OWNER-DECISIONS-2026-12-05.md` §4), ruled: *"For newly
                 * configured pricing policies, default to HIGHEST_PRIORITY_ONLY unless the
                 * merchant explicitly enables compatible stacking."*
                 *
                 * THIS IS THE ONLY WRITER OF THE NEW DEFAULT, AND IT IS WHAT MAKES THE RULING
                 * SAFE. `defaultSetting()` runs once per store, at creation, from the six
                 * store-creation call sites — and the loop below is `if (! $exist)`, so it never
                 * rewrites a row. So a store created after this lands on the new default, and NO
                 * EXISTING STORE IS TOUCHED: the ruling's first sentence ("existing stores must
                 * not experience an unannounced price increase") is kept by the absence of a
                 * migration rather than by a promise.
                 *
                 * It is in the STORE branch only. The `super admin` branch above is the platform's
                 * own settings bag, which belongs to no store, and `null_tenant => 'open'`
                 * (`CLAUDE.md` §1) is exactly how such a row comes to answer for one.
                 *
                 * `DiscountStackPolicy::defaultForNewConfiguration()` and not the literal, so the
                 * seeder and the engine cannot disagree about what a new policy is.
                 */
                \App\Support\Commerce\DiscountStackPolicy::SETTING =>
                    \App\Support\Commerce\DiscountStackPolicy::defaultForNewConfiguration(),

            ];
        }


        foreach ($settings as $key => $value) {
            $exist = (clone $settingQuery)->where('name', $key)->where('store_id', $storeId)->first();
            if (!$exist) {
                (clone $settingQuery)->create([
                    'name' => $key,
                    'value' => (string) $value,
                    'store_id' => $storeId,
                    'created_by' => $user->id
                ]);
            }
        }
        /*
         * GAP-264 -- THE STORE BEING SEEDED, NOT WHICHEVER ONE THE USER HAPPENS TO HAVE SELECTED.
         *
         * This passed no store id, so `WhatsappMeassage()` took its `$store_id == ''` branch and
         * read `getStoreById($user->current_store)`. Two consequences, and the second is why this
         * line is a one-argument change rather than a null-guard. (1) For a merchant whose
         * `current_store` is null -- a merchant creating their FIRST store through
         * `StoreController::store()`, and every storeless merchant recovering under `GAP-264` --
         * `$store->id` is a read on null, so the request answered HTTP 500 **after** the store row
         * had already been written: a half-created store and no way to finish. (2) For a merchant
         * who DOES have a store selected, it seeded the new store's WhatsApp templates against the
         * OLD store's id, so the store just created had none and the other one got a second set.
         *
         * The explicit branch below already does the right thing and is reached by giving it the id
         * this function was called with. `defaultSetting()` is only ever called with a real store
         * id, so there is no caller for which the old branch was correct.
         */
        Utility::WhatsappMeassage($user->id, $storeId);
        pageDefaultData($storeId);
        return true;
    }
}


if (!function_exists('currency_format_with_sym')) {

    function currency_format_with_sym($price, $store_id = null, $productId = null)
    {
        if (!empty($store_id)) {
            $company_settings = getAdminAllSetting(null, $store_id);
        } else {
            $company_settings = getAdminAllSetting();
        }

        if (!empty($productId)) {
            $store = getStoreById($store_id);
            $product = Product::where('id', $productId)->first();
            if ($product && $store) {
                $price = Product::ProductPrice($store->slug, $product->id, $product->variant_id);
            }
        }

        $symbol_position = 'pre';
        $currancy_symbol = '$';
        $format = '1';
        $number = explode('.', $price);
        $length = strlen(trim($number[0]));

        /* D-42.3. ONE DEFAULT FOR ALL FOUR FORMATTERS -- see App\Support\Money\CurrencySeparators.
           The two limbs of the `if ($length > 3)` above computed the IDENTICAL pair, so the branch
           decided nothing; it is gone with the duplication. The old default was a comma for BOTH
           roles, which rendered an unset store's 1162.50 as `1,162,50` -- the same character twice,
           a figure that cannot be read back. MEASURED on the running admin's dashboard and on every
           card of /order-grid. A STORED preference is read exactly as it was. */
        [$decimal_separator, $thousand_separator] =
            \App\Support\Money\CurrencySeparators::charsFromSettings($company_settings);
        if (isset($company_settings['site_currency_symbol_position'])) {
            $symbol_position = $company_settings['site_currency_symbol_position'];
        }
        if (isset($company_settings['defult_currancy_symbol'])) {
            $currancy_symbol = $company_settings['defult_currancy_symbol'];
        }
        // GAP-290. One basis for all four readers -- App\Support\Money\CurrencyDecimals.
        // `isset()` was not enough: the value that actually reaches here is the EMPTY STRING,
        // which IS set and is a TypeError in number_format() -- a 500 on every priced surface.
        // The panel's own round-trip then turns '' into 0, dropping every price's minor units.
        $format = \App\Support\Money\CurrencyDecimals::fromSettings($company_settings);
        /* GAP-528. INITIALISED, AND COMPARED STRICTLY -- as `order_currency_format_with_sym`
           already did, which is why that one formatter was correct. The comparison here used to
           parenthesise `isset(...) && $currency_space` as its LEFT OPERAND, making it a BOOLEAN, so
           PHP cast the right-hand string and every non-empty value matched. MEASURED: a store that
           chose "without space" rendered a space on BOTH sides of the number, and only a store that
           had never saved the panel got none -- so the control did nothing in the one direction a
           merchant would ever set it for. */
        $currency_space = '';
        if (isset($company_settings['currency_space'])) {
            $currency_space = $company_settings['currency_space'];
        }
        if (isset($company_settings['site_currency_symbol_name'])) {
            $defult_currancy = $company_settings['defult_currancy'];
            $defult_currancy_symbol = $company_settings['defult_currancy_symbol'];
            $currancy_symbol = $company_settings['site_currency_symbol_name'] == 'symbol' ? $defult_currancy_symbol : $defult_currancy;
        }
        $currancy_symbol = \App\Support\Money\CurrencySymbol::clean($currancy_symbol); return ( // P1-SEC-80 round 4: whichever branch chose it, the symbol is cleaned where it is printed
            ($symbol_position == "pre") ? $currancy_symbol : '') . (($currency_space === 'withspace') ? ' ' : '')
            . number_format($price, $format, $decimal_separator, $thousand_separator) . (($currency_space === 'withspace') ? ' ' : '') .
            (($symbol_position == "post") ? $currancy_symbol : '');
    }
}


// module alias name
if (!function_exists('Module_Alias_Name')) {
    function Module_Alias_Name($module_name)
    {
        static $addons = [];
        static $resultArray = [];
        if (count($addons) == 0 && count($resultArray) == 0) {
            $addons = AddOnManager::all()->toArray();
            $resultArray = array_reduce($addons, function ($carry, $item) {
                // Check if both "module" and "name" keys exist in the current item
                if (isset($item['module']) && isset($item['name'])) {
                    // Add a new key-value pair to the result array
                    $carry[$item['module']] = $item['name'];
                }
                return $carry;
            }, []);
        }

        $module = Module::find($module_name);
        if (isset($resultArray)) {
            $module_name = array_key_exists($module_name, $resultArray) ? $resultArray[$module_name] : (!empty($module) ? ($module->alias ?? $module->name) : $module_name);
        } elseif (!empty($module)) {
            $module_name = $module->alias ?? $module->name;
        }
        return $module_name;
    }
}

if (!function_exists('get_permission_by_module')) {
    function get_permission_by_module($module)
    {
        $user = auth()->user();

        if ($module == 'General') {
            $permissions = Permission::where('module', 'Base')->orderBy('name')->get();
        } else {
            $permissions = Permission::where('module', $module)->orderBy('name')->get();
        }
        return $permissions;
    }
}

if (!function_exists('sideMenuCacheForget')) {
    function sideMenuCacheForget($type = null, $user_id = null)
    {
        if ($type == 'all') {
            Cache::flush();
        }

        if (!empty($user_id)) {
            $user = User::find($user_id);
        } else {
            $user = auth()->user();
        }
        if ($user->type == 'admin') {
            $users = User::select('id')->where('created_by', $user->id)->pluck('id');
            foreach ($users as $id) {
                try {
                    $key = 'sidebar_menu_' . $id;
                    Cache::forget($key);
                } catch (\Exception $e) {
                    \Log::error('comapnySettingCacheForget :' . $e->getMessage());
                }
            }
            try {
                $key = 'sidebar_menu_' . $user->id;
                Cache::forget($key);
            } catch (\Exception $e) {
                \Log::error('comapnySettingCacheForget :' . $e->getMessage());
            }
            return true;
        }

        try {
            $key = 'sidebar_menu_' . $user->id;
            Cache::forget($key);
        } catch (\Exception $e) {
            \Log::error('comapnySettingCacheForget :' . $e->getMessage());
        }

        return true;
    }
}

if (!function_exists('module_is_active')) {
    function module_is_active($moduleName, $user_id = null)
    {
        // Check if the module exists and is enabled
        if (Module::has($moduleName)) {
            $module = Module::find($moduleName);


            if ($module->isEnabled()) {
                // Check for store slug in the route
                if (request()->route('storeSlug') || request()->route('slug')) {
                    $slug = request()->route('storeSlug') ?? request()->route('slug');

                    // Cache the store query to reduce calls
                    $store = getStore($slug);

                    if ($store) {
                        // Cache the user query by store's `created_by`
                        $user = Cache::remember("user_by_store_{$store->created_by}", 3600, function () use ($store) {
                            return User::where('id', $store->created_by)->first();
                        });

                        if ($user) {
                            // Cache the plan query for the user
                            $plan = Plan::where('id', $user->plan_id)->first();

                            if ($plan && !empty($plan->modules)) {
                                $modules = explode(',', $plan->modules);

                                if (in_array($module->name, $modules)) {
                                    return true;
                                }
                            }

                            return false;
                        }
                        return false;
                    } elseif ($module->name == 'LandingPage') {
                        return true;
                    } else {
                        return false;
                    }
                } else {
                    // If no slug is available, check for authenticated user or specific user_id
                    if (Auth::check()) {
                        $user = Auth::user();
                    } elseif ($user_id != null) {
                        $user = Cache::remember("user_{$user_id}", 3600, function () use ($user_id) {
                            return User::find($user_id);
                        });
                    }
                    if (!empty($user)) {
                        // Super admin can always access all modules
                        if ($user->type == 'super admin') {
                            return true;
                        } else {
                            $active_module = ActivatedModule($user->id);
                            if (count($active_module) > 0 && in_array($module->name, $active_module)) {
                                return true;
                            }
                            return false;
                        }
                    }
                    return false;
                }
            }
            return false;
        }
        return false;
    }
}

if (!function_exists('activated_modules_for_owner')) {
    /**
     * The module names a tenant OWNER has activated, memoised for the life of the
     * application instance.
     *
     * Container-scoped on purpose -- see the note at the call site in ActivatedModule().
     * `app()->bound()` rather than a null check, because an owner with no modules resolves
     * to [] and `[] == null` is true in PHP, so a null check would re-query on every call
     * for exactly the owners whose answer never changes.
     *
     * @return array<int, string>
     */
    function activated_modules_for_owner(int $ownerId): array
    {
        $key = "lynomia.activated_modules.owner.{$ownerId}";

        // scoped(), not instance(). Both memoise per owner, so neither can answer one
        // tenant's question with another's modules -- that was the bug this helper exists to
        // fix. They differ in how long the answer survives: an instance() binding lives as
        // long as the application object, which in a queue worker is many jobs, so an owner
        // whose plan lapsed mid-run would keep passing module_is_active() until the worker
        // restarted. A scoped() binding is cleared by forgetScopedInstances(), which the
        // queue fires between jobs, so the memo lasts exactly one unit of work. Under
        // PHP-FPM, where a request is the unit, the two are identical.
        //
        // bound() guards the REGISTRATION, not the value: after a scope flush the binding is
        // still bound while its resolved instance is gone, so app() re-runs the closure and
        // re-reads the table. Registering again would simply be wasted work.
        if (! app()->bound($key)) {
            app()->scoped(
                $key,
                fn () => userActiveModule::where('user_id', $ownerId)->pluck('module')->toArray()
            );
        }

        return (array) app($key);
    }
}

if (!function_exists('ActivatedModule')) {
    function ActivatedModule($user_id = null)
    {
        $activated_module = User::$superadmin_activated_module;

        $user_active_module = [];
        if ($user_id != null) {
            $user = Cache::remember("user_{$user_id}", 3600, function () use ($user_id) {
                return User::find($user_id);
            });
        } elseif (Auth::check()) {
            $user = Auth::user();
        }

        if (!empty($user)) {

            $available_modules = array_values(Module::getByStatus(1));

            // $available_modules =[];

            if ($user->type == 'super admin') {
                $user_active_module = $available_modules;
            } else {
                // THE MEMO IS KEYED BY OWNER. It used to be `static $active_module = null`,
                // keyed on nothing, so the FIRST non-empty module list resolved in a process
                // was reused for every later principal in that process -- one tenant's
                // entitlements answering another tenant's question.
                //
                // Under PHP-FPM each request is a fresh process, so it did not surface in
                // production. It surfaces anywhere the process outlives a request: a queue
                // worker, `artisan` running a loop, Octane, and a PHPUnit run. Measured:
                // LynomiaConnectionTest's entitlement-denial case passes alone and fails
                // after an entitled test, because the un-entitled merchant inherits the
                // entitled one's list and is let through a gate that should refuse them.
                //
                // Keyed by the resolved owner id, the memo still saves the repeated query it
                // was written for, and answers for the right principal.
                //
                // IT LIVES IN THE CONTAINER, NOT IN A FUNCTION STATIC. A `static` outlives
                // the application instance, and the id it is keyed on is not stable across
                // one: a test suite rebuilds the app and RefreshDatabase restarts the
                // auto-increment, so owner id 1 in one test is a different person from owner
                // id 1 in the next and would have read the first one's memo. The container is
                // rebuilt exactly when the identity space is -- once per request in
                // production, once per test here -- which is the correct lifetime.
                $active_module = null;

                if ($user->type != 'admin') {
                    $user_not_com = Cache::remember("user_{$user->created_by}", 3600, function () use ($user) {
                        return User::find($user->created_by);
                    });
                    // NEW-NULLGUARD-04. This guard tested `$user` -- which the enclosing
                    // `if (!empty($user))` has already proven non-empty -- while the very next
                    // line dereferences `$user_not_com`, a `User::find($user->created_by)` that
                    // IS null whenever a staff member's employer row is absent. So the guard was
                    // a no-op over the one variable that needed guarding. Pre-existing, not a
                    // regression: the same wrong variable is at the p1b/integration baseline. It
                    // was MASKED only because an earlier 500 short-circuited this path first.
                    if (!empty($user_not_com)) {
                        $active_module = activated_modules_for_owner((int) $user_not_com->id);
                    }
                } else {
                    $active_module = activated_modules_for_owner((int) $user->id);
                }

                // Find the common modules.
                //
                // `$active_module ?? []` is REQUIRED by the guard repair above, not cosmetic.
                // With the guard finally doing its job, a staff member whose employer row is
                // missing now leaves `$active_module` at its `null` initial value, and
                // `array_intersect(null, ...)` is a TypeError on PHP 8 -- so fixing the
                // dereference alone would merely have moved the 500 two lines down. The fallback
                // is written HERE, locally, rather than by assigning `$active_module = []`,
                // because `$active_module` is a `static` keyed on nothing: writing [] into it
                // would memoise "no modules" for every later principal in the same process.
                $commonModules = array_intersect($active_module ?? [], $available_modules);
                $user_active_module = array_unique(array_merge($commonModules, $activated_module));
            }
        }
        return count($user_active_module) > 0 ? $user_active_module : [];
    }
}

if (!function_exists('get_module_img')) {
    function get_module_img($module)
    {
        $url = url("/packages/workdo/" . $module . '/favicon.png');
        return $url;
    }
}

if (!function_exists('admin_setting')) {
    function admin_setting($key)
    {
        if ($key) {
            $admin_settings = getAdminAllSetting();
            $setting = (array_key_exists($key, $admin_settings)) ? $admin_settings[$key] : null;
            return $setting;
        }
    }
}

if (!function_exists('check_file')) {
    function check_file($path)
    {

        if (!empty($path)) {
            $storage_settings = getAdminAllSetting();
            if (isset($storage_settings['storage_setting']) && ($storage_settings['storage_setting'] == null || $storage_settings['storage_setting'] == 'local')) {

                return file_exists(base_path($path));
            } else {

                if (isset($storage_settings['storage_setting']) && $storage_settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $storage_settings['s3_key'],
                            'filesystems.disks.s3.secret' => $storage_settings['s3_secret'],
                            'filesystems.disks.s3.region' => $storage_settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $storage_settings['s3_bucket'],
                            'filesystems.disks.s3.url' => $storage_settings['s3_url'],
                            'filesystems.disks.s3.endpoint' => $storage_settings['s3_endpoint'],
                        ]
                    );
                } else if (isset($storage_settings['storage_setting']) && $storage_settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $storage_settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $storage_settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $storage_settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $storage_settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.root' => $storage_settings['wasabi_root'],
                            'filesystems.disks.wasabi.endpoint' => $storage_settings['wasabi_url']
                        ]
                    );
                }
                try {
                    return Storage::disk($storage_settings['storage_setting'])->exists($path);
                } catch (\Throwable $th) {
                    return 0;
                }
            }
        } else {
            return 0;
        }
    }
}


// module price name
if (!function_exists('ModulePriceByName')) {
    function ModulePriceByName($module_name)
    {
        static $addons = [];
        static $resultArray = [];
        if (count($addons) == 0 && count($resultArray) == 0) {
            $addons = AddOnManager::all()->toArray();
            $resultArray = array_reduce($addons, function ($carry, $item) {
                // Check if both "module" and "name" keys exist in the current item
                if (isset($item['module'])) {
                    // Add a new key-value pair to the result array
                    $carry[$item['module']]['monthly_price'] = $item['monthly_price'];
                    $carry[$item['module']]['yearly_price'] = $item['yearly_price'];
                }
                return $carry;
            }, []);
        }

        $module = Module::find($module_name);
        $data = [];
        $data['monthly_price'] = 0;
        $data['yearly_price'] = 0;

        if (!empty($module)) {
            $path = $module->getPath() . '/module.json';
            $json = json_decode(file_get_contents($path), true);

            $data['monthly_price'] = (isset($json['monthly_price']) && !empty($json['monthly_price'])) ? $json['monthly_price'] : 0;
            $data['yearly_price'] = (isset($json['yearly_price']) && !empty($json['yearly_price'])) ? $json['yearly_price'] : 0;
        }

        if (isset($resultArray)) {
            $data['monthly_price'] = isset($resultArray[$module_name]['monthly_price']) ? $resultArray[$module_name]['monthly_price'] : $data['monthly_price'];
            $data['yearly_price'] = isset($resultArray[$module_name]['yearly_price']) ? $resultArray[$module_name]['yearly_price'] : $data['yearly_price'];
        }

        return $data;
    }
}

if (!function_exists('getshowModuleList')) {
    function getshowModuleList($status = false)
    {
        $all = Module::getOrdered();
        $list = [];
        foreach ($all as $module) {
            if (!isset($module->display) || $module->display) {
                array_push($list, $module->name);
            }
        }

        if (!in_array('Finance', $list)) {
            array_push($list, 'Finance');
        }

        return $list;
    }
}
if (!function_exists('sidebar_logo')) {
    function sidebar_logo()
    {
        $admin_settings = getSuperAdminAllSetting();
        if (\Auth::check() && (\Auth::user()->type != 'super admin')) {
            $company_settings = getAdminAllSetting();

            if ((isset($company_settings['cust_darklayout']) ? $company_settings['cust_darklayout'] : 'off') == 'on') {
                if (!empty($company_settings['logo_light'])) {
                    if (check_file($company_settings['logo_light'])) {
                        return $company_settings['logo_light'];
                    } else {
                        return 'storage/uploads/logo/logo-light.png';
                    }
                } else {
                    if (!empty($admin_settings['logo_light'])) {
                        if (check_file($admin_settings['logo_light'])) {
                            return $admin_settings['logo_light'];
                        } else {
                            return 'storage/uploads/logo/logo-light.png';
                        }
                    } else {
                        return 'storage/uploads/logo/logo-light.png';
                    }
                }
            } else {
                if (!empty($company_settings['logo_dark'])) {
                    if (check_file($company_settings['logo_dark'])) {
                        return $company_settings['logo_dark'];
                    } else {
                        return 'uploads/logo/logo_dark.png';
                    }
                } else {
                    if (!empty($admin_settings['logo_dark'])) {
                        if (check_file($admin_settings['logo_dark'])) {
                            return $admin_settings['logo_dark'];
                        } else {
                            return 'uploads/logo/logo_dark.png';
                        }
                    } else {
                        return 'uploads/logo/logo_dark.png';
                    }
                }
            }
        } else {
            if ((isset($admin_settings['cust_darklayout']) ? $admin_settings['cust_darklayout'] : 'off') == 'on') {
                if (!empty($admin_settings['logo_light'])) {
                    if (check_file($admin_settings['logo_light'])) {
                        return $admin_settings['logo_light'];
                    } else {
                        return 'storage/uploads/logo/logo-light.png';
                    }
                } else {
                    return 'storage/uploads/logo/logo-light.png';
                }
            } else {
                if (!empty($admin_settings['logo_dark'])) {
                    if (check_file($admin_settings['logo_dark'])) {
                        return $admin_settings['logo_dark'];
                    } else {
                        return 'uploads/logo/logo_dark.png';
                    }
                } else {
                    return 'uploads/logo/logo_dark.png';
                }
            }
        }
    }
}

if (!function_exists('light_logo')) {
    function light_logo()
    {
        if (\Auth::check()) {
            $company_settings = getAdminAllSetting();
            $logo_light = isset($company_settings['logo_light']) ? $company_settings['logo_light'] : 'storage/uploads/logo/logo-light.png';
        } else {
            $admin_settings = getSuperAdminAllSetting();
            $logo_light = isset($admin_settings['logo_light']) ? $admin_settings['logo_light'] : 'storage/uploads/logo/logo-light.png';
        }
        if (check_file($logo_light)) {
            return $logo_light;
        } else {
            return 'uploads/logo/logo_dark.png';
        }
    }
}

if (!function_exists('dark_logo')) {
    function dark_logo()
    {
        if (\Auth::check()) {
            $company_settings = getCompanyAllSetting();
            $logo_dark = isset($company_settings['logo_dark']) ? $company_settings['logo_dark'] : 'uploads/logo/logo_dark.png';
        } else {
            $admin_settings = getSuperAdminAllSetting();
            $logo_dark = isset($admin_settings['logo_dark']) ? $admin_settings['logo_dark'] : 'uploads/logo/logo_dark.png';
        }
        if (check_file($logo_dark)) {
            return $logo_dark;
        } else {
            return 'uploads/logo/logo_dark.png';
        }
    }
}

if (!function_exists('delete_file')) {
    function delete_file($path)
    {
        if (check_file($path)) {
            $storage_settings = getAdminAllSetting();
            if (isset($storage_settings['storage_setting'])) {
                if ($storage_settings['storage_setting'] == 'local') {
                    return \App\Services\StoredUpload::delete(is_string($path) ? $path : null);   // P1-SEC-28
                } else {
                    if ($storage_settings['storage_setting'] == 's3') {
                        config(
                            [
                                'filesystems.disks.s3.key' => $storage_settings['s3_key'],
                                'filesystems.disks.s3.secret' => $storage_settings['s3_secret'],
                                'filesystems.disks.s3.region' => $storage_settings['s3_region'],
                                'filesystems.disks.s3.bucket' => $storage_settings['s3_bucket'],
                                'filesystems.disks.s3.url' => $storage_settings['s3_url'],
                                'filesystems.disks.s3.endpoint' => $storage_settings['s3_endpoint'],
                            ]
                        );
                    } else if ($storage_settings['storage_setting'] == 'wasabi') { {
                            config(
                                [
                                    'filesystems.disks.wasabi.key' => $storage_settings['wasabi_key'],
                                    'filesystems.disks.wasabi.secret' => $storage_settings['wasabi_secret'],
                                    'filesystems.disks.wasabi.region' => $storage_settings['wasabi_region'],
                                    'filesystems.disks.wasabi.bucket' => $storage_settings['wasabi_bucket'],
                                    'filesystems.disks.wasabi.root' => $storage_settings['wasabi_root'],
                                    'filesystems.disks.wasabi.endpoint' => $storage_settings['wasabi_url']
                                ]
                            );
                        }
                        return Storage::disk($storage_settings['storage_setting'])->delete($path);
                    }
                }
            }
        }
    }
}

if (!function_exists('get_size')) {
    function get_size($url)
    {
        $url = str_replace(' ', '%20', $url);
        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
        curl_setopt($ch, CURLOPT_HEADER, TRUE);
        curl_setopt($ch, CURLOPT_NOBODY, TRUE);

        $data = curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);

        curl_close($ch);
        return $size;
    }
}

if (!function_exists('delete_folder')) {
    function delete_folder($path)
    {
        $storage_settings = getAdminAllSetting();
        if (isset($storage_settings['storage_setting'])) {

            if ($storage_settings['storage_setting'] == 'local') {
                if (is_dir(Storage::path($path))) {
                    return \File::deleteDirectory(Storage::path($path));
                }
            } else {
                if ($storage_settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $storage_settings['s3_key'],
                            'filesystems.disks.s3.secret' => $storage_settings['s3_secret'],
                            'filesystems.disks.s3.region' => $storage_settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $storage_settings['s3_bucket'],
                            'filesystems.disks.s3.url' => $storage_settings['s3_url'],
                            'filesystems.disks.s3.endpoint' => $storage_settings['s3_endpoint'],
                        ]
                    );
                } else if ($storage_settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $storage_settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $storage_settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $storage_settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $storage_settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.root' => $storage_settings['wasabi_root'],
                            'filesystems.disks.wasabi.endpoint' => $storage_settings['wasabi_url']
                        ]
                    );
                }
                return Storage::disk($storage_settings['storage_setting'])->deleteDirectory($path);
            }
        }
    }
}

if (!function_exists('delete_directory')) {
    function delete_directory($dir)
    {
        if (!file_exists($dir)) {
            return true;
        }

        if (!is_dir($dir)) {
            return unlink($dir);
        }

        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') {
                continue;
            }

            if (!delete_directory($dir . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }

        return rmdir($dir);
    }
}

if (!function_exists('getModuleList')) {
    function getModuleList()
    {
        $all = Module::getOrdered();
        $list = [];
        foreach ($all as $module) {
            array_push($list, $module->name);
        }
        return $list;
    }
}

if (!function_exists('default_currency_format_with_sym')) {

    function default_currency_format_with_sym($price, $store_id = null)
    {
        /* GAP-529. `getSuperAdminAllSetting()` DECLARES NO PARAMETERS, and PHP discards extra
           arguments to a user-defined function without a warning -- so this limb named a store and
           then formatted with the PLATFORM OPERATOR's symbol, separators and decimals. Measured:
           zero of the three live call sites pass a store id (both platform plan-price views and
           LandingPage's, all `($plan->price)` only), so the defect was LATENT, not live -- the
           first caller to use the parameter would have been silently answered by the operator's
           bag. `getAdminAllSetting($user_id, $store_id)` is the reader that really takes them, and
           `currency_format_with_sym()` -- this function's sibling, four lines of logic apart --
           already resolves its store branch exactly this way. The `else` limb is LEFT ALONE on
           purpose: with no store named this is the platform's *default* format, which is what the
           three callers want for a platform plan price, and changing it would move the figure on a
           live surface for no defect. `DefaultCurrencyFormatStoreBranchTest` pins both limbs
           behaviourally; `HelperCallArityTest` pins the CLASS -- no call anywhere in `app/` may
           pass more arguments than its helper declares, which is the defect rather than this one
           instance of it. */
        if (!empty($store_id)) {
            $company_settings = getAdminAllSetting(null, $store_id);
        } else {
            $company_settings = getSuperAdminAllSetting();
        }
        $symbol_position = 'pre';
        $currancy_symbol = '$';
        $format = '1';
        $number = explode('.', $price);
        $length = strlen(trim($number[0]));
        /* D-42.3, the same one default -- and this function had a SECOND defect of its own that
           routing through the shared resolver removes. Its `else` limb read
           `isset($company_settings['decimal_separator']) == 'dot'`: `isset()` is a bool, PHP casts
           the string side when comparing a bool with a string, and `'dot'` is truthy -- so that
           limb answered "dot whenever the row exists", ignoring the merchant's actual choice. A
           store that chose a comma decimal got a dot here and a comma from the other three
           formatters. Both limbs computed the same pair anyway, so the branch is gone with it. */
        [$decimal_separator, $thousand_separator] =
            \App\Support\Money\CurrencySeparators::charsFromSettings($company_settings);
        if (isset($company_settings['site_currency_symbol_position'])) {
            $symbol_position = $company_settings['site_currency_symbol_position'];
        }
        if (isset($company_settings['defult_currancy_symbol'])) {
            $currancy_symbol = $company_settings['defult_currancy_symbol'];
        }
        // GAP-290. One basis for all four readers -- App\Support\Money\CurrencyDecimals.
        // `isset()` was not enough: the value that actually reaches here is the EMPTY STRING,
        // which IS set and is a TypeError in number_format() -- a 500 on every priced surface.
        // The panel's own round-trip then turns '' into 0, dropping every price's minor units.
        $format = \App\Support\Money\CurrencyDecimals::fromSettings($company_settings);
        /* GAP-528. INITIALISED, AND COMPARED STRICTLY -- as `order_currency_format_with_sym`
           already did, which is why that one formatter was correct. The comparison here used to
           parenthesise `isset(...) && $currency_space` as its LEFT OPERAND, making it a BOOLEAN, so
           PHP cast the right-hand string and every non-empty value matched. MEASURED: a store that
           chose "without space" rendered a space on BOTH sides of the number, and only a store that
           had never saved the panel got none -- so the control did nothing in the one direction a
           merchant would ever set it for. */
        $currency_space = '';
        if (isset($company_settings['currency_space'])) {
            $currency_space = $company_settings['currency_space'];
        }
        if (isset($company_settings['site_currency_symbol_name'])) {
            $defult_currancy = $company_settings['defult_currancy'];
            $defult_currancy_symbol = $company_settings['defult_currancy_symbol'];
            $currancy_symbol = $company_settings['site_currency_symbol_name'] == 'symbol' ? $defult_currancy_symbol : $defult_currancy;
        }

        $currancy_symbol = \App\Support\Money\CurrencySymbol::clean($currancy_symbol); return ( // P1-SEC-80 round 4: whichever branch chose it, the symbol is cleaned where it is printed
            ($symbol_position == "pre") ? $currancy_symbol : '') . (($currency_space === 'withspace') ? ' ' : '')
            . number_format($price, $format, $decimal_separator, $thousand_separator) . (($currency_space === 'withspace') ? ' ' : '') .
            (($symbol_position == "post") ? $currancy_symbol : '');
    }
}

if (!function_exists('getProductActualPrice')) {
    function getProductActualPrice($product, $variant = null)
    {
        $store = getStoreById(getCurrentStore());
        $variantId = $variant->id ?? ($product->variant_id ?? 0);

        /*
         * `PRICE-002` / `GAP-186` — THE POS TILL HONOURS THE STORE-WIDE PRICE LIST.
         *
         * The two calls below pass a NON-EMPTY 4th arg (`$product->price` / `$product->sale_price`),
         * which bypasses `Product::ProductPrice()`'s price-list gate (`empty($price)`), so without
         * this the till would charge the base/sale price while the website charges the list price —
         * breaking `J18`'s rule that the same basket is the same money on every path. A till is a
         * walk-in sale with NO `auth('customers')` shopper, so SEGMENT pricing does not apply here;
         * it honours only the STORE-WIDE list (customer_group_id IS NULL). When one governs this
         * non-variant line, price it through the IDENTICAL engine path the website uses — no 4th-arg
         * override, `AUDIENCE_STORE_WIDE` to force store-wide and never a segment — so the till and
         * the site cannot diverge. OFF BY DEFAULT: with no store-wide list the two calls below run
         * exactly as before.
         */
        if ((int) $variantId === 0 && (int) ($product->variant_product ?? 0) === 0
            && \App\Support\Commerce\PriceListReader::storeWideApplies((int) $store->id, (int) $product->id)) {
            return Product::ProductPrice($store->slug, $product->id, 0, 0, Product::AUDIENCE_STORE_WIDE);
        }

        $price = Product::ProductPrice($store->slug, $product->id, $variantId, $product->price);
        $salePrice =  Product::ProductPrice($store->slug, $product->id, $variantId, $product->sale_price);

        if ($price && $salePrice) {
            return ($price > $salePrice) ? $salePrice : $price;
        }

        return $price ?: $salePrice;
    }
}

if (!function_exists('order_currency_format_with_sym')) {
    function order_currency_format_with_sym($price, $order_id)
    {
        $order = \App\Models\Order::find($order_id);

        if (empty($order)) {
            return $price; // fallback آمن لو الطلب مو موجود
        }

        $store_id = $order->store_id ?? getCurrentStore();
        $company_settings = getAdminAllSetting(null, $store_id);

        $symbol_position = 'pre';
        $format = '1';

        // ✅ الرمز الافتراضي البدائي (fallback لو ما لقينا شي تاني)
        $currancy_symbol = '$';

        $number = explode('.', (string) $price);
        $length = strlen(trim($number[0] ?? '0'));

        // نفس منطق الدالة الأصلية بالضبط (كلا الفرعين متطابقين، محافظين على نفس البنية)
        /* D-42.3, the same one default. Both limbs computed the identical pair here too. */
        [$decimal_separator, $thousand_separator] =
            \App\Support\Money\CurrencySeparators::charsFromSettings($company_settings);

        if (isset($company_settings['site_currency_symbol_position'])) {
            $symbol_position = $company_settings['site_currency_symbol_position'];
        }

        // ✅ التكييف الإجباري: الرمز الافتراضي أول شي نجيبه من إعداد المتجر الحالي (زي الأصلية)...
        if (isset($company_settings['defult_currancy_symbol'])) {
            $currancy_symbol = $company_settings['defult_currancy_symbol'];
        }

        // GAP-290. One basis for all four readers -- App\Support\Money\CurrencyDecimals.
        // `isset()` was not enough: the value that actually reaches here is the EMPTY STRING,
        // which IS set and is a TypeError in number_format() -- a 500 on every priced surface.
        // The panel's own round-trip then turns '' into 0, dropping every price's minor units.
        $format = \App\Support\Money\CurrencyDecimals::fromSettings($company_settings);

        $currency_space = '';
        if (isset($company_settings['currency_space'])) {
            $currency_space = $company_settings['currency_space'];
        }

        // ✅ نفس منطق "رمز أو اسم" بالأصلية، بس معتمدين على قيم المتجر الحالية لتحديد "أي واحد يُعرض" (رمز أو اسم)
        // بينما "شو هي العملة نفسها" رح تصير محسومة بالخطوة اللي بعدها من الطلب مباشرة
        $use_symbol_not_name = true; // افتراضي: نعرض الرمز
        if (isset($company_settings['site_currency_symbol_name'])) {
            $use_symbol_not_name = ($company_settings['site_currency_symbol_name'] == 'symbol');
        }

        // ✅✅ التكييف الجوهري: إذا الطلب عنده Snapshot محفوظ لعملته (currency_symbol / currency_code)،
        // بنفضّله دايمًا على إعداد المتجر الحالي — هاد يلي بيحمي الطلبات المكتملة من التغيّر
        if (!empty($order->currency_symbol) || !empty($order->currency_code)) {
            $currancy_symbol = $use_symbol_not_name
                ? ($order->currency_symbol ?? $currancy_symbol)
                : ($order->currency_code ?? $currancy_symbol);
        } elseif (isset($company_settings['site_currency_symbol_name'])) {
            // ما في Snapshot بالطلب (حالة نادرة/قديمة) → نرجع لسلوك الدالة الأصلية بالكامل
            $defult_currancy = $company_settings['defult_currancy'] ?? '';
            $defult_currancy_symbol = $company_settings['defult_currancy_symbol'] ?? '$';
            $currancy_symbol = $use_symbol_not_name ? $defult_currancy_symbol : $defult_currancy;
        }

        $currancy_symbol = \App\Support\Money\CurrencySymbol::clean($currancy_symbol); return ( // P1-SEC-80 round 4: the order's snapshot of the symbol is a stored value too
            ($symbol_position == "pre") ? $currancy_symbol : '') . (($currency_space === 'withspace') ? ' ' : '')
            . number_format((float) $price, (int) $format, $decimal_separator, $thousand_separator) . (($currency_space === 'withspace') ? ' ' : '') .
            (($symbol_position == "post") ? $currancy_symbol : '');
    }
}
if (!function_exists('bulkDeleteCloneCheckboxColumn')) {
    function bulkDeleteCloneCheckboxColumn()
    {
        // Initialize an array to hold the columns
        $columns = null;

        // Check if the BulkDelete module is active
        if (module_is_active('BulkDelete')) {
            /*
             * `ss-col-locked` IS LOAD-BEARING, and it is here because P2-03-1's
             * column-visibility menu broke bulk delete without it. Found by independent review
             * of that change and then reproduced in the running application.
             *
             * This column's `title` is MARKUP ONLY -- a bare select-all checkbox. Buttons 1.3.1
             * builds each menu entry's label by stripping tags from `sTitle`
             * (`buttons.colVis.min.js`, `_columnText`), so the label came out as the empty
             * string and the menu's first entry was a blank row.
             *
             * MEASURED, with BulkDelete enabled on the dev instance through the production
             * loader (the premise matters: with no `add_on_managers` row this column does not
             * exist at all, which is why the slice's own browser checks never saw it):
             *
             *     menu entries        "", "Name", "Category", ... (11, one of them blank)
             *     blank entry's box   146 x 0 px, its <a> 0 x 0   -- NOT mouse-clickable
             *     tabindex            "0"                        -- but FOCUSABLE
             *     activate it         .select-row 10 -> 0, #select-all gone
             *     reload              still 0   (stateSave, stateDuration 0, no expiry)
             *     Reset button        still 0   (Reset clears the SEARCH, not visibility)
             *     reload after Reset  still 0
             *
             * So bulk delete became permanently unusable, and the only control that undoes it
             * is an invisible zero-height item a pointer cannot reach -- reachable by keyboard
             * alone, where it is also an unnamed focus stop that did not exist before the menu
             * did. Locking the column removes the entry and the focus stop together.
             *
             * The empty `title` is left as it is: the blank HEADER CELL predates this and
             * changing what that cell renders is a different change with different callers.
             */
            /*
             * P2.5-ORD-3. BOTH CHECKBOXES HAVE A NAME NOW, AND NEITHER HAD ONE BEFORE.
             *
             * The heading was the bare markup `<input type="checkbox" id="select-all">` and each
             * row cell the bare `<input type="checkbox" class="select-row" value="...">`: no
             * `<label>`, no `aria-label`, no `title`. And there is no header text to fall back on,
             * because the heading cell contains nothing but the input -- `store-syria-ds.js`
             * records that as a known fact ("An empty heading -- the select-all column -- gets an
             * empty label rather than none"). So a screen-reader user moving down an order list
             * heard "checkbox, not checked" once per row with nothing saying which order each one
             * selected, and the select-all was announced with no name at all.
             *
             * THE CONTROL THESE FEED IS BULK DELETE, which destroys records irreversibly. At
             * 390px the row checkbox is also the only field in the stacked mobile card with no
             * visible caption, so it is unlabelled for a sighted merchant too.
             *
             * THIS COLUMN IS ON EVERY ADMIN TABLE, so the two strings below are 67 tables wide.
             * They are `__()` because the admin is bilingual: a hard-coded English name is the
             * same defect in Arabic.
             *
             * THE ROW NAME USES `this.id` AND NOTHING ELSE, deliberately. The name is built by
             * concatenating into an HTML attribute inside a JS string, so any row field that a
             * SHOPPER writes -- a customer's name, an order reference -- would be an attribute
             * injection on the merchant's own origin. `id` is the integer primary key, written by
             * the database.
             *
             * TWO LAYERS, FOR TWO DIFFERENT CONTEXTS, AND THE FIRST DRAFT HAD ONLY ONE.
             * `json_encode` protects the JS SOURCE: `JSON_HEX_APOS` stops the string ending the
             * PHP single-quoted JS literal. It does NOT protect the HTML ATTRIBUTE the value is
             * then concatenated into, and an earlier version of this comment claimed it did --
             * `JSON_HEX_QUOT` emits the JS escape `\u0022`, so at RUNTIME the string holds a
             * literal `"`, which closes `aria-label="`. A `Select row` translation of
             * `x" onfocus="alert(1)" tabindex="0` would have rendered an event handler on an
             * input, on the merchant admin origin, on all 67 tables that carry this column.
             * Found by the tenant/authz review of this change.
             *
             * `e()` is therefore applied FIRST, for the attribute, and the JSON flags after, for
             * the JS literal. The browser decodes `&quot;` back when it reads the accessible
             * name, so the announced text is unchanged.
             *
             * REACHABILITY, measured rather than assumed: only a writer of
             * `resources/lang/<locale>.json` can put that string there, which is
             * `LanguageController::storeLanguageData()` (`file_put_contents`, no escaping) behind
             * `isAbleTo('Create Language')`. That permission is in `$superadminNewPermission`
             * (Utility.php:3318) and NOT in `$companyNewPermission`, and it is denylisted in
             * `config/superadminaccess.php:9`, which `RolePolicy::isGrantableBy()` enforces on the
             * WRITE path. So no merchant or staff principal can reach it; it takes a deliberate
             * operator action. Hardening, not a live hole -- but a comment asserting a control
             * that does not exist is the thing this project refuses.
             */
            $ssSelectAllLabel = __('Select all rows');
            $ssSelectRowLabel = json_encode(
                e(__('Select row')),
                JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
            );

            return Column::computed('checkbox')
                ->title('<input type="checkbox" id="select-all" aria-label="'
                    . e($ssSelectAllLabel) . '">')
                ->orderable(false)
                ->exportable(false)
                ->printable(false)
                ->addClass('text-left ss-col-locked')
                ->render('function() {
                    return \'<input type="checkbox" class="select-row" aria-label="\' + '
                    . $ssSelectRowLabel . ' + \' \' + this.id + \'" value="\' + this.id + \'">\';
                }');
        }

        return $columns; // Return the array of columns
    }
}

if (!function_exists('bulkDeleteForm')) {
    function bulkDeleteForm($type, $dataTableId)
    {
        return [
            'text' => '<i class="ti ti-trash" data-bs-toggle="tooltip" title="' . __("Bulk Delete") . '" data-bs-original-title="' . __("Bulk Delete") . '"></i>',
            /*
             * THE NAME GOES ON THE BUTTON, NOT ON THE ICON INSIDE IT.
             *
             * `text` above puts the tooltip on an `i` element, so the BUTTON -- the thing that is
             * focusable and clickable -- has no accessible name of its own: measured on the
             * running admin as `a.btn.btn-light-danger.bulk-delete` with no name, on /customer and
             * /order. And `drawCallback` below constructs a Bootstrap `Tooltip` for every
             * `[data-bs-toggle=tooltip]` on each draw, which MOVES `title` into
             * `data-bs-original-title` and leaves `title` empty -- so even the icon's own name is
             * gone a moment after it is written.
             *
             * `init`, NOT `attr`, AND THAT IS MEASURED. `attr` is DataTables Buttons' documented
             * hook for attributes on the generated element and this build IGNORES IT: with
             * `'attr' => ['aria-label' => ...]` the option really is in the page's config --
             * grepped out of the live HTML -- and the rendered `a.bulk-delete` still had no
             * `aria-label`. `init` is called with the node after it is built, and this file
             * already proves raw function strings survive serialisation, because `action` below
             * is one and it works.
             */
            'init' => "function(dt, node, config) {
                node.attr('aria-label', " . json_encode(__('Bulk Delete')) . ");
            }",
            'className' => 'btn btn-light-danger bulk-delete',
            'action' => "function(e, dt, button, config) {
                bulkDelete('{$type}','{$dataTableId}');
            }"
        ];
    }
}

if (!function_exists('getSideMenu')) {
    function getSideMenu()
    {
        $user = auth()->user();
        $menu = new \App\Classes\Menu($user);

        /*
         * ONE OPERATOR TEST FOR BOTH DECISIONS. This line was `$user->type == 'super admin'`
         * while the gate below went through `UserPolicy::isOperator()`, so a row typed
         * 'Super Admin' took the MERCHANT row set and then had the gate waved for it -- the two
         * comparisons disagreeing about who the operator is, which is the pattern P1-SEC-11
         * exists to end. Found by the independent review. Narrowing both to the helper is the
         * safe direction: the helper is what every other gate in this phase asks.
         */
        $isOperator = \App\Policies\UserPolicy::isOperator($user);

        if ($isOperator) {
            if (module_is_active('SidebarCustomization') && Schema::hasTable('side_menus_option')) {
                $sortedModules = SideMenuOption::where('type', 'super admin')->orderBy('order')->get();
                if ($sortedModules->isEmpty()) {
                    event(new \App\Events\SuperAdminMenuEvent($menu));
                    return generateMenu($menu->menu, null);
                }
            }else{
                event(new \App\Events\SuperAdminMenuEvent($menu));
                return generateMenu($menu->menu, null);
            }
        } else {
            $sideMenuItems = collect();
            if (module_is_active('SidebarCustomization') && Schema::hasTable('side_menus_option')) {
                $sideMenuItems = SideMenuOption::where('type', 'admin')->where('created_by', 0)->where('store_id', null)->orderBy('order')->get();
                $MenuItems = SideMenuOption::where('type', 'admin')->where('created_by', $user->id)->where('store_id', $user->current_store)->orderBy('order')->get();

                if (!$MenuItems->isEmpty()) {
                    $sideMenuItems = $sideMenuItems->merge($MenuItems)->sortBy('order');
                }
                $customOrder = SideMenuOrder::whereIn('menu_id', $sideMenuItems->pluck('id'))
                    ->where('created_by', $user->id)
                    ->where('store_id', $user->current_store)
                    ->get();

                $orderMap = $customOrder->pluck('order', 'menu_id')->toArray();
                $sortedModules = $sideMenuItems->sortBy(function ($module) use ($orderMap) {
                    return isset($orderMap[$module->id]) ? $orderMap[$module->id] : $module->order;
                });

            }

            if ($sideMenuItems->isEmpty()) {
                event(new \App\Events\CompanyMenuEvent($menu));
                return generateMenu($menu->menu, null);
            }
        }
        /*
         * P2-SEC-F4. THE GATE THIS PATH NEVER HAD.
         *
         * `$menu->menu[]` below bypasses `App\Classes\Menu::add()`, which is the only place
         * module entitlement and permission are checked for the navigation, and the two keys the
         * row carries to say what it needs -- `module` and `permission` -- are structurally
         * always null, because `side_menus_option` HAS NEITHER COLUMN. See the `Menu::$denied`
         * docblock for that measurement. So the platform-authored rows (`created_by = 0`,
         * `store_id = null`, selected at :2270) rendered for EVERY merchant and every staff
         * member, whatever they hold and whatever their plan includes.
         *
         * The gate is recovered from the listeners rather than from a schema change. They are the
         * authoritative `name => [module, permission]` map, `Menu::add()` already applies the
         * decision, and `Menu::$denied` now records the refusals -- so a database row naming one
         * of those entries honours the same answer. A row naming something the listeners do not
         * know (a merchant's own external link) has no permission to apply and is governed by the
         * route-existence check in `generateSideMenu()` instead; that is a real limit of this
         * approach and is stated in the ledger rather than papered over.
         *
         * THE OPERATOR LIMB IS FIRST, which is this codebase's rule (the skill's §1, and
         * FinancePermission records the reverse ordering causing a lockout). It is also what
         * makes this change zero-regression for the principal who OWNS this screen: the operator
         * configures the custom sidebar, holds no merchant role, and a permission with no row
         * can be held by nobody -- so enforcing against them is a lockout, not a tightening. The
         * finding's stated harm is "renders for every merchant", and merchants and staff are
         * where this now bites.
         */
        /*
         * BUILT ONLY FOR THE PRINCIPAL THAT CONSULTS IT. The operator short-circuits the gate
         * below, so firing the event for them paid for every module listener's
         * `module_is_active()` and `isAbleTo()` calls to produce a map nothing reads -- and the
         * operator is the principal most likely to be on this code path. Found by the
         * independent review.
         */
        $gate = null;

        if (! $isOperator) {
            $gate = new \App\Classes\Menu($user);
            event(new \App\Events\CompanyMenuEvent($gate));
        }

        foreach ($sortedModules as $item) {
            if (isset($item->is_enable) && $item->is_enable == 'on') {
                $row = [
                    'id' => $item->id,
                    'category' => $item->category,
                    'title' => $item->title,
                    'icon' => $item->icon,
                    'name' => $item->name,
                    'parent' => $item->parent_id,
                    'order' => isset($orderMap[$item->id]) ? $orderMap[$item->id] : $item->order,
                    'link_type' => $item->link_type ?? null,
                    'route' => $item->link,
                    'module' => $item->module ?? null,
                    'window_type' => $item->window_type ?? null,
                    'is_enable' => $item->is_enable ?? null,
                    'permission' => $item->permission ?? null,
                ];

                if ($gate !== null && ! sideMenuRowIsPermitted($row, $gate)) {
                    continue;
                }

                $menu->menu[] = $row;
            }
        }
        return generateSideMenu($menu->menu, null);
    }
}

if (!function_exists('sideMenuRowIsPermitted')) {
    /**
     * P2-SEC-F4. Is this `side_menus_option` row one the caller is entitled to see?
     *
     * TWO INDEPENDENT QUESTIONS, because the row can answer only one of them today:
     *
     * 1. THE ROW'S OWN COLUMNS, applied when a deployment actually has them. Today it does not
     *    -- neither the migration nor the production dump defines `module` or `permission` -- so
     *    this limb is inert and exists so that adding the columns later makes the row's own
     *    declaration authoritative without another change here. `Menu::permits()` is reused
     *    rather than re-spelled.
     *
     * 2. THE LISTENER'S DECISION FOR THAT NAME, which is what actually gates anything today.
     *    `$gate->denied` holds the names the listeners offered and the gate refused for THIS
     *    user -- a module their plan omits, or a permission their role lacks. A row naming one
     *    of them is refused here for the same reason.
     *
     * A name the listeners never offered is NOT refused: there is no permission on record for it
     * and inventing one would hide a merchant's own custom links. `generateSideMenu()`'s
     * route-existence check covers the module half of that case, since an inactive module
     * registers no routes.
     */
    function sideMenuRowIsPermitted(array $row, \App\Classes\Menu $gate): bool
    {
        // Limb 1 -- only ask when the row actually declares something.
        if (! empty($row['module']) || ! empty($row['permission'])) {
            if (! $gate->permits($row)) {
                return false;
            }
        }

        // Limb 2 -- the listeners' answer for this name.
        if (! empty($row['name']) && isset($gate->denied[$row['name']])) {
            return false;
        }

        return true;
    }
}
if (!function_exists('sideMenuIconSlug')) {
    /**
     * P2-SEC-F5. `icon` is a database-sourced string interpolated INSIDE a class attribute
     * (`class="ti ti-<icon>"`), so escaping alone is the weaker control: an allowlist is exact
     * here because the value is a Tabler icon slug and nothing else. Every icon in the restored
     * production dump and in both seeders matches `[a-z0-9-]+` (`home`, `layout-2`,
     * `message-circle`, `user`, `settings`), so this changes no shipping row.
     */
    function sideMenuIconSlug($icon): string
    {
        return preg_replace('/[^A-Za-z0-9-]/', '', (string) $icon) ?? '';
    }
}

if (!function_exists('sideMenuHref')) {
    /**
     * P2-SEC-F4 / F5. Resolve a `side_menus_option` row's href, or NULL to drop the row.
     *
     * NULL means "this row names something that is not there", which is how a path whose table
     * has no `module` column still enforces module entitlement: an add-on registers its routes
     * only when `add_on_managers` holds its row, so `Route::has()` is a true reading of whether
     * the module is active. Dropping the row is also strictly safer than the old behaviour,
     * which called `route()` on the unregistered name and threw from inside the sidebar.
     *
     * The returned string is escaped by the CALLER with `e()`; what is checked here is the
     * SCHEME, which escaping does not address -- `javascript:alert(1)` survives
     * htmlspecialchars intact and still runs on click. `link_type = 'external'` is the one
     * branch whose value is a free-text URL, and the module's own form offers `http://` and
     * `https://` only (SideMenuOption::$hrefs), so anything else is outside what the UI can
     * produce.
     */
    function sideMenuHref(array $item): ?string
    {
        if (! isset($item['link_type'])) {
            return '#!';
        }

        switch ($item['link_type']) {
            case 'internal':
                // Unchanged, including the vendored oddity that the ternary's condition is
                // always true because the concatenation always contains '/'. `url()` returns an
                // application URL, so there is no scheme to validate.
                return !empty((env('APP_URL')) . '/' . $item['route']) ? url((env('APP_URL')) . '/' . $item['route']) : '#';

            case 'external':
                if (! isset($item['route'])) {
                    return '#';
                }

                $routeData = json_decode($item['route'], true);

                if (! isset($routeData['href'][0]) || ! isset($routeData['type'][0])) {
                    return '#';
                }

                $candidate = (string) $routeData['href'][0] . (string) $routeData['type'][0];

                return sideMenuSafeExternalUrl($candidate);

            case 'hash':
                // `link` is not a key this array carries -- `getSideMenu()` maps the column to
                // 'route' -- so this has always resolved to '#'. Left exactly as it was: making
                // it read 'route' would turn a dead branch into a live one, which is a behaviour
                // change this security fix has no business making.
                return '#' . (isset($item['link']) ? $item['link'] : '');

            case 'route':
                if (empty($item['route'])) {
                    return '#';
                }

                if (! \Illuminate\Support\Facades\Route::has($item['route'])) {
                    return null;
                }

                return route($item['route']);
        }

        return '#!';
    }
}

if (!function_exists('sideMenuSafeExternalUrl')) {
    /**
     * P2-SEC-F5. An http(s) URL, or '#'.
     *
     * Deliberately an ALLOWLIST of two schemes rather than a denylist of `javascript:` and
     * `data:`, because a denylist loses to whitespace and entity tricks
     * (`java\tscript:`, `JaVaScRiPt:`) that browsers still honour. A protocol-relative `//host`
     * is also refused: it is not something the module's form can produce, and it silently
     * inherits the page's scheme.
     */
    function sideMenuSafeExternalUrl(string $candidate): string
    {
        $scheme = strtolower((string) parse_url(trim($candidate), PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $candidate : '#';
    }
}

if (!function_exists('generateSideMenu')) {
    function generateSideMenu($menuItems, $parent = null, $level = 0)
    {
        $html = '';
        $filteredItems = array_filter($menuItems, function ($item) use ($parent) {
            return $item['parent'] == $parent;
        });
        usort($filteredItems, function ($a, $b) {
            return $a['order'] - $b['order'];
        });
        foreach ($filteredItems as $item) {
            if (isset($item['is_enable']) && $item['is_enable'] == 'on') {
                if ($item['name'] == 'mobilescreensetting' && config('platform.is_mobile') != 'yes') {
                    continue;
                }
                /*
                 * P2-SEC-F4 (module entitlement) and P2-SEC-F5 (output escaping).
                 *
                 * RESOLVED BEFORE ANY MARKUP IS EMITTED, and that ordering is load-bearing. The
                 * first version of this change resolved the href after the opening `<li>` and
                 * `continue`d on a drop, which left a DANGLING UNCLOSED `<li>` in the sidebar for
                 * every dropped row -- caught by
                 * CustomSidebarAuthorizationTest::test_a_row_naming_an_unregistered_route_is_dropped_instead_of_throwing,
                 * which asserts the whole output is empty rather than merely that the link is
                 * absent. A `window_type` of `iframe` can also drop a row, so it is resolved here
                 * too.
                 *
                 * `sideMenuHref()` returns null to mean SKIP THIS ROW, which is how module
                 * entitlement is enforced for a path whose table carries no `module` column: an
                 * add-on's provider is registered only when `add_on_managers` holds a row for it
                 * (PackageServiceProvider::loadDynamicAddons), so an inactive module registers no
                 * routes and `Route::has()` answers false for every row pointing at one.
                 *
                 * That also closes an availability defect, not only a disclosure one. The old
                 * line was `route($item['route'])`, and `route()` THROWS RouteNotFoundException
                 * for a name that is not registered -- from inside the sidebar, which every admin
                 * page renders. Live production data holds rows naming `preorders.index`
                 * (PreOrder) and `additionalcustomfields.index` (AdditionalCustomFields), so
                 * turning either module off served HTTP 500 on every admin screen. Those row
                 * values were read from the database dump committed to `main` -- the P1-SEC-40 /
                 * #120 incident artifact, deliberately absent from this branch -- so the claim is
                 * recorded here rather than resting on a file this branch can point at.
                 */
                $href = sideMenuHref($item);

                $target = '';
                if (isset($item['window_type'])) {
                    switch ($item['window_type']) {
                        case 'same_window':
                            $target = '';
                            break;

                        case 'new_window':
                            $target = ' target="_blank"';
                            break;

                        case 'iframe':
                            /*
                             * P2-SEC-F5, SECOND PASS. This branch used to run AFTER
                             * `sideMenuHref()` and OVERWRITE its answer, which quietly undid
                             * both controls for an iframe row: a row naming an unregistered
                             * route was resurrected instead of dropped, and an `external` row's
                             * scheme never reached `sideMenuSafeExternalUrl()`. Found by the
                             * independent tenant/authz review of the first commit.
                             *
                             * `$href === null` is therefore honoured FIRST -- a row the
                             * resolvers already refused stays refused, whatever its
                             * `window_type`. Only then is the wrapper substituted, and only if
                             * the wrapper route itself exists.
                             *
                             * The wrapper page embeds the row's own link as the frame `src`
                             * (SidebarCustomization's super-admin/iframe.blade.php), so the
                             * allowlist has to hold for the EMBEDDED url too, not just for the
                             * wrapper uri. An iframe row whose link is not http(s) is dropped.
                             */
                            if ($href === null) {
                                break;
                            }

                            if (! \Illuminate\Support\Facades\Route::has('sidemenubuilder.iframe')
                                || sideMenuSafeExternalUrl((string) $href) === '#') {
                                $href = null;
                                break;
                            }

                            $href = route("sidemenubuilder.iframe", $item['id']);
                            break;
                    }
                }

                if ($href === null) {
                    continue;
                }

                /*
                 * P2-SEC-F4, THIRD PASS: RENDER THE CHILDREN FIRST, THEN DECIDE ON THE ARROW.
                 *
                 * This was `hasChildren($menuItems, $item['name'])`, which asks whether any ROW
                 * names this one as its parent -- a question answered before the per-row drops
                 * in this same loop. So a parent whose every child was dropped by the
                 * route-existence check still rendered a `.dash-arrow` and an empty
                 * `<ul class="dash-submenu">` holding nothing but the two collapse buttons. The
                 * concrete case is the one this change's own docblock cites: with PreOrder
                 * uninstalled, the `preorder` parent has `route => ''` (so it resolves to '#'
                 * and is kept) while both its children are dropped.
                 *
                 * That is the empty-submenu-with-an-arrow defect P2-01-10 removed from the
                 * listener-fed path, reintroduced here by the drop. Found by the independent
                 * review, not by the tests -- so a test for it is added in the same change.
                 *
                 * Recursing first costs nothing: the recursion ran anyway whenever there WERE
                 * children, and it is skipped entirely when `hasChildren` says there are none.
                 */
                $childHtml = hasChildren($menuItems, $item['name'])
                    ? generateSideMenu($menuItems, $item['name'], $level + 1)
                    : '';

                $hasChildren = $childHtml !== '';

                if ($item['parent'] == null) {
                    $html .= '<li class="dash-item dash-hasmenu">';
                } else {
                    $html .= '<li class="dash-item sub-menu-lnk">';
                }
                $marginLeft = 10 * $level;

                $html .= '<a href="' . e($href) . '" class="dash-link" ' . $target . '>';
                if ($item['parent'] == null) {
                    $html .= ' <span class="dash-micon"><i class="ti ti-' . sideMenuIconSlug($item['icon'] ?? '') . '"></i></span>
                    <span class="dash-mtext">';
                }
                /*
                 * P2-SEC-F5. `__($item['title'])` was interpolated raw. `title` is a
                 * database-sourced, operator- and merchant-editable string
                 * (SidebarCustomization's SideMenuController and Company\SettingsController both
                 * write it), and `__()` returns its INPUT unchanged when the key misses -- which
                 * it does for every custom title -- so the row's bytes reached the document. The
                 * platform-level rows are authored by the operator and render inside every
                 * merchant's admin chrome, which is the stored-XSS shape. `generateMenu()`, the
                 * listener-fed sibling this phase converted, already escapes.
                 */
                $html .= e(__($item['title'])) . '</span>';
                $buttonHtml = '<div class="d-flex justify-content-between"><div><button type="button" class="collepse-menu-buttons collepse-btn-back btn btn-sm btn-secondary"><i class="ti ti-arrow-back"></i></button></div>
                <div><button type="button" class="collepse-menu-buttons collepse-btn-close btn btn-sm btn-danger"><i class="ti ti-x"></i></button></div></div>';

                if ($hasChildren) {
                    $html .= ' </a><span class="dash-arrow"> <i data-feather="chevron-right"></i> </span>';
                    $html .= '<ul class="dash-submenu sub-menu-dropdown">';
                    $html .= $buttonHtml;
                    $html .= $childHtml;
                    $html .= '</ul>';
                } else {
                    $html .= '</a>';
                }
                $html .= '</li>';
            }
        }
        return $html;
    }
}

// Function to recursively create and set permissions for each directory in the path
if (!function_exists('createAndSetPermissionsRecursively')) {
    function createAndSetPermissionsRecursively($path, $disk) {
        $segments = explode('/', $path);
        $currentPath = '';

        foreach ($segments as $segment) {
            $currentPath .= ($currentPath ? '/' : '') . $segment;

            if (!\Storage::disk($disk)->exists($currentPath)) {
                $oldUmask = umask(0);
                \Storage::disk($disk)->makeDirectory($currentPath, 0777, true);
                umask($oldUmask);
            }

            if (function_exists('chmod')) {
                $fullPath = \Storage::disk($disk)->path($currentPath);
                @chmod($fullPath, 0777); // Set permissions to the current directory
            }
        }
    }
}

if (! function_exists('buildDataTableColumn')) {
    function buildDataTableColumn(array $columnConfig, $action = true)
    {
        $columns = [];

        /*
         * Always add the ID column (hidden) -- and LOCKED out of the column-visibility menu
         * (P2-03-1). It is hidden on purpose: it is the raw primary key, it is not what a
         * merchant identifies a record by (that is `product_order_id` on an order, the name on
         * a product), and the menu offered it as "Id" with no indication of what un-hiding it
         * would put on screen. Measured: before this, the menu listed eleven entries and the
         * first was that column.
         */
        $columns[] = Column::make('id')
            ->searchable(false)
            ->visible(false)
            ->exportable(false)
            ->printable(false)
            ->addClass('ss-col-locked');

        $deleteColumn = bulkDeleteCloneCheckboxColumn();
        if ($deleteColumn) {
           $columns[] = $deleteColumn;
        }
        // Add the configured columns
        foreach ($columnConfig as $name => $options) {
            if (is_numeric($name) && is_string($options)) {
                // Simple column definition: just the name
                $columns[] = Column::make($options)
                    ->title(__(ucfirst($options)));
            } else {
                // Advanced column definition with options
                $column = Column::make($name)
                    ->title(__(isset($options['title']) ? $options['title'] : ucfirst($name)));

                // Apply additional options
                if (isset($options['data'])) {
                    $column->data($options['data']);
                }

                if (isset($options['name'])) {
                    $column->name($options['name']);
                }

                if (isset($options['searchable']) && $options['searchable'] === false) {
                    $column->searchable(false);
                }

                if (isset($options['sortable']) && $options['sortable'] === false) {
                    $column->sortable(false);
                }

                if (isset($options['orderable']) && $options['orderable'] === false) {
                    $column->orderable(false);
                }

                if (isset($options['printable']) && $options['printable'] === false) {
                    $column->printable(false);
                }

                if (isset($options['width'])) {
                    $column->width($options['width']);
                }

                if (isset($options['addClass'])) {
                    $column->addClass($options['addClass']);
                }

                $columns[] = $column;
            }
        }

        // Add the action column
        if ($action) {
            /*
             * TWO CLASSES, TWO DIFFERENT JOBS -- and they are deliberately not one class.
             *
             * `ss-col-locked` KEEPS THIS COLUMN OUT OF THE COLUMN-VISIBILITY MENU. The menu's
             * `columns` selector is `:not(.ss-col-locked)`. A merchant who hid the actions
             * column would be left unable to act on any row, with the control that would bring
             * it back sitting in a menu they have no reason to reopen.
             *
             * `ss-col-pinned` STICKS IT TO THE TRAILING EDGE of the scroll (P2-03-1), so Edit
             * and Delete are reachable without dragging the table sideways. Measured at 390px:
             * 848 of the Arabic table's 1168 pixels are off-screen, 930 of the English table's
             * 1250 -- and with this class removed, a real click on Edit at the table's starting
             * scroll position navigated nowhere in all eight configurations, 1440px included.
             * `inset-inline-end` means the trailing edge is the right in English and the left
             * in Arabic with no second rule; the styling, and why the pinned cell's background
             * is a custom property carrying a copy of a vendored colour rather than a design
             * token, are in `public/css/store-syria-ds.css`.
             *
             * The hidden `id` column above is locked but NOT pinned: it is never rendered, so
             * pinning it would stick nothing to anything.
             */
            $columns[] = Column::computed('action')
                ->exportable(false)
                ->printable(false)
                ->width(60)
                ->title(__('Action'))->addClass('text-center ss-col-locked ss-col-pinned');
        }

        return $columns;
    }
}

if (! function_exists('buildDataTable')) {
    /**
     * P2-06-11 -- what a merchant sees when a list has nothing in it.
     *
     * THE GAP WAS MEASURED IN A BROWSER, not inferred. `buildDataTable()` already passed a
     * `language` array -- paginate, lengthMenu, searchPlaceholder, search, info -- and omitted
     * exactly the two keys that matter when a list is empty, so every one of the 67 tables fell
     * back to DataTables' own defaults. Read off a live page, those were identical in both
     * languages:
     *
     *     EN  emptyTable "No data available in table"  zeroRecords "No matching records found"
     *     AR  emptyTable "No data available in table"  zeroRecords "No matching records found"
     *
     * Two defects in one omission: the message says only that there is nothing, and on a
     * bilingual admin it was never translated.
     *
     * THE TWO CASES ARE DELIBERATELY DIFFERENT MESSAGES, and that is the whole design rather than
     * a nicety. `emptyTable` means the table holds nothing at all; `zeroRecords` means a search or
     * filter matched nothing. Telling a merchant with nine hundred products and a filter applied
     * to "add your first product" is worse than saying nothing -- it reads as "your catalogue is
     * gone". So the filtered message points at the way OUT, and a test forbids it from ever
     * suggesting a record be created.
     *
     * BOTH KEYS MUST BE SET, AND THE REASON IS A FALLBACK IN DATATABLES CORE. Setting only
     * `zeroRecords` does not leave `emptyTable` at the English default -- core copies one onto
     * the other for backwards compatibility:
     *
     *     if (!a.sEmptyTable && d && "No data available in table" === b.sEmptyTable)
     *         M(a, a, "sZeroRecords", "sEmptyTable")
     *
     * So an empty list would show the FILTERED message -- "Nothing matches your search or
     * filters. Clear them to see everything again." -- to a merchant who has no filters and no
     * records, which is the confusing inverse of the defect this fixes. Measured by removing the
     * key and reading the rendered cell. Which key renders was also measured rather than assumed,
     * with sentinel strings: `/coupon` (0 rows total) renders `emptyTable`, and `/product` with a
     * non-matching search (51 total, 0 shown) renders `zeroRecords`.
     *
     * KEYED ON THE TABLE ID because `buildDataTable()` is generic and knows nothing else about
     * the screen. A mapped list is named; anything unmapped still gets a usable message rather
     * than the English default, which is the property that matters for the 60-odd tables not
     * listed here (including the vendored ones, which this reaches without touching
     * `packages/workdo/`).
     *
     * @return array{emptyTable: string, zeroRecords: string}
     */
    function dataTableEmptyState(string $tableId): array
    {
        /* THE ICON IS PART OF THE MESSAGE, so it is chosen per list for what the list HOLDS --
           a package for products, a receipt for orders, people for customers. A single generic
           glyph on every screen would be decoration; these are the semantics the directive asks
           for. Each is `aria-hidden` when rendered, because the title says the same thing and a
           screen reader should not hear it twice. */
        $known = [
            'product-table'  => ['ti-package',  __('No products yet'), __('Add your first product with the button above.')],
            'order-table'    => ['ti-receipt',  __('No orders yet'), __('Orders appear here as soon as a customer buys something.')],
            'customer-table' => ['ti-users',    __('No customers yet'), __('Customers appear here once someone registers or places an order.')],
            'category-table' => ['ti-category', __('No categories yet'), __('Add a category to group your products.')],
            'coupon-table'   => ['ti-ticket',   __('No coupons yet'), __('Create a coupon to offer a discount.')],
        ];

        [$icon, $title, $hint] = $known[$tableId] ?? [
            'ti-inbox',
            __('Nothing here yet'),
            __('Items appear here once you add them.'),
        ];

        /* ONE MESSAGE FOR THE FILTERED CASE, whatever the list, because the cause is the filter
           rather than the screen -- and because the way out is the same everywhere: the filter
           bar's own Clear control from P2-06-5. */
        /* MARKUP, NOT A SENTENCE. DataTables writes the language string into the cell as HTML,
           and the two sentences were being concatenated into one undifferentiated grey line --
           measured 44px tall with no icon and no type scale. Separate elements let the title and
           the hint be told apart; the styling is in store-syria-ds.css under P2.5-WAVE-2.

           THE FILTERED CASE GETS A DIFFERENT ICON ON PURPOSE. An empty list and a list hidden by
           a filter look identical today, and they are not the same situation: nothing is wrong
           with the list, and the way out is the filter bar's own Clear control rather than
           creating a record. A magnifier says that before the sentence is read. */
        $render = static function (string $icon, string $title, string $hint): string {
            return '<span class="ss-dt-empty">'
                . '<i class="ti ' . $icon . ' ss-dt-empty-icon" aria-hidden="true"></i>'
                . '<span class="ss-dt-empty-title">' . e($title) . '</span>'
                . '<span class="ss-dt-empty-hint">' . e($hint) . '</span>'
                . '</span>';
        };

        return [
            'emptyTable' => $render($icon, $title, $hint),
            'zeroRecords' => $render(
                'ti-zoom-cancel',
                __('Nothing matches your search or filters.'),
                __('Clear them to see everything again.')
            ),
        ];
    }

    function buildDataTable(string $tableId, $builder, array $columns)
    {
       $dataTable = $builder
            ->setTableId($tableId)
            ->columns($columns)
            ->minifiedAjax()
            ->orderBy(0)
            ->language([
                /*
                 * EACH ARROW CARRIES A VISUALLY HIDDEN NAME. Measured on /customer and /order,
                 * these two rendered as `a.page-link` wrapping nothing but an icon FONT, which
                 * contributes no text: four controls announced as nothing.
                 *
                 * A hidden span rather than `aria-label`, because DataTables writes these values
                 * as the link's CONTENT and the element is rebuilt on every draw -- content
                 * survives that, an attribute set afterwards would have to be reapplied. The name
                 * is `Previous`/`Next` and NOT `Left`/`Right`: DataTables puts `previous` on the
                 * inline-start side in both directions, so the semantic word is correct in Arabic
                 * even where the glyph is not.
                 */
                /* P2.5-WAVE-8. The translation EXISTED and was not being asked for: ar.json:931
               carries "Processing": "المعالجة", but with no `processing` entry here DataTables
               falls back to its own built-in English, so every Arabic page said "Processing...".
               The ellipsis is appended rather than translated -- it is punctuation, and putting
               it inside the key would have needed a second entry in both files to say nothing. */
            "processing" => __('Processing') . '...',
            "paginate" => [
                    "next" => '<i class="ti ti-chevron-right"></i><span class="ss-visually-hidden">' . __('Next') . '</span>',
                    "previous" => '<i class="ti ti-chevron-left"></i><span class="ss-visually-hidden">' . __('Previous') . '</span>'
                ],
                'lengthMenu' => "_MENU_" . __('Entries Per Page'),
                "searchPlaceholder" => __('Search...'),
                "search" => "",
                "info" => __("Showing")." _START_ ".__("to"). " _END_ ".__("of")." _TOTAL_ ".__("entries"),

                /* P2.5-WAVE-9. `info` ALONE IS NOT THE INFO LINE. DataTables swaps in a different
                   key depending on the state of the table, and only one of the three was ever
                   translated. Measured on the Arabic build:

                       /product  32 rows   sInfo        -> "تظهر 1 إلى 10 من 32 إدخالات"   correct
                       /coupon    0 rows   sInfoEmpty   -> "Showing 0 to 0 of 0 entries"   ENGLISH
                       any search           sInfoFiltered -> "(filtered from _MAX_ ...)"   ENGLISH

                   `infoEmpty` is what an EMPTY list shows -- which is the first screen a new
                   merchant ever sees -- and `infoFiltered` is appended the moment anyone types in
                   the search box. Both were falling through to the library's built-in English on
                   a fully Arabic page. `infoEmpty` needs no new translation at all: it is the
                   same four keys with literal zeroes. */
                "infoEmpty" => __("Showing")." 0 ".__("to")." 0 ".__("of")." 0 ".__("entries"),
                "infoFiltered" => "(".__("filtered from")." _MAX_ ".__("total entries").")",

                /* AND `loadingRecords` DEFAULTS TO `zeroRecords` IN DATATABLES ITSELF, which with
                   P2.5-WAVE-2's richer empty state means a table that is still LOADING announces
                   "Nothing matches your search or filters. Clear them to see everything again."
                   -- a filter result, stated before any result exists. Measured: sLoadingRecords
                   carried the zeroRecords markup verbatim. */
                "loadingRecords" => __("Loading")."...",
                // P2-06-11. Without these two, every table showed DataTables' English defaults --
                // in Arabic too. See dataTableEmptyState() for why they are different messages.
                "emptyTable" => dataTableEmptyState($tableId)['emptyTable'],
                "zeroRecords" => dataTableEmptyState($tableId)['zeroRecords'],
            ])
            ->initComplete('function() {
                        var table = this;

                        /* P2-06-6. THE KEYBOARD PATH FOR COLUMN REORDER, wired here because
                           ColReorder 1.5.4 has none: measured, it binds `mousedown` and
                           `touchstart` and contains zero occurrences of `keydown`, `tabindex`
                           or `aria-`. Pointer-only is a WCAG 2.1.1 failure for the function
                           itself, and 2.5.7 for requiring a drag with no alternative.

                           The extension is vendored UNMODIFIED, with its licence, so the
                           keyboard path is built on its own `colReorder.move()` API instead --
                           one mover, two ways to reach it, and an upgrade stays a file swap.
                           Guarded so a page that loads the design-system script without
                           ColReorder (the theme and guest layouts) does not throw. */
                        if (window.StoreSyriaDS && window.StoreSyriaDS.wireColumnReorderKeys) {
                            window.StoreSyriaDS.wireColumnReorderKeys(table.api().table().node());
                        }

                        var searchInput = $(\'#\'+table.api().table().container().id+\' label input[type="search"]\');
                        searchInput.removeClass(\'form-control form-control-sm\');
                        searchInput.addClass(\'dataTable-input\');
                        var select = $(table.api().table().container()).find(".dataTables_length select").removeClass(\'custom-select custom-select-sm form-control form-control-sm\').addClass(\'dataTable-selector\');

                        /* P2-03-1. THE COLUMN-VISIBILITY BUTTON\'S ACCESSIBLE NAME.
                           Buttons 1.3.1 renders it as an <a> wrapping a span and an
                           `aria-hidden` icon, so without this its only name is `title` --
                           which is the last-resort name source and the one this codebase has
                           already been bitten by (F38/F39: Bootstrap\'s tooltip moves `title`
                           into `data-bs-original-title` and blanks it). This button carries no
                           `data-bs-toggle="tooltip"`, so its title survives today; an explicit
                           `aria-label` means it does not have to.
                           `aria-haspopup` says it opens a menu. `role="button"` is deliberately
                           NOT set: it would make a screen reader promise Space activates the
                           control, and Space does not fire click on an anchor. */
                        $(table.api().table().container())
                            .find(\'.ss-colvis\')
                            .attr(\'aria-label\', function () {
                                /* RETURNING undefined LEAVES THE ATTRIBUTE UNSET, which is what
                                   a missing title should do. Returning an empty string would
                                   set `aria-label=""`, and an explicitly empty label is WORSE
                                   than none: it overrides the `title` and the text content a
                                   screen reader would otherwise have fallen back to, turning a
                                   weakly-named control into an unnamed one. */
                                return $(this).attr(\'title\') || undefined;
                            })
                            .attr(\'aria-haspopup\', \'true\');

                        /* P2-03-10. Apply the stored density, then name the toggle off its own
                           `title` -- the same route the column button takes, and for the same
                           measured reason (Buttons 1.3.1 drops `attr`). `aria-pressed` is set by
                           `applyDensity` inside init, so the control is never announced as a
                           toggle without a state. */
                        if (window.StoreSyriaDS && window.StoreSyriaDS.tableDensity) {
                            window.StoreSyriaDS.tableDensity.init(table.api());
                        }

                        $(table.api().table().container())
                            .find(\'.ss-density\')
                            .attr(\'aria-label\', function () {
                                return $(this).attr(\'title\') || undefined;
                            });
                    }');

        $exportButtonConfig = [];
        $bulkdeleteButtonConfig = [];
        if (module_is_active('BulkDelete')) {
            $type = preg_replace('/-table$/', '', $tableId);
            $bulkdeleteButtonConfig = bulkDeleteForm($type, $tableId);
        }

        /*
         * P2-03-1 / WS G2 -- THE COLUMN-VISIBILITY CONTROL, WHICH WAS LOADED AND UNUSED.
         *
         * `public/vendor/datatables/buttons.colVis.min.js` is already on every page that carries
         * a DataTable -- measured in the running application: `$.fn.dataTable.ext.buttons.colvis`
         * resolves, and the only buttons rendered were Reset and Reload. So the merchant had an
         * eleven-column product table, no way to narrow it, and the extension that does exactly
         * that sitting idle in the bundle.
         *
         * WHY IT BELONGS HERE. This helper builds all 68 DataTables (39 host, 29 vendored), so
         * one addition reaches every merchant table and **no `packages/workdo/` file is touched**
         * -- the same leverage P2-06-4 used for `stateSave`. And `stateSave` is what makes this a
         * PREFERENCE rather than a per-visit toggle: the choice is already persisted per table,
         * per device, with no expiry. Workstream G asks for "visible columns ... where
         * supported"; this is the half that was missing.
         *
         * `columns: ':not(.ss-col-locked)'` keeps the actions column out of the menu: a merchant
         * who hides it cannot act on any row and has no obvious way back.
         *
         * AND IT DOES NOT TOUCH EXPORT, which is the obvious worry and was checked rather than
         * assumed. A DataTables export button defaults to the VISIBLE columns, so a hidden
         * column would silently shrink the file -- but there is no DataTables export here:
         * `$exportButtonConfig` is empty, and the Export control on these screens is the
         * ImportExport module's own anchor to the server-side `product.export` route, which
         * reads the model, not the table. Hiding a column changes what the merchant sees and
         * nothing else.
         */
        $colvisButtonConfig = [
            'extend' => 'colvis',
            'text' => '<i class="ti ti-columns" aria-hidden="true"></i>',
            'titleAttr' => __('Choose columns'),
            'className' => 'btn btn-light-primary ss-colvis',
            'columns' => ':not(.ss-col-locked)',
            'collectionLayout' => 'fixed two-column ss-colvis-menu',
            /*
             * NO `attr` KEY HERE, and the reason is measured rather than remembered. This
             * application bundles DataTables Buttons **1.3.1**, which accepts an `attr` config
             * and silently drops it: added and rendered, the button came back with `aria-label`
             * and `role` both null. (Later Buttons releases do honour it -- but the version
             * here is the one that decides, and that is the one that was checked.) A config
             * that looks like it sets an accessible name and does not is worse than none, so
             * the name is set in `initComplete` instead, where it can be read off the DOM.
             */
        ];

        /*
         * P2-03-10 -- ROW DENSITY, the half of P2-03-1 that was not done.
         *
         * Here for the same reason the column menu is: this helper builds all 68 merchant tables,
         * so one button reaches every one of them and no `packages/workdo/` file is touched to
         * reach the vendored 29.
         *
         * A TOGGLE, NOT A MENU. There are exactly two densities, so a menu would be a list of two
         * with an extra click and a popup to manage. The pressed state is carried by
         * `aria-pressed`, which `StoreSyriaDS.tableDensity` keeps in step with the attribute it
         * sets -- and the stylesheet draws it with an inset ring rather than a colour, so it reads
         * as pressed against a merchant's own brand colour and under forced colours.
         *
         * `action` RATHER THAN A CLICK HANDLER BOUND LATER. Buttons owns this node and re-renders
         * it on a redraw; a jQuery handler bound in `initComplete` would be lost the first time
         * the table paged. The action is Buttons' own seam and survives that.
         *
         * NO `attr` KEY, and the reason is the measured one from P2-03-1: Buttons 1.3.1 accepts
         * `attr` and silently drops it, so the accessible name is set in `initComplete` where it
         * can be read back off the DOM.
         */
        $densityButtonConfig = [
            'text' => '<i class="ti ti-line-height" aria-hidden="true"></i>',
            'titleAttr' => __('Row density'),
            'className' => 'btn btn-light-primary ss-density',
            'action' => 'function (e, dt) {
                if (window.StoreSyriaDS && window.StoreSyriaDS.tableDensity) {
                    window.StoreSyriaDS.tableDensity.toggle(dt);
                }
            }',
        ];

        $buttonsConfig = array_merge([
            $exportButtonConfig,
            $bulkdeleteButtonConfig,
            $colvisButtonConfig,
            $densityButtonConfig,
            /*
             * `init` CARRIES THE NAME, for the reason recorded at `bulkDeleteForm()`: the tooltip
             * sits on the `i` INSIDE the button, so the focusable element has no name of its own,
             * and `drawCallback` below builds a Bootstrap Tooltip for every
             * `[data-bs-toggle=tooltip]` on each draw -- which moves `title` into
             * `data-bs-original-title` and empties it. Measured on /customer and /order: both of
             * these rendered with no accessible name at all. `attr` is the documented hook and
             * this build ignores it; `init` receives the node after it is built.
             */
            [
                'text' => '<i class="ti ti-arrow-back-up" data-bs-toggle="tooltip" title="'.__("Reset").'" data-bs-original-title="'.__("Reset").'"></i>',
                'extend' => 'reset',
                'className' => 'btn btn-light-info',
                'init' => "function(dt, node, config) { node.attr('aria-label', " . json_encode(__('Reset')) . "); }",
            ],
            [
                'text' => '<i class="ti ti-refresh" data-bs-toggle="tooltip" title="'.__("Reload").'" data-bs-original-title="'.__("Reload").'"></i>',
                'extend' => 'reload',
                'className' => 'btn btn-light-warning',
                'init' => "function(dt, node, config) { node.attr('aria-label', " . json_encode(__('Reload')) . "); }",
            ],
        ]);

        /*
         * P2-06-4 -- TABLE PREFERENCES, ON EVERY MERCHANT TABLE AT ONCE.
         *
         * This helper is what all 68 DataTables in the application are built by (39 host, 29 in
         * vendored modules), so the preference lives here rather than being pasted into each one
         * -- and no `packages/workdo/` file is touched to reach the vendored 29.
         *
         * `stateDuration => 0` is localStorage with NO expiry. The DataTables default is 7200,
         * which expires the merchant's choice after two hours; `-1` would be sessionStorage,
         * which loses it when the tab closes. Neither is a preference.
         *
         * AND THE SAVED STATE IS SANITISED BOTH WAYS. `stateSaveParams` on the way out,
         * `stateLoadParams` on the way in -- the second is not redundant: a state written by an
         * earlier build is already sitting in localStorage, and honouring its search term would
         * be exactly the defect the sanitiser exists to prevent. What it strips is the search
         * term and the page number; what survives is the row count, the sort and the column
         * visibility. The rule itself is `StoreSyriaDS.sanitizeTableState` in
         * `public/js/store-syria-ds.js`, which is where it is explained and tested.
         *
         * GUARDED, because this helper also builds tables on screens outside the admin layout
         * (the theme and guest layouts do not load the design-system script). Without the guard
         * those pages would throw on every state save, which DataTables does not catch.
         */
        $sanitizeState = 'function (settings, data) {
            if (window.StoreSyriaDS && window.StoreSyriaDS.sanitizeTableState) {
                window.StoreSyriaDS.sanitizeTableState(data);
            }
        }';

        /*
         * P2-03-10. Saving writes the live density onto the object DataTables is about to store,
         * so that leg is the sanitiser PLUS one call. Restoring is NOT the mirror of it and must
         * not be put on `stateLoadParams`.
         *
         * WHY `stateLoaded` AND NOT `stateLoadParams`, read out of the shipped
         * `public/vendor/datatables/datatables.min.js` rather than assumed. The load path is:
         *
         *     g = A(a,"aoStateLoadParams","stateLoadParams",[a,b]);
         *     if (-1===f.inArray(!1,g) && (g=a.iStateDuration,
         *         !(0<g && b.time < +new Date-1E3*g || b.columns && h.length !== b.columns.length)))
         *            { ...apply...; A(a,"aoStateLoaded","stateLoaded",[a,b]); }
         *
         * `stateLoadParams` fires BEFORE both acceptance checks, so stashing there restores a
         * density out of state DataTables has decided to throw away -- a state whose column count
         * no longer matches (the guard that stops a module being enabled applying the wrong
         * column's visibility), or an expired one if `stateDuration` ever stops being 0. The
         * column set and the page length would expire and the density would not.
         *
         * `stateLoaded` runs only on the accepted branch, and still before `initComplete`, which
         * is where the value is applied. Found by independent review; the first version of this
         * block claimed the two legs "are NOT symmetrical", and they only had to diverge because
         * the restore was on the wrong hook. `stateLoadParams` goes back to the plain sanitiser.
         */
        $stateSaveParams = 'function (settings, data) {
            if (window.StoreSyriaDS && window.StoreSyriaDS.sanitizeTableState) {
                window.StoreSyriaDS.sanitizeTableState(data);
            }
            if (window.StoreSyriaDS && window.StoreSyriaDS.tableDensity) {
                window.StoreSyriaDS.tableDensity.save(settings, data);
            }
        }';

        $stateLoaded = 'function (settings, data) {
            if (window.StoreSyriaDS && window.StoreSyriaDS.tableDensity) {
                window.StoreSyriaDS.tableDensity.load(settings, data);
            }
        }';

        /*
         * P2-06-6 — COLUMN ORDER AS A SAVED PREFERENCE, with the columns that must not move
         * held in place.
         *
         * IT RIDES `stateSave`, which is the whole reason this is a small change: ColReorder
         * writes its order through DataTables' own `_fnStateSave`, so the preference persists in
         * the mechanism P2-06-4 already built and inherits its guards -- including the
         * `columns.length` check that makes DataTables DISCARD a saved state when the column set
         * changes, so enabling a module cannot leave a table applying the wrong column's
         * position. Nothing is added to `sanitizeTableState`: column order is presentation, the
         * same class as visibility and sort, and carries no tenant data.
         *
         * THE LOCKED COLUMNS ARE HELD BY INDEX, and the counts come from how
         * `buildDataTableColumns()` assembles them rather than from a guess:
         *
         *   index 0         the hidden `id` column, always first;
         *   index 1         the bulk-delete checkbox, when the screen has one;
         *   ...             the data columns;
         *   LAST            `action`, always appended last.
         *
         * `iFixedColumnsRight => 1` is the one that matters. The action column is
         * `ss-col-pinned`, which is `position: sticky; inset-inline-end: 0` -- it is pinned to
         * the TRAILING EDGE. Dragged anywhere else it would still stick to that edge while
         * sitting in the middle of the table, overlapping whatever scrolled under it, and the
         * Edit and Delete controls that P2-03-1 measured as unreachable without the pin would
         * be unreachable again. Holding it is not a nicety; it is the condition under which
         * reordering is safe at all.
         *
         * `iFixedColumnsLeft` holds the hidden id (and the checkbox where there is one) for a
         * duller reason: a hidden column has no header to drag, so letting it be a reorder
         * target only creates index positions nothing can occupy.
         *
         * COUNTED FROM THE INDEX, NOT FROM THE SCREEN, which is why one value serves both
         * directions: ColReorder's "right" is the END of the column array, and the action column
         * is the last element whether the table paints left-to-right or right-to-left.
         */
        $fixedLeft = 1 + (bulkDeleteCloneCheckboxColumn() ? 1 : 0);

        $dataTable->parameters([
            'colReorder' => [
                'iFixedColumnsLeft' => $fixedLeft,
                'iFixedColumnsRight' => 1,
            ],
            'stateSave' => true,
            'stateDuration' => 0,
            'stateSaveParams' => $stateSaveParams,
            'stateLoadParams' => $sanitizeState,
            'stateLoaded' => $stateLoaded,
            "dom" =>  "
        <'dataTable-top'<'dataTable-dropdown page-dropdown'l><'dataTable-botton table-btn dataTable-search tb-search  d-flex justify-content-end gap-1'Bf>>
        <'dataTable-container'<'col-sm-12'tr>>
        <'dataTable-bottom row'<'col-5'i><'col-7'p>>",
            'buttons' => $buttonsConfig,
            "drawCallback" => 'function( settings ) {
                var tooltipTriggerList = [].slice.call(
                    document.querySelectorAll("[data-bs-toggle=tooltip]")
                  );
                  var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
                    return new bootstrap.Tooltip(tooltipTriggerEl);
                  });
                  var popoverTriggerList = [].slice.call(
                    document.querySelectorAll("[data-bs-toggle=popover]")
                  );
                  var popoverList = popoverTriggerList.map(function (popoverTriggerEl) {
                    return new bootstrap.Popover(popoverTriggerEl);
                  });
                  var toastElList = [].slice.call(document.querySelectorAll(".toast"));
                  var toastList = toastElList.map(function (toastEl) {
                    return new bootstrap.Toast(toastEl);
                  });
            }'
        ]);

        $dataTable->language([
            'buttons' => [
                'create' => __('Create'),
                'print' => __('Print'),
                'reset' => __('Reset'),
                'reload' => __('Reload'),
            ]
        ]);

        return $dataTable;
    }
}

if (! function_exists('getWebNavMenu')) {
    function getWebNavMenu()
    {
        return Menu::where('store_id', getCurrentStore())->get();
    }
}

if (! function_exists('getThemeSetting')) {
    function getThemeSetting($storeId, $theme)
    {
        /*
         * PHASE 03 M4-5 — THE DRAFT PREVIEW SEAM, and it is here for a measured reason rather than
         * convenience. A draft cannot be handed in from a controller: `ViewServiceProvider:23`
         * composes the storefront layout and at `:65` RECOMPUTES `$themeSettings` by calling this
         * function, so controller data is silently overwritten. Below this line is the only place
         * nothing can overwrite.
         *
         * It is armed only by `ThemeDraftPreviewController` after authorization, for exactly one
         * `(store, theme)` pair, and the context is bound `scoped` so it cannot survive the
         * request. Every other caller -- the 75 anonymous storefront routes included -- gets null
         * back and reads the live projection exactly as before.
         */
        $preview = app(\App\Support\Theme\ThemePreviewContext::class)->settingsFor($storeId, $theme);

        if ($preview !== null) {
            return $preview;
        }

        $defaultSettings = [];
        $defaultSettingsPath = base_path('themes/'.$theme.'/default_data/settings.php');

        // PHASE 03 M0 -- `stores.theme_id` is NOT NULL (`2023_12_14_090259`), so a store with no
        // theme chosen carries the empty STRING. This path then became
        // `themes//default_data/settings.php`, which does not exist, `$defaultSettings` stayed
        // `[]`, and the merged array below came back WITH NO KEYS AT ALL.
        //
        // Every storefront view indexes that array directly -- `$themeSettings['abouts_us_banner_status']`
        // and ~525 siblings -- and an absent key is a warning, which Laravel's handler promotes to
        // an ErrorException. MEASURED on a themeless fixture store: `/home` refused and the other
        // ELEVEN page routes answered 500.
        //
        // THE FALLBACK IS EXISTING CONFIGURATION, NOT A NEW RULE. `config/theme.php` already ships
        // `'active' => 'stylique'`, which is what the theme resolver uses when nothing is set. This
        // reads that rather than building a path out of an empty string. A store that HAS a theme
        // never reaches it, and no merchant's stored choice is altered.
        if (! file_exists($defaultSettingsPath)) {
            $fallbackTheme = (string) config('theme.active');

            if ($fallbackTheme !== '' && $fallbackTheme !== $theme) {
                $fallbackPath = base_path('themes/'.$fallbackTheme.'/default_data/settings.php');

                if (file_exists($fallbackPath)) {
                    $defaultSettingsPath = $fallbackPath;
                }
            }
        }

        if (file_exists($defaultSettingsPath)) {
            $defaultSettings = include $defaultSettingsPath;
        }

        // The STORED customisations are deliberately still looked up on the store's OWN `$theme`.
        // Only the defaults fall back: a themeless store shows the configured theme's defaults, not
        // settings its merchant once saved against a different theme.
        $themeSettings = ThemeCustomize::where('store_id', $storeId)
                        ->where('theme_id', $theme)
                        ->pluck('value', 'name')
                        ->toArray();
        $mergedSettings = [];

        // Process all keys from default settings
        foreach ($defaultSettings as $key => $value) {
            // If key exists in theme settings, use theme settings value
            if (array_key_exists($key, $themeSettings)) {
                $mergedSettings[$key] = $themeSettings[$key];
                // Remove the key from theme settings to track what's been processed
                unset($themeSettings[$key]);
            } else {
                // Otherwise use default value
                $mergedSettings[$key] = $value;
            }
        }

        // Add any remaining theme settings that weren't in defaults
        foreach ($themeSettings as $key => $value) {
            $mergedSettings[$key] = $value;
        }

        return $mergedSettings;
    }
}

if (! function_exists('getStore')) {
    function getStore($storeSlug = null)
    {
        return Store::where('slug', $storeSlug ?? request()->route('storeSlug'))->first();
    }
}

if (! function_exists('getRouteStoreId')) {
    /**
     * The id of the store the CURRENT REQUEST is addressed to, taken from its route -- or null.
     *
     * P1-SEC-18 F4. A shopper (guest, or on the `customers` guard) is not the `web` guard's user, so `getCurrentStore()` is
     * null for them, and a settings read that names no store then ran with NO `store_id` predicate: every tenant's rows,
     * last one wins -- a shopper at store A was handed store C's gateway key. The storefront's own route already says which
     * store the request is for; this is the same source `getStore()` uses.
     *
     * `storeSlug` always names a store. `slug` names one ONLY as the first path segment (`{slug}/...`, `api/{slug}/...` --
     * the storefront API): `marketplace/{slug}`, `landing-pages/{slug}`, `add-on/details/{slug}` and
     * `{storeSlug}/article/{slug}` reuse the parameter name for a page, an add-on or an article, and a page slug that
     * happens to equal a store's slug must not select that store's credentials.
     *
     * An unknown slug, a route with neither parameter, and a request with no route (console, queue) all return null, and
     * the caller keeps its previous behaviour -- which for an unknown slug is still the all-tenant read; every storefront
     * handler refuses an unknown slug through getStore() before it uses a credential (P1-SEC-18 review, not fail-closed here
     * on purpose: a sentinel id would turn "wrong slug" into a 500 wherever a handler reads a setting without isset()).
     *
     * Memoised on the request, KEYED BY THE SLUG: HomeController re-points `storeSlug` with route()->setParameter() after the
     * route has matched (custom-domain and subdomain landing), so a memo that ignored the slug would keep the first answer.
     */
    function getRouteStoreId(): ?int
    {
        $request = request();
        $route = $request?->route();
        if (! $route instanceof \Illuminate\Routing\Route) {
            return null;
        }

        $slug = $route->parameter('storeSlug');
        if (! is_string($slug) || $slug === '') {
            $segments = explode('/', ltrim($route->uri(), '/'));
            if (($segments[0] ?? '') === 'api') {
                array_shift($segments);
            }
            $slug = in_array($segments[0] ?? '', ['{slug}', '{slug?}'], true) ? $route->parameter('slug') : null;
        }

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $memo = $request->attributes->get('_route_store_ids', []);
        if (! array_key_exists($slug, $memo)) {
            $storeId = Store::where('slug', $slug)->value('id');
            $memo[$slug] = $storeId ? (int) $storeId : null;
            $request->attributes->set('_route_store_ids', $memo);
        }

        return $memo[$slug];
    }
}

if (! function_exists('getStoreById')) {
    function getStoreById($id)
    {
        return Store::where('id', $id)->first();
    }
}

if (! function_exists('getNavMenu')) {
    function getNavMenu($menuId)
    {
        // THE STOREFRONT NAV IS A PUBLIC READ OF PUBLIC DATA, so it bypasses the tenant
        // scope explicitly.
        //
        // Menu is now on config/tenancy.php's `scoped_models`, which closes a real
        // cross-tenant IDOR on the ADMIN paths (MenuController::findOrFail($id)->delete(),
        // MenuItemsController's five bare Menu::find($menu_id) calls). But this function
        // serves the storefront, and the predicate narrows it for any web-guard-
        // authenticated visitor: a signed-in merchant browsing ANOTHER store's storefront
        // got no menu at all, so the navigation AND the footer went blank in all three
        // shipped themes. `find()` returning null here is indistinguishable from "no such
        // menu", so it failed silently.
        //
        // Scoping buys NO confidentiality here -- a storefront menu is served to anonymous
        // visitors by design, and an anonymous visitor resolves no tenant and so was never
        // filtered. The admin paths keep the scope; this one read opts out, deliberately
        // and visibly, which is what withoutGlobalScope is for.
        $menu = Menu::withoutGlobalScope(\App\Scopes\StoreScope::class)
            ->with('store')
            ->find($menuId);
        if (! $menu) {
            return [];
        }

        // Fetch all menu items including children
        $menuItems = MenuItem::with(['menuItemable', 'children.menuItemable'])
            ->where('menu_id', $menuId)
            ->whereNull('parent_id')
            ->orderBy('order')
            ->get();

        // Recursively build the menu tree
        return buildMenuTree($menuItems, $menu->store);
    }
}

if (! function_exists('buildMenuTree')) {
    function buildMenuTree($menuItems, $store = null)
    {
        $branch = [];

        foreach ($menuItems as $menuItem) {
            // Get the related model dynamically
            $relatedModel = $menuItem->menuItemable;

            // Default values
            $title = null;
            $url = '#';
            $parentTitle = null;
            $target = $menuItem->target ?? '_self';

            // Handle different models dynamically
            if ($relatedModel) {
                switch ($menuItem->menu_itemable_type) {
                    case 'App\Models\Category':
                        $title = $relatedModel->name;
                        $url = url($store->slug . '/'.$relatedModel->slug);
                        break;

                    case 'App\Models\Product':
                        $title = $relatedModel->name;
                        $url = url($store->slug.'/product/'.$relatedModel->slug);
                        break;

                    case 'App\Models\Page':
                        $title = $relatedModel->name;
                        if ($relatedModel->is_default == 0) {
                            $url = url($store->slug.'/page/'.$relatedModel->page_slug);
                        } else {
                            $url = url($store->slug.'/'.$relatedModel->page_slug);
                        }
                        break;

                    case 'App\Models\ProductBrand':
                        $title = $relatedModel->name;
                        $url = url($store->slug.'/brand/'.$relatedModel->slug);
                        break;

                    case 'App\Models\Blog':
                        $title = $relatedModel->name;
                        $url = url($store->slug.'/blog/'.$relatedModel->slug);

                        break;

                    case 'App\Models\CustomLink':
                        $title = $relatedModel->title ?? 'Custom Link';
                        $url = $relatedModel->url ?? '#';
                        break;
                }
            }

            // Fetch Parent Menu Name if Available
            if ($menuItem->parent) {
                $parentModel = $menuItem->parent->menuItemable;
                $parentTitle = $parentModel ? ($parentModel->name ?? $parentModel->title) : 'Root';
            }

            // Ensure menu item has children loaded properly
            $children = $menuItem->children()->with('menuItemable')->orderBy('order')->get();

            $branch[] = [
                'id' => $menuItem->id,
                'title' => $title,
                'url' => $url,
                'parent' => $parentTitle,
                'target' => $target,
                'children' => $children->isNotEmpty()
                    ? buildMenuTree($children, $store)
                    : [],
            ];
        }

        return $branch;
    }
}

if (! function_exists('buildCategoryTree')) {
    // $seen is the chain of ids already on the path from the root (P1-INV-11): a parent_id loop written by any writer ends the walk instead of
    // recursing until the process runs out of memory.
    function buildCategoryTree($categories, $parentId = null, $prefix = '', array $seen = [])
    {
        $tree = [];
        foreach ($categories as $category) {
            if ($category->parent_id == $parentId && ! isset($seen[$category->id])) {
                $tree[] = [
                    /*
                     * P2-05-4. `$prefix` is deliberate markup -- `&nbsp;` per level, which is how
                     * the parent-category select shows hierarchy -- and `$category->name` is
                     * merchant input. The two were concatenated unescaped into a value that EIGHT
                     * views print with `{!! !!}`: category/{create,edit}, testimonial/{create,edit},
                     * product/{create,edit}, and product-review/{create,edit} in the vendored
                     * ProductReview package. A category named `<img src=x onerror=...>` therefore
                     * executed in every one of those forms, for every user of the store who opened
                     * one -- the owner included. Same class as F98, reachable by anyone holding
                     * `Create Product Category`.
                     *
                     * Escaped HERE rather than at the eight call sites because this is the only
                     * place the two kinds of string are still distinguishable: escaping at the
                     * point of printing would turn the indent into a literal "&nbsp;". It is also
                     * the only fix that reaches the two vendored views, which must not be edited.
                     * Checked before changing it: no consumer prints this value with `{{ }}` and
                     * none re-escapes it, so none now double-encodes.
                     */
                    'id' => $category->id,
                    'name' => $prefix.e($category->name),
                ];
                $tree = array_merge($tree, buildCategoryTree($categories, $category->id, $prefix.'&nbsp;&nbsp;&nbsp;', $seen + [$category->id => true]));
            }
        }
        return $tree;
    }
}

if (! function_exists('generateUniqueSlug')) {
    function generateUniqueSlug($name, $model, $field = 'slug')
    {
        if (isset($model->slug) && $name == $model->slug) {
            return $model->slug;
        }
        // Generate the initial slug
        $slug = Str::slug($name);
        $originalSlug = $slug;
        // Check if the slug already exists in the database
        $count = 1;
        while ($model->where($field, $slug)->exists()) {
            $slug = $originalSlug.'-'.$count;
            $count++;
        }

        return $slug;
    }
}

// if (! function_exists('getPredefinedLinks')) {
//     function getPredefinedLinks($slug = null)
//     {
//         $links = collect([
//             [
//                 'label' => __('Products Page'),
//                 'url' => route('page.product-list', ['storeSlug' => $slug ?? 'store'])
//             ],
//             [
//                 'label' => __('Categories Page'),
//                 'url' => route('collections', ['storeSlug' => $slug ?? 'store'])
//             ],
//             [
//                 'label' => __('About Page'),
//                 'url' => route('page.about', ['storeSlug' => $slug ?? 'store'])
//             ],
//             [
//                 'label' => __('Contact Page'),
//                 'url' => route('page.contact_us', ['storeSlug' => $slug ?? 'store'])
//             ],
//             [
//                 'label' => __('Blog Page'),
//                 'url' => route('page.blog', ['storeSlug' => $slug ?? 'store'])
//             ]
//         ]);

//         return $links;
//     }
// }

if (! function_exists('getPredefinedLinks')) {
    function getPredefinedLinks($slug = null)
    {
        if (!$slug) {
            $storeId = getCurrentStore();
            if ($storeId) {
                $store = getStoreById($storeId);
                $slug = $store ? $store->slug : 'store';
            } else {
                $slug = 'store';
            }
        }

        return collect([
            ['label' => __('Products Page'), 'url' => '/' . $slug . '/product-list'],
            ['label' => __('Categories Page'), 'url' => '/' . $slug . '/collections'],
            ['label' => __('About Page'), 'url' => '/' . $slug . '/about'],
            ['label' => __('Contact Page'), 'url' => '/' . $slug . '/contact-us'],
            ['label' => __('Blog Page'), 'url' => '/' . $slug . '/blog']
        ]);
    }
}

if (! function_exists('getOrderStatusLabel')) {
    function getOrderStatusLabel($key)
    {
        $statusButtons = [
                    0 =>  __('Pending'),
                    1 =>  __('Delivered'),
                    2 =>  __('Cancel'),
                    3 =>  __('Return'),
                    4 =>  __('Confirmed'),
                    5 =>  __('Picked Up'),
                    6 =>  __('Shipped'),
                    7 =>  __('Partially Paid'),
                    8 =>  __('Pre Order')
                ];

        return $statusButtons[$key];
    }
}

if (! function_exists('getFrontThemeUrl')) {
    function getFrontThemeUrl($store)
    {
        $enable_storelink = Utility::GetValueByName('enable_storelink', $store->id);
        $enable_domain = Utility::GetValueByName('enable_domain', $store->id);
        $enable_subdomain = Utility::GetValueByName('enable_subdomain', $store->id);
        $domains = Utility::GetValueByName('domains', $store->id);
        $subdomain = Utility::GetValueByName('subdomain', $store->id);

        if ($enable_domain == 'on') {
            return 'https://' . $domains;
        } elseif ($enable_subdomain == 'on') {
            return 'https://' . $subdomain;
        } elseif ($enable_storelink) {
            return env('APP_URL');
        } else {
            return env('APP_URL');
        }
    }
}

if (!function_exists('getAiModelName')) {
    function getAiModelName()
    {
        return [
            'GPT-4 Series' => [
                'gpt-4o' => 'GPT-4o',
                'gpt-4-turbo' => 'GPT-4-Turbo',
                'gpt-4' => 'GPT-4',
            ],
            'GPT-3.5 Series' => [
                'gpt-3.5-turbo' => 'GPT-3.5-Turbo',
                'gpt-3.5-turbo-instruct' => 'GPT-3.5-Turbo-Instruct',
            ],
        ];
    }
}
/*
|--------------------------------------------------------------------------------------------------
| TENANCY NOTE -- WHY getCurrentStore() WAS *NOT* CHANGED
|--------------------------------------------------------------------------------------------------
|
| Appended at the END OF THE FILE ON PURPOSE. Inserting it next to getCurrentStore() would shift
| every line number below it, and this file is cited by line in other workstreams' documents
| (docs/STABILIZATION-REGISTER.md cites app/Helper/helper.php:143-145 and :1373-1378) and in test
| failure messages. A note that invalidates other people's references pays for its own
| discoverability with everyone else's accuracy. Grep for `getCurrentStore` and you will find both
| ends.
|
| THE PROBLEM. getCurrentStore() (this file, the `getCurrentStore` function) reads the `web` guard
| and returns the principal's `current_store`. Storefronts are path-prefixed (`{storeSlug?}`, 106
| declarations in routes/customer.php) on the SAME host; routes/customer.php is `require`d from
| routes/web.php:1222 so storefront routes carry the `web` group; and config/session.php:146 sets
| the session cookie path to '/'. So on a storefront request made by anyone holding a live admin
| session, this function returns THEIR ADMIN STORE -- not the store whose shop is being rendered.
|
| That mismatch is what made a tenant predicate derived from this function AND the storefront's own
| `where('store_id', $slugResolvedStore->id)` compile to `store_id = A AND store_id = B` -> zero
| rows, silently. It is why Cart and Customer were enabled once and reverted.
|
| THE OBVIOUS FIX IS THE WRONG ONE, and that is the whole point of this note. The tempting change
| is to make THIS FUNCTION return the slug-resolved store on a storefront request. It must not be
| made here:
|
|   1. BLAST RADIUS. This is the single tenant resolver for the whole product -- roughly 497 of the
|      1,282 `where('store_id', ...)` filters pass its result, and it also feeds writes. Changing
|      what it returns would silently re-target INSERTs and UPDATEs, so a merchant doing admin work
|      in one browser tab while another tab sat on some storefront could write rows against the
|      wrong store. That is data corruption, not a blank page.
|   2. IT WOULD FIGHT THE CALL SITES, NOT HELP THEM. The storefront already resolves its own store
|      correctly, through `getStore($storeSlug)` in this file (405 call sites). Those sites are not
|      broken and do not need this function to change; they needed the SCOPE to stop disagreeing
|      with them.
|   3. IT WOULD BREAK THE AUTHORIZATION HELPERS. `App\Models\Concerns\BelongsToStore::
|      isOwnedByCurrentStore()` is used as `abort_unless($model->isOwnedByCurrentStore(), 403)`.
|      If "current store" became the slug store, that check would start ADMITTING requests it
|      denies today -- a permission change wearing a tenancy change's clothes.
|
| WHERE THE FIX ACTUALLY LIVES. App\Scopes\StoreScope::resolveTenant() resolves the tenant PER
| CONTEXT and leaves this function's contract untouched. On a storefront request the slug-resolved
| store is admitted ALONGSIDE the owned stores (`tenancy.storefront_tenant` = 'additive'), so the
| set is a strict superset of today's and cannot blank a working page; on an admin route there is
| no slug and the predicate is the owned-stores set exactly. `StoreScope::resolveStoreId()` still
| returns what this function returns, which is what keeps point 3 above true -- asserted by
| tests/Feature/Tenancy/StorefrontContextTenantResolutionTest::
| test_the_storefront_repair_did_not_widen_an_authorization_helper.
|
| So: ONE resolver, ONE `store_id` discriminator, ONE shared database. The scope learned to ask the
| right question per context; the resolver did not change its answer.
|
*/

if (! function_exists('storefront_image')) {
    /**
     * A STOREFRONT IMAGE URL THAT IS NEVER THE EMPTY STRING.
     * =============================================================================================
     *
     * PHASE 03 M0. Measured on `damascus-textiles/home`: 83 `<img>` elements, 60 of them broken,
     * and every one of those sixty had `src=""` -- not a wrong path, not a 404, an EMPTY STRING.
     * A browser draws that as a broken-image icon, and the storefront produced it for every
     * product, category and brand without an uploaded picture. 30 of the 32 products in the dev
     * fixture have none, which is why the count was so high, but the fixture only explains the
     * COUNT: the behaviour is the storefront's own, and a real merchant mid-upload gets exactly
     * the same page.
     *
     * The cause is `get_file()`'s contract, not a bug in it. It takes a stored path and returns a
     * URL; given nothing, it correctly returns nothing, and its own `catch` returns `''` too.
     * Callers that care already guard the INPUT -- `!empty($favicon) ? get_file($favicon) : ...`
     * appears in three theme layouts and in `ProductController` six times. The storefront's
     * product, category and brand images simply never got that guard.
     *
     * WHY THIS IS NOT A CHANGE TO `get_file()`. Measured before choosing: NO caller anywhere tests
     * `get_file()`'s RESULT for emptiness -- the guards are all on the argument -- so returning a
     * placeholder from it would break nothing. It would still be wrong. `get_file()` serves
     * avatars, invoices, logos, email attachments and remote-storage paths; a product placeholder
     * is the right answer for exactly one of those. The decision about what a MISSING picture
     * should look like belongs to the surface that renders it.
     *
     * The placeholder is committed under `public/` for the reason the Phase 2.5 avatar placeholder
     * is: `.gitignore` carries `/storage/*`, `public/storage` is a tracked regular file holding a
     * vendor build path rather than a symlink, and a fallback that cannot resolve from a clone is
     * not a fallback.
     *
     * @param  string|null  $path     the stored path, as held on the model
     * @param  string       $fallback a public/ asset to use when there is no image
     */
    function storefront_image($path, string $fallback = 'images/product-placeholder.png'): string
    {
        $path = is_string($path) ? trim($path) : '';

        if ($path !== '') {
            $url = (string) get_file($path);

            // `get_file()` returns '' from its own catch as well as for an empty argument, so the
            // result is re-checked rather than the argument trusted. A stored path that cannot be
            // resolved must still not reach the browser as src="".
            if (trim($url) !== '') {
                return $url;
            }
        }

        return asset($fallback);
    }
}

/*
|--------------------------------------------------------------------------
| GAP-274 — responsive, modern-format delivery of a stored storefront image
|--------------------------------------------------------------------------
|
| APPENDED AT THE END OF THIS FILE ON PURPOSE. CLAUDE.md §6b: four inventories are keyed on
| `file:line` and `docs/security/P01-OBSERVABILITY-INVENTORY.md` names this file twice
| (`helper.php:444` and `helper.php:687`). An insertion anywhere above those lines moves them and
| turns a required CI job red for a change that has nothing to do with them; an append moves
| nothing.
|
*/

if (! function_exists('storefront_webp_source')) {
    /**
     * THE `<source>` ELEMENT THAT OFFERS A BROWSER NARROWER WEBP COPIES OF A STORED IMAGE.
     * =============================================================================================
     *
     * Returns `''` when the image has no variants, so a `<picture>` built around it collapses to
     * the `<img>` it already contained and the page renders EXACTLY as it does today. That is the
     * common case on an installation that has not re-uploaded anything, and it is the contract:
     * variants are additive and nothing about the existing `src` changes.
     *
     * WHY `<picture>` AND A `<source>`, RATHER THAN `srcset` ON THE `<img>`.
     * `srcset` candidates carry no format negotiation -- a browser that cannot decode WebP would
     * still pick one and show nothing. A `<source type="image/webp">` is skipped by exactly those
     * browsers, so the `<img>`'s own `src` stays the fallback: the ORIGINAL, in its original
     * format, which is what a browser gets today. One mechanism therefore delivers both the modern
     * format and the responsive widths, and only one extra file per rung is stored.
     *
     * The `<img>` is not modified by this. Its `loading`, `decoding` and `fetchpriority` -- the
     * markup half of GAP-274, landed in `71559a9ca` -- still govern the fetch, because inside a
     * `<picture>` the `<img>` is still the element that loads.
     *
     * EVERY URL IS ESCAPED, and that is not defensive habit. A stored path reaches here from the
     * database, `StoredPathPolicy` deliberately refuses neither `"` nor `<` (real upload names
     * contain odd characters, and refusing them broke a product save after its file was written),
     * and the skill records that a cover image path ends in the CLIENT's file name. The variant's
     * own FILE name is built from a reduced `[A-Za-z0-9_-]` stem, but the DIRECTORY it sits in is
     * the original's and is not reduced, so an unescaped interpolation here would be an attribute
     * injection on every storefront page.
     *
     * @param  string|null  $path     the stored path, as held on the model
     * @param  string       $sizes    how wide the box will be; see App\Support\Storefront\StorefrontImageSizes
     * @param  int|null     $storeId  the owning store, when the caller knows it: a variant outside
     *                                its folder is then not offered at all
     */
    function storefront_webp_source($path, string $sizes, $storeId = null): string
    {
        $variants = \App\Services\ImageVariants::existing(
            is_string($path) ? $path : null,
            is_numeric($storeId) && (int) $storeId > 0 ? (int) $storeId : null
        );

        if ($variants === []) {
            return '';
        }

        $candidates = [];

        foreach ($variants as $width => $relative) {
            /*
             * PERCENT-ENCODED PER SEGMENT, BEFORE the URL is built.
             *
             * `srcset` is a comma-separated list whose entries are separated from their width
             * descriptor by WHITESPACE, so a URL containing a space or a comma does not merely look
             * odd -- it splits one candidate into two and the attribute stops parsing as intended.
             * The variant's own file name is a reduced `[A-Za-z0-9_-]` stem and cannot contain
             * either, but the DIRECTORY it sits in is the original's: uploads land in
             * `uploads/<store id>/` under names a client chose, `StoredPathPolicy` refuses neither a
             * space nor a quote (real upload names carry them, and refusing them broke a product
             * save after its file had been written), and `get_file()` does no encoding at all --
             * it answers `url($path)`.
             *
             * `rawurlencode` leaves every character a well-formed variant path is made of
             * untouched (letters, digits, `-`, `_`, `.`), so an ordinary URL is byte-identical to
             * the one `get_file()` would have produced. It is applied per SEGMENT so the slashes
             * survive as slashes.
             */
            $url = (string) get_file(implode('/', array_map('rawurlencode', explode('/', $relative))));

            // get_file() answers '' from its own catch as well as for an empty argument; a candidate
            // with an empty URL would be a srcset entry pointing at the current page.
            if (trim($url) === '') {
                continue;
            }

            $candidates[] = e($url) . ' ' . $width . 'w';
        }

        if ($candidates === []) {
            return '';
        }

        return '<source type="image/webp" srcset="' . implode(', ', $candidates) . '" sizes="' . e($sizes) . '">';
    }
}

if (!function_exists('platform_feature_decision')) {
    /**
     * PHASE 06 `CTRL-001` / `CTRL-002` — does this store have this feature?
     *
     * The three-valued answer, so a caller can tell "a flag refuses this" from "no flag governs
     * this at all". `App\Support\Control\FeatureControl`'s and `FeatureDecision`'s docblocks carry
     * the resolution order and why the answer is not a boolean.
     *
     * THE STORE IS AN EXPLICIT ARGUMENT AND IS NEVER RESOLVED FROM THE SESSION, which is the one
     * design decision in this helper. CLAUDE.md records that `getCurrentStore()` reads the DEFAULT
     * guard (`web`): it is null for a shopper, and for a shopper who ALSO holds a panel login it
     * answers for *that merchant's* store. A helper that resolved its own subject would therefore
     * decide a storefront request's feature availability from whichever merchant panel the visitor
     * happens to be signed into — the exact shape CLAUDE.md names as "the single most productive
     * pattern in the codebase". A storefront caller passes `getStore($slug)->id`; a panel caller
     * passes `getCurrentStore()`; neither is guessed here.
     *
     * AND NEVER `$request->store_id`. CLAUDE.md: a tenant predicate built from caller-supplied
     * input "is not a tenant check -- it only compares the caller's own two values", recorded
     * against four separate defects. The subject passed here decides which FEATURES a request
     * sees, so a caller-supplied one would let the caller choose its own answer. It is a smaller
     * prize than a cross-tenant read -- nothing is LOADED by this id, the resolver only compares
     * it against a stored `target_key` -- but it is the same mistake and belongs on the same list.
     *
     * @param  string    $key      the feature key, case-insensitive
     * @param  int|null  $storeId  the subject store, or null for a caller with no store in hand
     */
    function platform_feature_decision(string $key, ?int $storeId = null): \App\Support\Control\FeatureDecision
    {
        return \App\Support\Control\FeatureControl::decide($key, $storeId);
    }
}

if (!function_exists('platform_feature_enabled')) {
    /**
     * PHASE 06 `CTRL-001` / `CTRL-002` — the boolean form, for a caller that has a default in mind.
     *
     * `$default` is what the answer is when NO flag governs `$key`. It is an argument rather than a
     * choice made here because both possible choices are wrong for some caller: `false` makes an
     * undeclared key hide an existing surface, `true` makes a mistyped key enable one. See
     * `FeatureDecision`'s docblock.
     *
     * The store is an explicit argument for the reason `platform_feature_decision()` states.
     */
    function platform_feature_enabled(string $key, ?int $storeId = null, bool $default = false): bool
    {
        return \App\Support\Control\FeatureControl::enabled($key, $storeId, $default);
    }
}

if (!function_exists('storefrontPageTitle')) {
    /**
     * `P03-MP-01` — THE STOREFRONT'S `<title>`, WHICH WAS A GENERIC CONSTANT ON EVERY PAGE.
     *
     * All four copies of `front_end/layouts/app.blade.php` printed `yield('page-title')` straight
     * into `<title>`, and every storefront view sets a STATIC string into that section. Measured on
     * rendered pages before this function existed: the detail page of every product of every store
     * titled itself `Products`; the listing the same; home `Home Page`; the blog `Blog Page`;
     * collections `Collections Page`. **The store's own name appeared in no `<title>` anywhere on
     * the storefront** -- the single most-read line of a search result, identical for every shop on
     * the platform.
     *
     * The section's text is kept as the FALLBACK rather than discarded: a page with no subject of
     * its own is still that view's page, and 32 views already supply a reasonable label for it.
     *
     * THE STORE COMES FROM THE ROUTE. `App\Support\Storefront\StorefrontPageMeta` is the one
     * authority (see its docblock for why neither the guard nor an argument can be trusted here),
     * and it answers null for any render that is not a storefront request -- a panel page or a
     * console render then keeps exactly the title it had.
     *
     * Returns PLAIN TEXT. The four call sites print it with `{{ }}`, so there is exactly one
     * escaping site and a merchant-written product name cannot close the element.
     */
    function storefrontPageTitle($sectionTitle = null)
    {
        $pageMeta = \App\Support\Storefront\StorefrontPageMeta::forRequest();

        if ($pageMeta === null) {
            return trim((string) $sectionTitle);
        }

        return $pageMeta->documentTitle(is_string($sectionTitle) ? $sectionTitle : null);
    }
}
