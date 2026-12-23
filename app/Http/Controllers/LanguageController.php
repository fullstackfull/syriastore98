<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Cookie;
use Session;
use Auth;
use App\Models\Utility;
use App\Support\Filesystem\ConfinedDirectory;
use App\Support\Filesystem\PathNotConfined;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\App;
use App\Models\AddOnManager;
use App\Facades\ModuleFacade as Module;
use Illuminate\Support\Facades\Cache;

class LanguageController extends Controller
{
    /**
     * F188 -- WHY THESE THREE HANDLERS NO LONGER FLUSH THE WHOLE CACHE.
     *
     * `Artisan::call('cache:clear')` stood as the FIRST statement of all three, and two of the
     * three routes are ANONYMOUS. Measured against `routes/web.php` and a brace-depth walk of its
     * groups:
     *
     *   GET change-language-store/{lang}  :1511  -> `web` only                    ANONYMOUS
     *   GET change-languages/{lang}       :387   -> `web` + `setlocate`           ANONYMOUS
     *   GET change-language/{lang}        :1308  -> inside `['auth','xss','setlocate','verified']`
     *
     * `web` carries no throttle (`bootstrap/app.php` appends guards, never a rate limiter). So an
     * unauthenticated GET -- repeatable, and needing no CSRF token because it is a GET -- emptied
     * the default cache store for every tenant at once. What lives there:
     *
     *   `gateway-return-claim:*`      the replay control for EVERY gateway return. Clearing it is
     *                                 what lets one capture be replayed into a second paid order:
     *                                 `claimGatewayReturn()` is `Cache::add()`, so a forgotten key
     *                                 is an un-taken claim.
     *   `paymera_pending_*`           a buyer mid-checkout loses the record their callback needs
     *                                 and meets "انتهت صلاحية جلسة الدفع" -- a captured payment
     *                                 with no order, i.e. F186's outcome reached by a stranger.
     *   `paymera_claim_*`, `paymera_lock_*`   F96's duplicate-order window, reopened.
     *
     * That is wider than the F188 row recorded (it named an operator enabling a module) and wider
     * than F186's analysis, which assumed a crash rather than a third party.
     *
     * WHAT REPLACES IT, AND WHAT THE FLUSH WAS AND WAS NOT FOR -- both corrected after review.
     *
     * `Utility::GetValByName()` USED TO cache each store's settings under `settings_store_<id>` with
     * `Cache::rememberForever()` (removed 2026-12-22: it kept only the first name asked for). Entries
     * written before that may still sit in a live cache table, so the forget below stays. It is
     * that one key, for the one store being changed, and it is ordered AFTER the `updateOrCreate`
     * calls, which the flush was not: the flush ran first, so a read landing in the gap re-cached
     * the OLD value *forever*. That ordering is a real improvement and it stands on its own.
     *
     * BUT AN EARLIER VERSION OF THIS NOTE SAID THE FLUSH WAS *THE ONLY WAY* THE `SITE_RTL` AND
     * `defult_language` ROWS BECAME VISIBLE, AND THAT IS FALSE. Review traced every caller:
     * nothing reads either name through `GetValByName()`. Its real callers read `CURRENCY`,
     * `CURRENCY_NAME`, `logo_dark` and the `is_*_enabled` flags. Direction and language come from
     * the UNCACHED `Utility::GetValueByName()` (`Utility.php:206-236`) at `layouts/app.blade.php:20`
     * and `layouts/theme_layout.blade.php:23`, from the uncached `Utility::Setting()` in
     * `layouts/guest.blade.php`, and from direct `Setting::where(...)` queries for the Flutter
     * app. So no renderer was ever served direction or labels from a cache the flush uniquely
     * reached. The forget is correct and cheap; it is not load-bearing, and claiming it was would
     * tell the next reader that removing it breaks a merchant's layout.
     *
     * `sideMenuCacheForget()` IS CURRENTLY A NO-OP, and that is also worth stating rather than
     * leaving as an implied control. It forgets `sidebar_menu_<id>` -- but a tree-wide search finds
     * that key ONLY in the three `Cache::forget()` calls inside the helper itself. Nothing in
     * `app/`, `resources/` or `packages/` ever WRITES it, `SidebarCustomization` contains no
     * `Cache::` call at all. The calls are kept, not deleted, because the per-user forget is the
     * right hook the moment a writer appears and because the helper also carries the `'all'` path
     * the module system uses -- but today they invalidate nothing. They dereference
     * `auth()->user()->type`, so they are called only where a user exists, never on the storefront
     * route.
     *
     * NOT CHANGED: `ModuleController`'s two `sideMenuCacheForget('all')` calls. Those are the
     * operator action the F188 row describes, they sit behind the module permission, and module
     * management is explicitly out of scope for this slice.
     *
     * =============================================================================================
     * WHAT THIS SLICE DOES **NOT** CLOSE, MEASURED ON A REAL DATABASE CACHE STORE.
     * =============================================================================================
     *
     * Review raised, and
     * `tests/Support/Security/bin/verify-model-cache-flush-scope-on-mysql.php` then MEASURED, that
     * the authenticated path still empties the whole cache in production -- for a reason that has
     * nothing to do with `cache:clear`:
     *
     *   - `App\Models\Setting` and `App\Models\User` both `use Cachable`, and
     *     laravel-model-caching flushes after every save (`ModelCaching.php:66-76`).
     *   - `Caching::cache()` tags the repository ONLY when the store is taggable
     *     (`Caching.php:95`). `ArrayStore` extends `TaggableStore`; `DatabaseStore` does not.
     *   - Production is `CACHE_STORE=database`.
     *
     * Measured on MariaDB 10.11 with the database store: ONE `Setting::updateOrCreate()` emptied
     * **4 of 4** seeded payment keys -- both `gateway-return-claim:*`, the `paymera_pending_*` and
     * the `paymera_claim_*`. The same write on the array store left all four. So the Feature test
     * beside this change passes because of `phpunit.xml`'s `CACHE_STORE=array`, and it could never
     * have said anything about production.
     *
     * SO: THE ANONYMOUS, UNTHROTTLED, CSRF-FREE WIPE IS CLOSED BY THIS SLICE -- neither anonymous
     * path writes a `Cachable` model (`changeLanquageStore` writes only a cookie and the session;
     * `changelanguage`'s writes are all inside `Auth::check()`). The AUTHENTICATED wipe is not
     * closed, and it is far wider than the language routes: `App\Models\Order` is `Cachable` too,
     * so in production any order save already empties every tenant's gateway-return claims. That
     * is a platform-wide defect in `Cachable` plus a non-taggable store, recorded separately, and
     * it is NOT what this change is. Do not read the comment above as "a language switch can no
     * longer empty the payment cache"; read it as "an anonymous one cannot".
     */
    public function changeLanquageStore($lang = '')
    {
        /*
         * `GAP-117`. REFUSE A VALUE THE APPLICATION CANNOT USE, RATHER THAN STORE IT.
         *
         * `$lang` is a ROUTE PARAMETER on an anonymous GET with no CSRF token, and it was written
         * straight into the session and a 1440-minute cookie. `SetLocate` then reads that session
         * key on EVERY request of the `web` group and hands it to `App::setLocale()`, which throws
         * on a value outside the translator's accepted byte set -- so `GET
         * /change-language-store/a!` made the storefront, `/`, `/login` and a signed-in merchant's
         * whole panel answer HTTP 500 until the cookie expired, and a GET can be fired at any
         * visitor from any third-party page. Measured 2026-12-05;
         * `App\Support\Localization\SafeLocale` carries the measurement and the two throwing
         * sites.
         *
         * The three resolvers are ALSO guarded, which is what actually closes the outage -- rows
         * written before this line still exist. This refusal is the other half: it stops the bad
         * value entering the session, the cookie and `users.language` at all, because three other
         * consumers read those without going through a resolver (`PaymentService` reads the cookie
         * at three sites).
         *
         * IT REFUSES ONLY WHAT WOULD HAVE THROWN. Every value that switches a language today --
         * `en`, `ar`, `fr`, and the non-tag values such as `english` that stores really hold -- is
         * acceptable and passes through unchanged, so no working switch changes behaviour.
         */
        if (! \App\Support\Localization\SafeLocale::isAcceptable($lang)) {
            return redirect()->back()->with('error', __('That is not a language this store can serve.'));
        }

        /* No flush and no forget: this handler writes NO setting at all -- only a cookie and the
           session, both of which `SetLocate`/`ThemeLanguage` read fresh on the next request. There
           is nothing cached for it to invalidate, and it is the anonymous storefront route. */
        Cookie::queue('LANGUAGE',$lang, 1440);
        Session::put(['LANGUAGE' => $lang]);
        return redirect()->back()->with('success', __('Language change successfully.'));
    }

