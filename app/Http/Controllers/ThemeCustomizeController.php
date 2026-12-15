<?php

namespace App\Http\Controllers;

use App\Models\{ThemeCustomize, ThemeCustomizeOrder};
use Illuminate\Http\Request;
use Qirolab\Theme\Theme;
use App\Models\Addon;
use App\Models\Plan;
use App\Models\Store;
use App\Models\Utility;

class ThemeCustomizeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        if ($this->mayManageThemes()) {
            $user = auth()->user();
            $plan = Plan::find($user->plan_id);
            $addons = Addon::where('status', '1')->pluck('theme_id')->toArray();
            if (!empty($plan->themes)) {
                $themes =  explode(',', $plan->themes);
            } else {
                $themes = ['stylique', 'greentic', 'techzonix'];
            }

            $currentTheme = (APP_THEME() ?? null); 
            if ($currentTheme) {
               array_unshift($themes, $currentTheme);
            } 
            $themes = array_unique($themes);
            return view('theme_customize.index', compact('themes', 'currentTheme', 'addons'));
        } else {
           return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * PHASE 03 M4-2 — THE SAME BOUNDARY THE `theme.editor` MIDDLEWARE APPLIES, re-asserted in the
     * handler as defence in depth.
     *
     * THESE FOUR READS USED TO TEST `isAbleTo('Manage Themes')` DIRECTLY, and leaving that in place
     * under the new middleware LOCKED THE STORE OWNER OUT OF THEIR OWN EDITOR -- found by
     * `ThemeEditorAuthorizationMatrixTest::test_the_owner_can_open_the_editor_without_holding_the
     * _permission`, which asked for 200 and got 302. The middleware admitted the owner and the
     * handler refused them.
     *
     * The lesson is narrow and worth keeping: defence in depth must restate the SAME rule. A second
     * check that is STRICTER than the first is not depth, it is a different policy applied in one
     * of two places, and the surface it closes is the legitimate one.
     *
     * `allowsManagement()` is that one rule -- operator-first with an explicit store, the verified
     * tenant owner, or a same-tenant holder of `Manage Themes`.
     */
    private function mayManageThemes(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $gate = new \App\Support\Theme\ThemeEditorGate();
        $storeId = $gate->storeIdForSelfService($user);

        return $storeId !== null && $gate->allowsManagement($storeId, $user);
    }

    /* ============================================ M4-1 — identifiers, then paths, then the store */

    /**
     * PHASE 03 M4-1. THE ORDER OF THESE THREE QUESTIONS IS THE FIX.
     *
     * Every read action used to build a filesystem path out of the `{theme}` and `{slug}` route
     * parameters and `file_get_contents()` it before asking anything else. Two consequences, both
     * measured on this tree:
     *
     *   - NO CONTAINMENT. `ThemeFieldCatalog::themes()` applies `basename()` to a theme directory
     *     (`:246-249`); this controller applied none to either parameter, so the segments went
     *     into `base_path('themes/'.$theme.'/theme_json/'.$slug.'.json')` exactly as received.
     *   - A MISSING FILE WAS A 500, not a refusal: `file_get_contents()` on a path that does not
     *     exist raises a warning, the project promotes warnings to `ErrorException`, and the route
     *     answers 500 rather than "no such page".
     *
     * So a theme is now checked against the shipped catalogue and a page against the files that
     * actually exist, BEFORE any path is built, and the store is resolved through the gate rather
     * than `getCurrentStore()`.
     *
     * WHY THE PAGE IS VALIDATED AGAINST THE DIRECTORY AND NOT AGAINST `pages.json`, which is the
     * obvious choice and is wrong: `pages.json` is an INCOMPLETE INDEX. All three shipped themes
     * omit `homepage` and `terms-condition` from it while shipping `homepage.json` and
     * `terms-condition.json`, and `homepage.json` is read at runtime by `Product.php:586` and
     * `ApiController.php:5920`. Validating against the index would refuse real pages.
     */
    private function themeIsShipped(string $theme): bool
    {
        return in_array($theme, \App\Support\Theme\ThemeFieldCatalog::themes(), true);
    }

    /**
     * Decoded theme JSON for `$name`, or null when the identifier is not a plain file name that
     * exists under this theme. `basename($name) !== $name` rejects every separator and traversal
     * segment without needing to enumerate them.
     */
    private function readThemeJson(string $theme, string $name): ?array
    {
        if ($name === '' || basename($name) !== $name) {
            return null;
        }

        $path = base_path('themes/' . $theme . '/theme_json/' . $name . '.json');

        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The store this editor request may act on, or null with the gate's reason logged.
     *
     * NOT `getCurrentStore()`. That resolver returns the literal `1` for an operator whose
     * `current_store` is empty -- a fallback artefact, not a store anyone chose -- and
     * `storeIdForSelfService()` exists precisely to refuse that rather than guess.
     */
    private function editorStoreId(string $action): ?int
    {
        $gate = new \App\Support\Theme\ThemeEditorGate();
        $storeId = $gate->storeIdForSelfService();

        if ($storeId === null || ! $gate->allowsManagement($storeId)) {
            \Log::warning('Theme editor read refused.', [
                'action'  => $action,
                'user_id' => auth()->id(),
                'reason'  => $gate->reason(),
            ]);

            return null;
        }

        return $storeId;
    }

    public function themePages(Request $request, $theme)
    {
        if (! $this->mayManageThemes()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $theme = (string) $theme;

        if (! $this->themeIsShipped($theme)) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        $page_json = $this->readThemeJson($theme, 'pages');

        if ($page_json === null) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        return view('theme_customize.pages', compact('theme', 'page_json'));
    }

    public function themeCustomize(Request $request, $theme, $slug = null, $sub_slug = null)
    {
        if (! $this->mayManageThemes()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $theme = (string) $theme;

        if (! $this->themeIsShipped($theme)) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        $page_json = $this->readThemeJson($theme, 'pages');

        if ($page_json === null) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        /*
         * A MISSING `{slug}` FALLS BACK TO THE FIRST PAGE rather than being refused. The route
         * declares it optional (`routes/web.php:1443`), and every link in the shipped views passes
         * one, so this is reachable only by a hand-typed or bookmarked URL -- which used to build
         * `.../theme_json/.json`, raise a warning and answer 500.
         */
        if ($slug === null || $slug === '') {
            $slug = $page_json[0]['slug'] ?? null;
        }

        $theme_json = $slug === null ? null : $this->readThemeJson($theme, (string) $slug);

        if ($theme_json === null) {
            return redirect()->back()->with('error', __('Theme page not found.'));
        }

        $storeId = $this->editorStoreId('themeCustomize');

        if ($storeId === null) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $settings = getThemeSetting($storeId, $theme);

        if (empty($sub_slug)) {
            $sub_slug = $theme_json['sections'][0]['slug'] ?? null;
        }

        /*
         * PHASE 03 M4-7 -- THE VERSION CONTEXT THE EDITOR NEEDS TO SHOW DRAFT AND LIVE STATE.
         *
         * The baseline is ensured here rather than lazily on first publish, because this is the
         * first moment a merchant can SEE the versioning: without it the panel would show "nothing
         * published yet" for a store whose storefront has been live for months, and the history
         * would be empty in a way that reads as a bug. It is idempotent and writes nothing after
         * the first call.
         */
        $configuration = new \App\Services\Theme\ThemeConfigurationService();
        $configuration->ensureBaseline($storeId, $theme);

        $publishing = new \App\Services\Theme\ThemePublishingService();
        $liveVersion = $publishing->liveVersion($storeId, $theme);

        /* A fresh instance: `liveVersion()` and `history()` reset `refusal` but NOT `rejected`. */
        $history = (new \App\Services\Theme\ThemePublishingService())->history($storeId, $theme);

        $latestDraft = \App\Models\ThemeVersion::query()
            ->where('store_id', $storeId)
            ->where('theme_id', $theme)
            ->where('status', \App\Models\ThemeVersion::STATUS_DRAFT)
            ->orderByDesc('version_no')
            ->first();

        $storeSlug = \App\Models\Store::query()->whereKey($storeId)->value('slug');

        return view('theme_customize.customize', compact(
            'theme', 'slug', 'sub_slug', 'theme_json', 'page_json', 'settings',
            'liveVersion', 'latestDraft', 'history', 'storeSlug'
        ));
    }

    public function themeCustomizeUpdate(Request $request, $theme)
    {
        /*
         * PHASE 03 M4-2 HARDENING, found by independent review. `$theme` goes into
         * `'uploads/'.$theme` below and was only checked against the shipped catalogue LATER, deep
         * inside `writeSettings()` -> `resolveThemeId()`. That is precisely the asymmetry M4-1
         * removed from the three READ handlers and did not remove from the writer.
         *
         * CONTAINED ALREADY, so this is hardening and not a hole: `{theme}` cannot contain `/`
         * under the default route regex, the upload goes through `Storage::disk('theme')` whose
         * Flysystem v3 normaliser rejects `..`, the mimes rule blocks PHP uploads, and the caller
         * is an authorised theme manager by the time they arrive. Hoisted anyway, because "the
         * identifier is checked before the path is built" should be true of every handler in this
         * controller rather than most of them.
         */
        if (! $this->themeIsShipped((string) $theme)) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        // if (auth()->user() && auth()->user()->isAbleTo('Edit Theme')) {
            $data = $request->except('_token');
          
            foreach ($data as $key => $values) {
                if (strpos($key, '_repeater') !== false && is_array($values)) { // Check if key ends with _repeater and is an array
                    foreach ($values as $subKey => $value) {
                        if (! empty($value['image']) && gettype($value['image']) == 'object') {
                            /*
                             * SLUG THE CLIENT FILENAME. `getClientOriginalName()` is attacker- and
                             * merchant-controlled, and M3-C's validator refuses a stored path that
                             * is not `[A-Za-z0-9._/-]`. Without this the file is WRITTEN and the
                             * setting is then refused -- "my logo.png" or any Arabic filename, in a
                             * bilingual product, uploads successfully and silently does not apply.
                             * Measured: Str::slug('shaaar almtgr') transliterates rather than
                             * blanking, and 'etcpasswd' for '../../etc/passwd'.
                             */
                            $filenameWithExt = $value['image']->getClientOriginalName();
                            $filename = \Illuminate\Support\Str::slug(pathinfo($filenameWithExt, PATHINFO_FILENAME));
                            $filename = $filename !== '' ? $filename : 'image';
                            $extension = $value['image']->getClientOriginalExtension();
                            $fileNameToStore = $filename.'_'.time().'.'.$extension;

                            
                            $upload = Utility::upload_file($value, 'image', $fileNameToStore, 'uploads/'.$theme);
                            if ($upload['flag'] == 1) {
                                $url = $upload['url'];
                                $data[$key][$subKey]['image'] = $url; // Assign the URL back to the corresponding key
                            } else {
                                return response()->json(['msg' => 'error', 'error' => $upload['msg']]);
                            }
                        }
                        if (! empty($value['background_image']) && gettype($value['background_image']) == 'object') {
                            /* THE THIRD SITE. Missed by the first pass and found by an adversarial
                             * re-verification: `image` beside it was slugged and this one was not.
                             * Harmless only while this leaf is validated as free text rather than
                             * as a stored path -- which is an asymmetry, not a guarantee. */
                            $filenameWithExt = $value['background_image']->getClientOriginalName();
                            $filename = \Illuminate\Support\Str::slug(pathinfo($filenameWithExt, PATHINFO_FILENAME));
                            $filename = $filename !== '' ? $filename : 'image';
                            $extension = $value['background_image']->getClientOriginalExtension();
                            $fileNameToStore = $filename.'_'.time().'.'.$extension;

                            
                            $upload = Utility::upload_file($value, 'background_image', $fileNameToStore, 'uploads/'.$theme);
                            if ($upload['flag'] == 1) {
                                $url = $upload['url'];
                                $data[$key][$subKey]['background_image'] = $url; // Assign the URL back to the corresponding key
                            } else {
                                return response()->json(['msg' => 'error', 'error' => $upload['msg']]);
                            }
                        }
                    }
                    $data[$key] = json_encode($data[$key]); // Convert the repeater array to JSON
                }

                if ((strpos($key, '_image') !== false || strpos($key, '_logo') !== false || strpos($key, '_favicon') !== false) && is_object($values)) { // Check if key ends with _repeater and is an array
                    $image_data = $key;
                    /* Same reason as the repeater branch above: slug before storing, or the file
                     * lands on disk and the setting is refused. */
                    $filenameWithExt = $request->$image_data->getClientOriginalName();
                    $filename = \Illuminate\Support\Str::slug(pathinfo($filenameWithExt, PATHINFO_FILENAME));
                    $filename = $filename !== '' ? $filename : 'image';
                    $extension = $request->$image_data->getClientOriginalExtension();
                    $fileNameToStore = $filename.'_'.time().'.'.$extension;

                    $uplaod = Utility::upload_file($request, $image_data, $fileNameToStore, 'uploads/'.$theme);
                    if ($uplaod['flag'] == 1) {
                        $url = $uplaod['url'];
                        $data[$image_data] = $url;
                    } else {
                        return response()->json(['msg' => 'error', 'error' => $uplaod['msg']]);
                    }
                }
            }

            /*
             * PHASE 03 M3-C. One controlled write instead of a per-key loop into the table.
             *
             * WHAT THIS REPLACES, measured at M3-A and recorded as
             * docs/discovery/03-FEATURE-MATRIX.md:223 (HIGH/P0, *Theme settings write
             * authorization*):
             *
             *   - the `isAbleTo('Edit Theme')` check at the top of this method is COMMENTED OUT,
             *     while all four READ actions in this controller check -- an INVERTED guard, the
             *     reads locked and the writes open. Uncommenting it is not the fix: `Edit Theme`
             *     does not exist as a permission and `Manage Themes` is held by no role and no user
             *     in the fixture, so the naive repair locks every merchant out of their own editor.
             *   - there was no allowlist, so `$key` could be any request key and `$value` any
             *     string, and 43 settings reach the storefront through unescaped `{!! !!}` output.
             *   - the store came from `getCurrentStore()`, which hands a platform operator the
             *     literal store 1 -- which belongs to a MERCHANT.
             *
             * `ThemeEditorGate` tests the operator first (Laratrust's `isAbleTo()` alone REFUSES
             * the operator), proves store ownership, and refuses an operator who has named no
             * store. `ThemeSettingValidator` checks each value against the type the theme itself
             * declares and REJECTS rather than silently rewriting. The cache is flushed after
             * commit.
             */
            /*
             * THE FORM'S CONTROL KEYS ARE NOT SETTINGS, and writing them was a latent defect of its
             * own. `resources/views/theme_customize/customize.blade.php` posts five bare names
             * alongside the real fields:
             *
             *     slug              :192  a hidden field carrying the section key
             *     image             :289, :294, :341, :345  the file inputs' own names
             *     background_image  :356  the same
             *     menu, button_link       sub-inputs of composite field types
             *
             * None is a composed `{section}_{setting}` name, so none is a declared setting. Before
             * M3-C the per-key loop wrote them into `theme_customizes` as junk rows, which
             * `getThemeSetting()` would then merge into `$themeSettings['slug']` and friends. The
             * fixture has none only because it was seeded by script rather than through the form.
             *
             * They are dropped here rather than rejected, because reporting five "settings not
             * saved" on every save would be noise that teaches a merchant to ignore the warning
             * that matters.
             */
            $data = collect($data)
                ->except(['slug', 'image', 'background_image', 'menu', 'button_link'])
                ->all();

            $service = app(\App\Services\Theme\ThemeConfigurationService::class);
            $gate = new \App\Support\Theme\ThemeEditorGate();

            $written = $service->writeSettings(
                $gate->storeIdForSelfService(),
                (string) $theme,
                $data
            );

            if ($written === null) {
                /*
                 * The refusal reason is LOGGED, not shown. It is written for an engineer ("'x' is
                 * not a theme this installation ships"), it is English-only in a bilingual admin,
                 * and appending it to a translated string would hand an Arabic merchant a
                 * half-Arabic sentence. It also says more about the installation than a refused
                 * caller needs to know.
                 */
                \Log::warning('theme settings write refused', [
                    'reason' => $service->refusal(),
                    'theme' => $theme,
                    'user_id' => auth()->id(),
                ]);

                return redirect()->back()->with('error', __('Permission denied.'));
            }

            $rejected = $service->rejected();

            if ($rejected !== []) {
                /*
                 * Partial success is reported as such. Saying "Setting Saved Successfully" while
                 * silently dropping fields is how a merchant comes to believe a value is stored
                 * when it is not -- the same shape as the stale Flutter social-links defect.
                 */
                /*
                 * `__()` with a key present in BOTH en.json and ar.json, not `trans_choice` with an
                 * inline string. An inline `trans_choice` argument is not a translation key, so it
                 * renders in English for an Arabic merchant -- and `trans_choice` appears nowhere
                 * else in app/. The phrasing carries no count, which also sidesteps Arabic plural
                 * agreement rather than getting it wrong.
                 */
                return redirect()->back()
                    ->with('success', __('Setting Saved Successfully.'))
                    ->with('error', __('The following settings were not saved: :fields',
                        ['fields' => implode(', ', array_keys($rejected))]));
            }

            return redirect()->back()->with('success', __('Setting Saved Successfully.'));

        // } else {
        //     return redirect()->back()->with('error', __('Permission denied.'));
        // }
    }

    public function imageFileGet(Request $request)
    {
        if ($request->has('imgSrc')) {
            $imgSrc = $request->input('imgSrc');
            $imgUrl = get_file($imgSrc);

            return response()->json($imgUrl);
        } else {
            return response()->json(['error' => __('imgSrc parameter missing')], 400);
        }
    }

    public function changeOrder(Request $request, $theme, $slug = null, $sub_slug = null)
    {
        if (! $this->mayManageThemes()) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $theme = (string) $theme;

        /*
         * PHASE 03 M4-1. THE THEME IS CHECKED BEFORE THE PATH IS BUILT, which it was not: the
         * `in_array($theme, ThemeFieldCatalog::themes())` test below guarded only the ORDER LOOKUP,
         * while `pages.json` was read from an unvalidated `{theme}` segment forty lines earlier.
         * Half-validating one parameter for one of two uses reads as containment and is not.
         */
        if (! $this->themeIsShipped($theme)) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        $page_json = $this->readThemeJson($theme, 'pages');

        if ($page_json === null) {
            return redirect()->back()->with('error', __('Theme not found.'));
        }

        if ($slug === null || $slug === '') {
            $slug = $page_json[0]['slug'] ?? null;
        }

        /*
         * `$theme_json` WAS NEVER ASSIGNED IN THIS METHOD. The line read
         * `$sub_slug = $theme_json['sections'][0]['slug'] ?? null;` against an undefined variable,
         * and `??` swallowed the notice, so `$sub_slug` was unconditionally null whenever the route
         * omitted it -- a defect with no symptom, which is why it survived. The page JSON is now
         * actually loaded, so the default means what it says.
         */
        $theme_json = $slug === null ? null : $this->readThemeJson($theme, (string) $slug);

        if ($theme_json === null) {
            return redirect()->back()->with('error', __('Theme page not found.'));
        }

        if (empty($sub_slug)) {
            $sub_slug = $theme_json['sections'][0]['slug'] ?? null;
        }

        /*
         * EMPTY STRING, NOT NULL -- AND THIS IS HYGIENE, NOT A RENDERING FIX. The first version of
         * this comment claimed null made `order.blade.php:57`'s `explode(',', $orders)` render an
         * empty row that an empty string would not. MEASURED, and that is false:
         *
         *     explode(',', '')   => ['']   count=1
         *     explode(',', null) => ['']   count=1   identical: true
         *
         * Both render the same single empty row, so the output is unchanged for a store with no
         * saved ordering -- which is the normal case, not an error. What the empty string actually
         * removes is the PHP 8.1+ deprecation for passing null to a non-nullable string parameter.
         * Worth doing, not worth claiming more than it does.
         */
        $orders = '';
            /*
             * PHASE 03 M3-D. `theme_id` now EXISTS (2026_11_15_000100) and is nullable, so this
             * resolves theme-specific-first with a legacy fallback instead of ignoring the theme.
             *
             * M3-C had to remove a `theme_id` predicate from here because the column did not exist:
             * on MariaDB that was `ERROR 1054 Unknown column 'theme_id' in 'WHERE'` and the route
             * answered 500, while SQLite silently reinterpreted the identifier as a string literal
             * so no test could see it. Removing it fixed the 500 and left ordering SHARED ACROSS
             * THEMES. `resolveFor()` is the fix for that, and it carries the NULL-means-fallback
             * rule in one place.
             */
            /*
             * THROUGH THE GATE, NOT `getCurrentStore()` -- a review correction, and the asymmetry
             * was mine.
             *
             * The first M3-D version of this line passed `(int) getCurrentStore()`, the resolver
             * this whole phase exists to remove, while its write sibling `updateOrder()` fifty
             * lines down proved ownership through `ThemeEditorGate`. `getCurrentStore()` hands an
             * operator with an empty `current_store` the literal store 1, which belongs to a
             * MERCHANT.
             *
             * It was LATENT rather than live, and the reason is worth knowing because it is not in
             * this handler: the permission check above was what kept the operator out, since the
             * super-admin role is not granted `Manage Themes` by `Utility::addNewData()`
             * (`$superadminNewPermission` does not contain it). So the only thing standing between
             * a support engineer and a merchant's section ordering was an entry missing from a SEED
             * LIST.
             *
             * SUPERSEDED BY M4-2, and this paragraph is kept only as the record of why the gate
             * call below exists. The check above is now `mayManageThemes()`, which admits the
             * operator deliberately once they have named a store -- so the latency argument no
             * longer holds, and the gate call is what does the work rather than a seed-list
             * accident.
             *
             * A tenant boundary that depends on a seed list is not a tenant boundary. The gate
             * proves ownership of whatever it returns and refuses an operator who has named no
             * store, and `$theme` is validated against the shipped catalog for the same reason
             * `updateOrder()` validates it.
             */
        $gate = new \App\Support\Theme\ThemeEditorGate();
        $orderStoreId = $gate->storeIdForSelfService();
        $theme_order = null;

        if ($orderStoreId !== null && $gate->allowsManagement($orderStoreId)) {
            $theme_order = ThemeCustomizeOrder::resolveFor($orderStoreId, $theme, $slug);
        }
        if (! empty($theme_order)) {
            $orders = (string) $theme_order->orders;
        }

        /*
         * `P03-B-06`, 2026-12-06 — THE SCREEN'S DEFAULT LIST IS THE RENDERER'S, NOT `pages.json`'s.
         *
         * With no saved row this used to fall through to the view's
         * `if (empty($orders)) { $orders = $page['orders']; }`, and `pages.json`'s `orders` string
         * is a DIFFERENT list from the one the storefront permutes. The measurement is in
         * `StorefrontSectionOrder::ORDERABLE`'s docblock and it is not marginal: stylique offered
         * four sections the theme does not have and withheld four it does, techzonix shipped a
         * copy of the same string, and greentic offered nothing at all. So a merchant's first view
         * of their own page was wrong before they touched it.
         *
         * THE VIEW'S FALLBACK IS LEFT IN PLACE, deliberately. It is now only reachable for a
         * theme or page the catalogue has no entry for, where `pages.json` is the only statement
         * that exists — which is the behaviour that shipped, rather than an empty screen.
         */
        if ($orders === '') {
            $orders = implode(',', \App\Support\Theme\StorefrontSectionOrder::orderableFor($theme, (string) $slug));
        }

        return view('theme_customize.order', compact('theme', 'slug', 'sub_slug', 'page_json', 'orders'));
    }

    /**
     * PHASE 03 M3-C. Was an unguarded write: no permission check, no ownership check, and the store
     * from `getCurrentStore()`. Reached by ANY authenticated verified user with a POST to
     * `theme-customize/{theme}/order/update` (`routes/web.php:1447`, group
     * `['auth','xss','setlocate','verified']`) -- so zero-permission staff could reorder their
     * employer's storefront sections, and a platform operator with an empty `current_store` would
     * write to the literal store 1 -- a fallback artefact, not a store they chose. (This note used
     * to add "which belongs to a merchant". That is not established and is false on a clean seed,
     * where `PermissionTableSeeder.php:40-50` gives store 1 to the OPERATOR; see
     * `ThemeEditorGate::storeIdForSelfService()`. The refusal does not depend on the answer.)
     *
     * The GET sibling `changeOrder()` used to check `isAbleTo('Manage Themes')` and this one
     * checked nothing -- the inverted guard M3-A measured on this controller: the read locked, the
     * write open. M4-2 CLOSED THAT: both now resolve through `ThemeEditorGate::allowsManagement()`,
     * the read via `mayManageThemes()` and the write via the `theme.editor` middleware plus the
     * gate call below, so the two verbs can no longer disagree.
     *
     * THIS NOTE USED TO SAY `Manage Themes` IS HELD BY "no role and no user". That is true of the
     * TEST FIXTURE ONLY, and stating it unqualified invites the next reader to delete the check as
     * dead code. In production `Utility::addNewData()` grants it to the shared global `admin` role
     * (`Utility.php:3259`, granted at `:3287-3292`) and runs on login, so it is a LIVE permission.
     * `ThemeEditorGate.php:225-235` carries the full measurement; the correction was made there and
     * not propagated here, which is why this paragraph now exists.
     */
    public function updateOrder(Request $request, $theme)
    {
        $gate = new \App\Support\Theme\ThemeEditorGate();
        $storeId = $gate->storeIdForSelfService();

        if ($storeId === null || ! $gate->allowsManagement($storeId)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! in_array($theme, \App\Support\Theme\ThemeFieldCatalog::themes(), true)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * PHASE 03 M3-D. The write names the RESOLVED, AUTHORISED theme -- `$theme` has been checked
         * against `ThemeFieldCatalog::themes()` above, and `$storeId` came from the gate, not from
         * the request.
         *
         * AND IT KEYS ON THE THEME, which is the point of the column: a merchant reordering
         * stylique's home page must not reorder greentic's. Before M3-D this upserted on
         * `(store_id, page_slug)` and did exactly that.
         *
         * LEGACY ROWS ARE LEFT ALONE. This creates a theme-specific row the first time a merchant
         * reorders a page under a theme; the legacy `theme_id = NULL` row stays as the fallback for
         * every theme that has not been reordered yet. Nothing is migrated in place, so a rollback
         * of the column loses the attribution and keeps every `orders` value.
         */
        /*
         * PHASE 03 M4-9 — THE POSTED VALUES ARE VALIDATED AGAINST THE THEME, not trusted.
         *
         * `page_slug` and `orders` came straight from hidden inputs the client filled
         * (`order.blade.php:54-55`) and went into the row unexamined, so any authorised merchant
         * could store an arbitrary page name and arbitrary ordering content.
         *
         * WHAT IS VALIDATED, AND WHAT DELIBERATELY IS NOT. The page must be one the theme declares
         * AND marks `is_order` -- ordering applies to orderable pages only. The tokens are checked
         * against a UNION rather than against the section keys, and that is the whole subtlety:
         *
         *     MEASURED 2026-11-15
         *     stylique/home   declared 9   sections 10   phantom [top_category, article, logos]
         *                                                missing [logo, collection, blog, service]
         *     techzonix/home  declared 9   sections  9   phantom [top_category, bestseller, logos]
         *                                                missing [collections, logo, offer]
         *     greentic        declared NO orderable page at all. `P03-B-06` (2026-12-06) gave
         *                     home `is_order` and an `orders` string naming its REAL sections, so
         *                     this theme is the one whose declared half needs no union.
         *
         * The shipped `orders` strings DO NOT MATCH the real section keys. Validating tokens
         * against the sections would therefore reject each theme's own default ordering -- the
         * merchant's first reorder would be refused by the product's own data. So the accepted set
         * is "what the theme declares in `orders`" UNION "the sections that really exist", which
         * takes every legitimate value and still refuses an invented one.
         */
        $page = $this->orderablePage($theme, (string) $request->input('page_slug'));

        if ($page === null) {
            return redirect()->back()->with('error', __('Theme page not found.'));
        }

        $orders = $this->acceptableOrdering($theme, $page, (string) $request->input('orders'));

        if ($orders === null) {
            return redirect()->back()->with('error', __('That ordering is not valid for this page.'));
        }

        ThemeCustomizeOrder::updateOrCreate(
            ['store_id' => $storeId, 'theme_id' => $theme, 'page_slug' => $page['slug']],
            ['orders' => $orders]
        );

        return redirect()->back()->with('success', __('Order change successfully.'));
    }

    /**
     * PHASE 03 M3-C. The third unguarded writer, and the one the M3-B migration already named:
     * *"`makeActiveTheme` needs the same predicate. One check closes both."*
     * (`2026_11_13_000100_create_theme_versions_table.php:119-121`).
     *
     * It wrote `stores.theme_id` for `getCurrentStore()` with NO permission check, NO ownership
     * check and `$request->theme_id` behind nothing but `isset()`. Two consequences, both measured
     * elsewhere in this phase:
     *
     *   - an operator with an empty `current_store` gets the literal store 1, so the POST re-points
     *     a MERCHANT'S LIVE STOREFRONT to another theme;
     *   - an unvalidated `theme_id` is why `ThemeConfigurationService::resolveThemeId()` refuses to
     *     trust the stored column. `stores.theme_id` is `varchar(191)` while the request field is
     *     not length-checked, so a long value TRUNCATES SILENTLY on MySQL, and any unknown value
     *     makes `getThemeSetting()` fall back to `config('theme.active')`'s defaults -- the
     *     storefront silently renders someone else's theme.
     *
     * Validated against the shipped catalog, not against a pattern: an installation ships the themes
     * it ships.
     */
    public function makeActiveTheme(Request $request)
    {
        $gate = new \App\Support\Theme\ThemeEditorGate();
        $storeId = $gate->storeIdForSelfService();

        if ($storeId === null || ! $gate->allowsManagement($storeId)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $themeId = (string) $request->input('theme_id', '');

        if (! in_array($themeId, \App\Support\Theme\ThemeFieldCatalog::themes(), true)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        Store::where('id', $storeId)->update(['theme_id' => $themeId]);

        return redirect()->back()->with('success', __('Theme active set successfully'));
    }

    /**
     * The `pages.json` entry for a page this theme declares AND marks orderable, or null.
     *
     * @return array<string,mixed>|null
     */
    private function orderablePage(string $theme, string $slug): ?array
    {
        if ($slug === '' || basename($slug) !== $slug) {
            return null;
        }

        foreach ((array) $this->readThemeJson($theme, 'pages') as $entry) {
            if (is_array($entry)
                && ($entry['slug'] ?? null) === $slug
                && ! empty($entry['is_order'])) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The posted ordering, normalised, or null if it names anything the theme does not know.
     *
     * Duplicates are collapsed and order is preserved -- reordering is a permutation, so a repeated
     * token is a client bug rather than an intent to render a section twice.
     *
     * @param array<string,mixed> $page the `pages.json` entry
     */
    private function acceptableOrdering(string $theme, array $page, string $posted): ?string
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', $posted)), static fn ($t) => $t !== ''));

        if ($tokens === []) {
            return null;
        }

        $declared = array_filter(array_map('trim', explode(',', (string) ($page['orders'] ?? ''))));
        $sections = [];

        foreach ((array) $this->readThemeJson($theme, (string) $page['slug']) as $node) {
            foreach ($this->sectionKeys($node) as $key) {
                $sections[] = $key;
            }
        }

        $acceptable = array_unique(array_merge($declared, $sections));

        $seen = [];

        foreach ($tokens as $token) {
            if (! in_array($token, $acceptable, true)) {
                return null;
            }

            $seen[$token] = true;
        }

        return implode(',', array_keys($seen));
    }

    /** Section keys anywhere under a decoded page node; mirrors ThemeFieldCatalog's walker. */
    private function sectionKeys(mixed $node): array
    {
        $out = [];

        if (is_array($node)) {
            if (isset($node['settings']) && is_array($node['settings'])
                && (array_key_exists('key', $node) || array_key_exists('slug', $node))) {
                $out[] = (string) ($node['key'] ?? $node['slug']);
            }

            foreach ($node as $value) {
                $out = array_merge($out, $this->sectionKeys($value));
            }
        }

        return $out;
    }
}