    public function changeLanquage($lang)
    {
        /* `GAP-117`, the same refusal as `changeLanquageStore()` and for the same reason: this
           writes `users.language`, which `SetLocate` reads on every request of the `web` group and
           `EmailTemplateController` reads again. See that handler for the measurement. */
        if (! \App\Support\Localization\SafeLocale::isAcceptable($lang)) {
            return redirect()->back()->with('error', __('That is not a language this store can serve.'));
        }

        // Cookie::queue('LANGUAGE',$lang, 1440);
        // Session::put(['LANGUAGE' => $lang]);
        $user = auth()->user();
        $user->language = $lang;
        $user->save();

        $settingQuery = Setting::query();
        if ($lang == 'ar' || $lang == 'he') {
            (clone $settingQuery)->updateOrCreate(
                [
                'name' => 'SITE_RTL',
                'store_id' => getCurrentStore()
            ],
                [
                    'value'         => 'on',
                    'name'          => 'SITE_RTL',
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        } else {
            (clone $settingQuery)->updateOrCreate(
                [
                'name' => 'SITE_RTL',
                'store_id' => getCurrentStore()
            ],
                [
                    'value'         => 'off',
                    'name'          => 'SITE_RTL',
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }
        
        (clone $settingQuery)->updateOrCreate(
            [
            'name' => 'defult_language',
            'store_id' => getCurrentStore()
        ],
            [
                'value'         => $lang,
                'name'          => 'defult_language',
                'store_id'      => getCurrentStore(),
                'created_by'    => auth()->user()->id,
            ]
        );
        /* F188: forget exactly what was written, AFTER writing it. See the note above
           changeLanquageStore(). */
        Cache::forget('settings_store_' . getCurrentStore());
        sideMenuCacheForget();

        // Set the application locale to the selected language
        App::setLocale($lang);

        return redirect()->back()->with('success', __('Language change successfully.'));
    }

    public function changelanguage($lang = '')
    {
        /* `GAP-117`, the same refusal as `changeLanquageStore()` and for the same reason: the
           session, the cookie and -- for a signed-in caller -- `users.language` all reach
           `App::setLocale()` through `SetLocate` on every request of the `web` group. See that
           handler for the measurement. */
        if (! \App\Support\Localization\SafeLocale::isAcceptable($lang)) {
            return redirect()->back()->with('error', __('That is not a language this store can serve.'));
        }

        Cookie::queue('LANGUAGE',$lang, 1440);
        Session::put(['LANGUAGE' => $lang]);
       
        if(Auth::check()){            
            $user       = Auth::user();
            $user->language = $lang;
            $user->save();
            $settingQuery = Setting::query();
            if ($lang == 'ar' || $lang == 'he') {
                (clone $settingQuery)->updateOrCreate(
                    [
                    'name' => 'SITE_RTL',
                    'store_id' => getCurrentStore()
                ],
                    [
                        'value'         => 'on',
                        'name'          => 'SITE_RTL',
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id ?? 0,
                    ]
                );
            } else {
                (clone $settingQuery)->updateOrCreate(
                    [
                    'name' => 'SITE_RTL',
                    'store_id' => getCurrentStore()
                ],
                    [
                        'value'         => 'off',
                        'name'          => 'SITE_RTL',
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id ?? 0,
                    ]
                );
            }
            
            (clone $settingQuery)->updateOrCreate(
                [
                'name' => 'defult_language',
                'store_id' => getCurrentStore()
            ],
                [
                    'value'         => $lang,
                    'name'          => 'defult_language',
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id ?? 0,
                ]
            );

            /* F188: inside the authenticated branch, because that is the one that wrote settings.
               An anonymous caller reaches neither the writes nor the invalidation. */
            Cache::forget('settings_store_' . getCurrentStore());
            sideMenuCacheForget();
        }
        // Set the application locale to the selected language
        //App::setLocale($lang);
        return redirect()->back()->with('success', __('Language change successfully.'));
    }

    /**
     * P2.5 -- THE ROUTE SAYS THIS PARAMETER IS OPTIONAL AND THE SIGNATURE SAID IT WAS NOT.
     *
     * `routes/web.php:1391` declares `manage-language/{lang?}/{module?}`, so Laravel will route a
     * bare `/manage-language` here with no argument -- and this method required one, which is an
     * ArgumentCountError before a line of the body runs. MEASURED: HTTP 500 in all four
     * language/direction/theme combinations, while `/manage-language/en` answers 200.
     *
     * No shipped link reaches it that way: `partision/header.blade.php:410` passes
     * `auth()->user()->language` and `language/index.blade.php:48,55` pass `$currantLang`. So this
     * is a trimmed URL or a stale bookmark rather than a journey -- and a white error page is
     * still the wrong answer to one.
     *
     * The default is what every caller already passes: the signed-in user's language, falling
     * back to the application locale. Nothing about the populated path changes.
     */
    public function manageLanguage($currantLang = null, $module = 'General')
    {
        if(auth()->user() && auth()->user()->isAbleTo('Manage Language'))
        {
            $currantLang = $currantLang
                ?: (auth()->user()->language ?: app()->getLocale());

            $languages = Utility::languages();
            $settings = Setting::pluck('value', 'name')->toArray();
            if (!empty($settings['disable_lang'])) {
                $disabledLang = explode(',', $settings['disable_lang']);
            } else {
                $disabledLang = [];
            }

            if($module == 'General' ){
                $dir = base_path() . '/resources/lang/' . $currantLang;
                $arrLabel   = json_decode(file_get_contents($dir . '.json'));
            }else{
                $module = AddOnManager::where('module', $module)->first();
                if($module)
                {
                    $module= $module->module;
                    $this_module = Module::find($module);
                    $path =   $this_module->getPath();
                    $dir_module = $path.'/src/resources/lang/' . $currantLang;
                    $arrLabel   = json_decode(file_get_contents($dir_module . '.json'));
                    $dir = base_path() . '/resources/lang/' . $currantLang;
                }else{
                    return redirect()->back()->with('error', __('Please active this module.'));
                }
            }

            if(!is_dir($dir))
            {
                $dir = base_path() . '/resources/lang/en';
            }

            $arrFiles   = array_diff(
                scandir($dir), array(
                                    '..',
                                    '.',
                                )
            );
            $arrMessage = [];

            foreach($arrFiles as $file)
            {
                $fileName = basename($file, ".php");
                $fileData = $myArray = include $dir . "/" . $file;
                if(is_array($fileData))
                {
                    $arrMessage[$fileName] = $fileData;
                }
            }
            return view('language.index', compact('languages', 'currantLang', 'arrLabel', 'arrMessage','disabledLang','module'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /*
     * P2.5 -- THE SIBLING OF THE `manage-language` DEFECT, AND IT FAILS CLOSED RATHER THAN OPEN.
     *
     * `routes/web.php:1392` declares `store-language-data/{lang?}/{module?}`, so a bare
     * `POST /store-language-data` routes here with nothing bound and `$currantLang` has no value:
     * ArgumentCountError, HTTP 500. Both shipped callers pass it
     * (`language/index.blade.php:100,123`), so only a hand-made request arrives bare.
     *
     * A DEFAULT ALONE WOULD BE WORSE THAN THE 500. This method composes filesystem paths out of
     * `$currantLang`: with it empty, `$jsonFile` becomes `resources/lang/.json` -- a hidden file
     * at the lang root -- and `$langFolder` collapses from `resources/lang/<lang>` to
     * `resources/lang`, which already exists, so the per-file writes below land a directory higher
     * than any language. Writing files with no language segment is not a degraded version of this
     * feature; it is a different and worse one.
     *
     * So the default exists to make the parameter ABSENT-ABLE, and the body refuses immediately.
     * That keeps every legitimate call identical and turns the crafted one into a message instead
     * of either a stack trace or a stray write.
     */
    public function storeLanguageData(Request $request, $currantLang = null, $module = 'General')
    {
        if ($currantLang === null || trim((string) $currantLang) === '') {
            return redirect()->back()->with('error', __('Please choose a language first.'));
        }

        if(auth()->user() && auth()->user()->isAbleTo('Create Language'))
        {
            $Filesystem = new Filesystem();
            $dir        = base_path() . '/resources/lang';
            if($module == 'General' ){
                $dir = base_path() . '/resources/lang/';
                if(!is_dir($dir))
                {
                    mkdir($dir);
                    chmod($dir, 0777);
                }
                $jsonFile = $dir . "/" . $currantLang . ".json";
            }else{
                $modules = AddOnManager::where('module',$module)->first();
                if(!empty($modules))
                {
                    $this_module = Module::find($modules->module);
                    $path =   $this_module->getPath();
                    $dir_module = $path.'/src/resources/lang/';
                    if(!is_dir($dir_module))
                    {
                        mkdir($dir_module);
                        chmod($dir_module, 0777);
                    }
                    $jsonFile = $dir_module . "/" . $currantLang . ".json";
                    $dir = base_path() . '/resources/lang/';
                    if(!is_dir($dir))
                    {
                        mkdir($dir);
                        chmod($dir, 0777);
                    }
                }else{
                    return redirect()->back()->with('error', __('Please active this module.'));
                }
            }

            if(isset($request->label) && !empty($request->label))
            {
                /* THE WORDS SENT ARE LAID OVER THE FILE, NEVER PUT IN ITS PLACE [2026-12-22, R06]. The page has a field for
                   each of the more than 8,000 words, and PHP drops all fields after `max_input_vars` (1,000 by default)
                   without an error, so one press of Save threw away most of the translations of the whole platform. */
                $words = is_file($jsonFile) ? json_decode((string) file_get_contents($jsonFile), true) : [];
                $sent = array_filter((array) $request->label, fn ($word) => $word === null || is_string($word));
                if (! is_array($words)) {
                    return redirect()->back()->with('error', __('The language file cannot be read, so nothing was saved.'));
                }
                file_put_contents($jsonFile, json_encode(array_replace($words, $sent), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            }

            $langFolder = $dir . "/" . $currantLang;

            if(!is_dir($langFolder))
            {
                mkdir($langFolder);
                chmod($langFolder, 0777);
            }
            if(isset($request->message) && !empty($request->message))
            {
                /*
                 * ==========================================================================
                 * DO NOT IMPLEMENT `buildArray()` WITHOUT READING THIS FIRST. P2.5-CLOSURE.
                 * ==========================================================================
                 *
                 * `$fileName` IS AN ARRAY KEY FROM THE REQUEST BODY, unsanitised, concatenated
                 * straight into a path that ends `.php`. `message[../../../../public/x]` would
                 * write an attacker-chosen PHP file outside the lang tree -- arbitrary code
                 * execution for any principal holding `Create Language`.
                 *
                 * THE WRITE IS LATENT, NOT LIVE, AND ONLY BY ACCIDENT -- BUT THE 500 IS LIVE. `buildArray()` IS DEFINED
                 * NOWHERE IN THIS REPOSITORY -- the call below is its only occurrence in any PHP
                 * file. `LanguageController` inherits `Illuminate\Routing\Controller::__call`,
                 * which THROWS `BadMethodCallException`, so every request carrying a non-empty
                 * `message` dies on the line below BEFORE the `file_put_contents` under it ever
                 * runs. Measured by an independent review of the P2.5 closure changes; also
                 * recorded at docs/discovery/06-UI-UX-ASSESSMENT.md:528.
                 *
                 * THAT EXCEPTION IS REACHED THROUGH THE PRODUCT'S OWN FORM.
                 * language/index.blade.php:142-159 emits `name="message[<file>][<key>]..."` inputs
                 * for every PHP translation file a locale has, and 38 such files ship across
                 * resources/lang/<locale>/ (pt-br, pl and others). So an operator who opens one of
                 * those locales and saves gets HTTP 500, every time: the save path for PHP
                 * translation files is simply broken. Operator-only -- `Create Language` is
                 * denylisted in config/superadminaccess.php:9 -- but not theoretical.
                 *
                 * SO THE DANGEROUS CHANGE HERE IS THE HELPFUL-LOOKING ONE. Someone who notices
                 * the missing method and writes it -- a perfectly reasonable thing to do with a
                 * handler that 500s -- turns a dead branch into an arbitrary-`.php`-write
                 * primitive in the same commit. If that method is ever added, `basename($fileName)`
                 * and an allowlist of expected file names must land in the SAME change, along
                 * with escaping inside `buildArray()` itself for the values it serialises.
                 *
                 * NOT FIXED HERE on purpose: a guard on a branch that cannot execute is dead code
                 * too, and it would make the next reader believe the branch is live and reviewed.
                 * A named warning at the exact line where the damage would be done is worth more.
                 * `docs/security/P01-SECURITY-WORK-QUEUE.md` carries the queue entry.
                 */
                foreach($request->message as $fileName => $fileData)
                {
                    $content = "<?php return [";
                    $content .= $this->buildArray($fileData);
                    $content .= "];";
                    file_put_contents($langFolder . "/" . $fileName . '.php', $content);
                }
            }

            return redirect()->route('manage.language', [$currantLang])->with('success', __('Language save successfully.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function disableLang(Request $request)
    {
        $settingQuery = Setting::query();
        if (\Auth::user()->type == 'super admin') {
            $settings = Setting::where('store_id', getCurrentStore())->pluck('value', 'name')->toArray();
            // $disablelang  = '';
            if ($request->mode == 'off') {
                if (!empty($settings['disable_lang'])) {
                    $disablelang = $settings['disable_lang'];
                    $disablelang = $disablelang . ',' . $request->lang;
                } else {
                    $disablelang = $request->lang;
                }
                
                    (clone $settingQuery)->updateOrCreate(
                        [
                            'name' => 'disable_lang',
                            'store_id' => getCurrentStore()
                        ],
                        [
                            'value'         => $disablelang,
                            'name'          => 'disable_lang',
                            'store_id'      => getCurrentStore(),
                            'created_by'    => auth()->user()->id,
                        ]
                    );

                $data['message'] = __('Language Disabled Successfully');
                $data['status'] = 200;
                return $data;
            } else {
                $disablelang = $settings['disable_lang'];
                $parts = explode(',', $disablelang);
                while (($i = array_search($request->lang, $parts)) !== false) {
                    unset($parts[$i]);
                }
                (clone $settingQuery)->updateOrCreate(
                    [
                        'name' => 'disable_lang',
                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => implode(',', $parts),
                        'name'          => 'disable_lang',
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
                
                $data['message'] = __('Language Enabled Successfully');
                $data['status'] = 200;
                return $data;
            }
        }
    }

    public function createLanguage()
    {
        return view('language.create');
    }

    public function storeLanguage(Request $request)
    {
        
        if(auth()->user() && auth()->user()->isAbleTo('Create Language'))
        {               
            /*
             * P06-MOD-3. THE CODE IS VALIDATED BEFORE ANY PATH IS BUILT FROM IT.
             *
             * Found by independent adversarial review of `9a486500` -- the commit that confined
             * `DELETE /lang/{lang}` -- as the half that fix left open: "the extracted confinement
             * helper was applied to the delete door and not to the create door, which writes
             * `resources/lang/<raw POST value>` with no validation at all".
             *
             * `$request->code` is a POST BODY field. Unlike the `{lang}` route segment it is not
             * even constrained to `[^/]+`, so it could contain slashes, and this controller makes
             * no `validate()` call anywhere. It was lowercased and concatenated into three sinks:
             *
             *   \File::copy($langDir . 'en.json', $jsonFile)       a FILE WRITE at any path
             *   mkdir($dir); chmod($dir, 0777)                     a DIRECTORY CREATE, 0777
             *   $Filesystem->copyDirectory($langDir . 'en', $dir)  a RECURSIVE TREE WRITE
             *
             * Measured against this repository's own `base_path()`: `code = '../../public/x'`
             * resolves to `<base>/public/x` and `<base>/public/x.json` -- the WEBROOT -- and
             * `resources/lang/en` holds six `.php` files, so the recursive copy places executable
             * PHP wherever the code names. Gated by `isAbleTo('Create Language')`, so
             * operator-reachable rather than an escalation: the same disposition as the module
             * door (`c3010288`) and the delete door.
             *
             * ONE SEGMENT, REFUSED ON MISMATCH, NOT SANITISED. `safeSegment()` returns the
             * candidate unchanged or throws, so no later line can see a value this did not accept.
             *
             * WHY `within()` IS NOT ALSO CALLED HERE, asked and answered rather than assumed: it
             * resolves the target with `realpath()`, which is false for a path that does not exist
             * yet -- and a create door's target never exists. The property it would prove is
             * already established by construction, because `$langCode` is a single segment of
             * `[A-Za-z0-9_-]` concatenated onto a literal root.
             *
             * `strtolower()` AFTER the allowlist is a normalisation, not a sanitisation: lowering
             * a string that is already `[A-Za-z0-9_-]+` cannot reintroduce a separator, a `..` or
             * a NUL. It is kept because every shipped language directory is lowercase.
             *
             * NOT CHANGED, AND RECORDED RATHER THAN SILENTLY LEFT: the `chmod($dir, 0777)` below
             * makes a directory of `.php` files world-writable. That is pre-existing, it is not
             * what this slice was opened for, and tightening it could break deployments where the
             * web user differs from the user that ran this request. It is in
             * `docs/development/phase-6/PHASE-06-LANGUAGE-CREATE-CONFINEMENT.md` for the owner.
             */
            try {
                $code = ConfinedDirectory::safeSegment($request->code, 'language code');
            } catch (PathNotConfined $refusal) {
                return redirect()->back()->with(
                    'error',
                    __('A language code may contain only letters, numbers, hyphens and underscores.')
                );
            }

            $Filesystem = new Filesystem();
            $langCode   = strtolower($code);
            $langDir    = base_path() . '/resources/lang/';
            $dir        = $langDir;
            if(!is_dir($dir))
            {
                mkdir($dir);
                chmod($dir, 0777);
            }
            $dir      = $dir . '/' . $langCode;
            $jsonFile = $dir . ".json";
            \File::copy($langDir . 'en.json', $jsonFile);

            if(!is_dir($dir))
            {
                mkdir($dir);
                chmod($dir, 0777);
            }
            $Filesystem->copyDirectory($langDir . "en", $dir . "/");

            // Specify the path to your JSON file
            $filePath = base_path('resources/lang/language.json');

            // Read the existing JSON file and decode its contents into an array
            $jsonContents = File::get($filePath);
            $data = json_decode($jsonContents, true);

            /*
             * THE MANIFEST KEY IS THE DIRECTORY NAME -- A SECOND DEFECT, FOUND BY MEASURING THE
             * FIRST AND NOT BY THE REVIEW.
             *
             * This read `$data[$request->code]` while the directory above is
             * `strtolower($request->code)`, so `code=AR` created the directory `ar` and the
             * manifest key `AR`. Nothing afterwards can reconcile them: the switcher,
             * `manage.language` and `DELETE /lang/{lang}` each take ONE code and use it as both
             * the key and the directory name, so such a language is selectable and resolves to
             * nothing. The shipped tree already shows the cost of that drift -- `tr` is a manifest
             * key with no directory and `th` a directory with no manifest key.
             */
            $data[$langCode] = $request->name;

            // Encode the updated array back to JSON format
            $jsonContentsUpdated = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            // Write the JSON data back to the file, preserving the existing contents
            File::put($filePath, $jsonContentsUpdated);


            return redirect()->route('manage.language', [$langCode])->with('success', __('Language successfully created.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function destroyLang($lang)
    {        
        if(auth()->user() && auth()->user()->isAbleTo('Delete Language'))
        {
            $default_lang = config('platform.default_language') ?? 'en';

            /*
             * REFUSE THE DEFAULT AND THE FALLBACK, SERVER-SIDE.
             *
             * The only guard on this destructive action used to be the view: `language/index.blade.php`
             * hides the delete control for `$default_lang` (:8 and :22). A hidden button is not a
             * control -- this route is a plain GET/DELETE by language code, so the protection was one
             * crafted URL away, and the handler itself happily deleted the language it then reassigned
             * every affected user TO (`User::where('language', 'LIKE', $lang)->update(['language' =>
             * $default_lang])` below), leaving those users pointing at a directory that no longer exists.
             *
             * `fallback_locale` is refused as well as the default, because they can differ:
             * `config/app.php:83` is `env('APP_FALLBACK_LOCALE', 'en')`, and deleting whatever it names
             * breaks translation resolution platform-wide, not just for the users reassigned.
             *
             * Surfaced by independent review of F48/R2. That change moved this method's
             * `env('default_language')` to `config('platform.default_language')`, which on a cached
             * deployment changes the value from `null` (so 'en' was always the protected one) to
             * whatever `.env` says -- so a deployment with `default_language=ar` would have started
             * offering 'en' for deletion. The hole is pre-existing; the change altered which language
             * was exposed to it, which is reason enough to close it here rather than note it.
             */
            /*
             * THE NAME IS VALIDATED BEFORE ANYTHING IS COMPUTED FROM IT.
             *
             * P06-MOD-2. `$lang` is a raw route segment (`routes/web.php:1615`,
             * `Route::delete('/lang/{lang}')`) and the handler below built THREE things from it with
             * no `basename()`, no allowlist and no path check:
             *
             *   Utility::delete_directory($langDir . $lang)   a RECURSIVE delete
             *   unlink($langDir . $lang . '.json')            a single-file delete
             *   User::where('language', 'LIKE', $lang)        a LIKE pattern
             *
             * NO LINE NUMBERS, DELIBERATELY. This list carried `:607`, `:626` and `:628` -- true
             * when it was written and false two commits later, because the docblock above them
             * pushed every one of them down. The same rot was found by review in this slice's
             * evidence document, where three of four rows had gone stale. A statement is a stable
             * identifier; a line is not.
             *
             * The refusal above it only covers the default and fallback LANGUAGE CODES, so `.` and
             * `..` went straight through: `resources/lang/.` is the language directory itself, and
             * `resources/lang/..` is `resources/`. The single-file delete reached any `*.json` a
             * traversal could name -- `../../composer` resolves to `composer.json`. And an
             * unvalidated value reached a `LIKE` predicate, so one request could reassign the
             * language of more users than it named. CORRECTED AFTER REVIEW: an earlier draft of this
             * paragraph said validating the segment closed that, because `%` no longer survives. It
             * did not -- `_` is also a LIKE wildcard and the allowlist admits it. The predicate is
             * now `=`; the note at the statement itself has the measurement.
             *
             * LIVE REACHABILITY IS GENUINELY UNCERTAIN and is not claimed: nginx and Apache both
             * normalise `.` and `..` (and `%2e`) out of the URI before Laravel sees it, so the
             * traversal forms may be unreachable through a production web server while being
             * reachable from a test client or `php artisan serve`. The `LIKE` wildcard needs no
             * traversal at all. Gated by `isAbleTo('Delete Language')`, so operator-reachable
             * rather than an escalation -- the same shape, and the same severity, as the module
             * removal door fixed in `c3010288`.
             *
             * ONE VALIDATED VALUE IS THEN USED EVERYWHERE, so no later line can reintroduce the raw
             * segment. `safeSegment()` returns the candidate UNCHANGED or throws: it never rewrites,
             * because acting on a sanitised value would delete a language the caller did not name.
             */
            /*
             * EACH REFUSAL SAYS WHAT IT ACTUALLY REFUSED.
             *
             * CORRECTED AFTER REVIEW: both of this handler's new `catch` blocks reused, verbatim,
             * the message written for the default/fallback refusal -- so an operator who typed a
             * malformed code was told the language is the default or the fallback, which is false,
             * and it is the only feedback the screen gives. Three distinct conditions now carry
             * three distinct messages.
             */
            try {
                $lang = ConfinedDirectory::safeSegment($lang, 'language code');
            } catch (PathNotConfined $refusal) {
                return redirect()->back()->with(
                    'error',
                    __('A language code may contain only letters, numbers, hyphens and underscores.')
                );
            }

            $protected = array_filter(array_unique([
                $default_lang,
                config('app.fallback_locale'),
            ]));

            if(in_array($lang, $protected, true))
            {
                return redirect()->back()->with(
                    'error',
                    __('This language cannot be deleted: it is the default or the fallback language.')
                );
            }

            $langRoot = base_path('resources/lang');
            $langDir      = $langRoot . DIRECTORY_SEPARATOR;
            if(is_dir($langDir))
            {
                /*
                 * CONFINED AND CANONICAL, OR NOT DELETED AT ALL.
                 *
                 * `$lang` now holds only `[A-Za-z0-9_-]`, so a traversal can no longer be smuggled
                 * through the name -- but `within()` is still what makes the RECURSION safe: it
                 * resolves symlinks, so a `resources/lang/<code>` that is a link pointing out of the
                 * tree is refused instead of followed, and a target that resolves to the language
                 * root itself is refused separately because handed to a recursive delete it would
                 * take EVERY language rather than one.
                 *
                 * CONDITIONAL ON THE DIRECTORY EXISTING, deliberately. A language registered in
                 * `language.json` with no directory on disk is a real state, and refusing the whole
                 * request for it would make that orphan impossible to clean up -- which the old code
                 * could do, because `delete_directory()` returns true for a missing path. So the
                 * NAME is validated unconditionally above and the CONFINEMENT governs only the
                 * filesystem step.
                 */
                if (is_dir($langDir . $lang)) {
                    try {
                        $confined = ConfinedDirectory::within(
                            $langRoot,
                            $lang,
                            'language root',
                            'language directory'
                        );
                    } catch (PathNotConfined $refusal) {
                        return redirect()->back()->with(
                            'error',
                            __('This language directory cannot be deleted safely: it does not resolve to a single language inside the language folder.')
                        );
                    }

                    Utility::delete_directory($confined);
                }

                // Specify the path to your JSON file
                $filePath = base_path('resources/lang/language.json');

                // Read the contents of the existing JSON file and decode it into an array
                $jsonContents = File::get($filePath);
                $data = json_decode($jsonContents, true);

                // Remove the data based on the key
                $keyToRemove = $lang;
                unset($data[$keyToRemove]);

                // Encode the updated array back to JSON format
                $jsonContentsUpdated = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

                // Write the JSON data back to the file, replacing the existing contents
                File::put($filePath, $jsonContentsUpdated);


                /*
                 * GUARDED, BECAUSE THE UNGUARDED FORM WAS A 500. `unlink()` on a missing path emits
                 * a warning, which Laravel promotes to `ErrorException` -- so deleting a language
                 * whose `<code>.json` had already gone threw AFTER `language.json` had been
                 * rewritten, leaving the operator a 500 and a half-done removal. The path itself is
                 * safe now (`$lang` is the validated segment), and no confinement check is needed
                 * for a single-file `unlink`: on a symlink it removes the LINK, not the target.
                 */
                $langFile = $langDir . $lang . '.json';

                if (is_file($langFile)) {
                    unlink($langFile);
                }
                // update user that has assign deleted language.
                /*
                 * `=`, NOT `LIKE`, AND `_` IS WHY.
                 *
                 * FOUND BY INDEPENDENT ADVERSARIAL REVIEW OF THE COMMIT THAT WROTE THE COMMENT ABOVE,
                 * after it had already been pushed. That comment claimed validating the segment
                 * closes the LIKE wildcard, because `%` no longer survives. Half true, and therefore
                 * false: `safeSegment()` accepts `^[A-Za-z0-9_-]+$`, which refuses `%` and ADMITS
                 * `_` -- and `_` is a single-character LIKE wildcard.
                 *
                 * MEASURED: `safeSegment('__')` returns `'__'` unchanged and `safeSegment('e_')`
                 * returns `'e_'`; only `%` throws. The query built as `where "language" LIKE ?` with
                 * the binding `__`, and parameterisation binds the VALUE without neutralising LIKE
                 * metacharacters, so the engine still expanded it.
                 *
                 * WHAT IT COST. 15 of the 16 shipped `resources/lang` directories are exactly two
                 * characters (ar, da, de, en, es, fr, he, it, ja, nl, pl, pt, ru, th, zh), so
                 * `LIKE '__'` matched all of them. `User` has ZERO global scopes and is absent from
                 * `config/tenancy.php`'s `scoped_models` (both measured), so the write crossed EVERY
                 * TENANT. And this statement sits OUTSIDE the `is_dir($langDir . $lang)` block above,
                 * so `DELETE /lang/__` deleted nothing, ran no confinement check, reassigned every
                 * matching user platform-wide, and answered "Language Deleted Successfully." `e_` was
                 * sharper still: it matched `es` as well as the protected `en`.
                 *
                 * `=` is what the intent always was and nothing is lost -- MySQL's default collation
                 * is already case-insensitive, so a code is still matched irrespective of case, and
                 * the one thing that changes is that it matches ONE code instead of a pattern.
                 */
                User::where('language', $lang)->update(['language' => $default_lang]);
            }
            return redirect()->route('manage.language', $default_lang)->with('success', __('Language Deleted Successfully.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
}
