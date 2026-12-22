<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use DB;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\File;
use Qirolab\Theme\Theme;
use App\Mail\CommonEmailTemplate;
use App\Models\EmailTemplateLang;
use App\Models\WhatsappMessage;
use Twilio\Rest\Client;
use App\Models\{Country, City, Role, Permission, State, SubCategory};
use Workdo\AuctionProduct\app\Models\AuctionProductOrder;
use Workdo\ProductAffiliate\app\Models\AffiliateSetting;
use Workdo\ProductAffiliate\app\Models\AffiliateTransaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Utility extends Model
{
    use HasFactory, Cachable;


    public static function Setting($store_id = null)
    {
        // Default values for settings
        $defaults = [
            'date_format' => 'Y-m-d',
            'is_cod_enabled' => 'on',
            'is_bank_transfer_enabled' => 'on',
            'CURRENCY_NAME' => 'USD',
            'CURRENCY' => '$',
            'title_text' => (env('APP_NAME') ?? 'Ecommercego saas'),
            'footer_text' => (env('APP_NAME') ?? 'Ecommercego saas'),
            'SITE_RTL' => 'off',
            'cust_theme_bg' => 'on',
            'cust_darklayout' => 'off',
            'color' => 'theme-3',
            'site_date_format' => 'M j, Y',
            'site_time_format' => 'g:i A',
            'logo_light' => 'storage/uploads/logo/logo-light.png',
            'logo_dark' => 'storage/uploads/logo/logo-dark.png',
            'favicon' => 'storage/uploads/logo/favicon.png',
            'theme_logo' => 'storage/uploads/logo/logo.png',
            'invoice_logo' => 'storage/uploads/logo/logo.png',
            'theme_favicon' => 'storage/uploads/logo/Favicon.png',
            'metakeyword' => '',
            'metadesc' => '',
            'google_analytic' => '',
            'fbpixel_code' => '',
            'storejs' => '',
            'storecss' => '',
            'storage_setting' => 'local',
            'local_storage_validation' => 'jpg,jpeg,png,csv,svg,pdf',
            'local_storage_max_upload_size' => '2048000',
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
            'MAIL_DRIVER' => '',
            'MAIL_HOST' => '',
            'MAIL_PORT' => '',
            'MAIL_USERNAME' => '',
            'MAIL_PASSWORD' => '',
            'MAIL_ENCRYPTION' => '',
            'MAIL_FROM_NAME' => '',
            'MAIL_FROM_ADDRESS' => '',
            'MAIL_PASSWORD' => '',
            'enable_storelink' => 'on',
            'enable_domain' => 'off',
            'domains' => '',
            'enable_subdomain' => 'off',
            'subdomain' => '',
            'metaimage' => 'themes/stylique/theme_img/img_1.png',
            'enable_cookie' => '',
            'necessary_cookies' => '',
            'cookie_logging' => 'on',
            'cookie_title' => 'on',
            'cookie_description' => 'We use cookies!',
            'strictly_cookie_title' => 'Hi, this website uses essential cookies to ensure its proper operation and tracking cookies to understand how you interact with it.',
            'strictly_cookie_description' => 'Strictly necessary cookies',
            'more_information_description' => 'These cookies are essential for the proper functioning of my website. Without these cookies, the website would not work properly',
            'more_information_title' => 'For any queries in relation to our policy on cookies and your choices, please',
            'contactus_url' => '#',
            'chatgpt_key' => '',
            'disable_lang' => '',
            'display_landing' => 'on',
            'SIGNUP' => 'on',
            'additional_notes' => 'off',
            'is_checkout_login_required' => 'off',
            'notification' => '[]',
            'stock_management' => 'off',
            'low_stock_threshold' => '2',
            'out_of_stock_threshold' => '0',
            'email_verification' => 'off',
            'store_address' => '',
            'store_city' => '',
            'store_state' => '',
            'store_city' => '',
            'store_zipcode' => '',
            'store_country' => '',
            'whatsapp_phone_number_id' => '',
            'whatsapp_access_token' => '',
            'twilio_setting_enabled' => '',
            'twilio_sid' => '',
            'twilio_token' => '',
            'twilio_from' => '',
            'twilio_notification_number' => '',
            'sms_setting_enabled' => '',
            'theme_image' => ''

        ];

        $array = []; // Initialize the array
        // Initialize $array with default values
        $array = $defaults;


        // Check if the user is authenticated
        if (\Auth::check()) {
            $user = auth()->user();
            $storeId = getCurrentStore();

            // Determine conditions based on user type
            $conditions = ($user->type == 'admin' || $user->type == 'super admin')
                ? ['created_by' => $user->id, 'store_id' => $storeId]
                : ['created_by' => $user->creatorId(), 'store_id' => $storeId];

            // Fetch settings data from the database
            $data = Setting::where($conditions)->get();

            /*
             * P1-SEC-11 criterion 1. THIS FALLBACK USED TO BORROW ANOTHER STORE'S ROWS:
             * `Setting::where('created_by', 1)->get()` with NO store predicate is every row owned
             * by user id 1 across EVERY store, folded into one array in row order, so the last row
             * of each name won. MEASURED (ShippingLabelStoreSettingsTest): a label for merchant A's
             * own order printed store B's address. MEASURED AGAIN here, and it is worse than the
             * row recorded: store A also resolved store B's MAIL_PASSWORD, so this was a credential
             * crossing tenants and not only a wrong address.
             *
             * THE STORE PREDICATE IS KEPT. A store with no rows of its own now gets the defaults
             * this method already built above, which is deterministic and its own; the old answer
             * depended on the order of other tenants' rows.
             *
             * WHY HERE RATHER THAN AT THE HANDLER, and this is the reason the shipping-label fix
             * was not enough: the same array reaches the VENDORED order documents --
             * AuctionProduct's shipping label, LotteryPrizes' order views and
             * AutomaticOrderPrinting's ten templates all call Utility::Setting() and all render
             * `store_address` and its siblings. packages/workdo/ must never be edited, so no
             * per-handler override can reach them; this host helper they share can.
             *
             * IT IS A CONTRACT CHANGE and is stated as one. Every store created through
             * StoreController is seeded by defaultSetting() (:148, :305), so the branch is reached
             * only by a store created outside that path, one whose rows were deleted, or one whose
             * rows carry a different `created_by` than the viewer resolves -- the shape the label
             * defect was measured in.
             */
            if (count($data) == 0) {
                $data = Setting::where('created_by', 1)->where('store_id', $storeId)->get();
            }

            // Populate $array with retrieved settings
            foreach ($data as $row) {
                $array[$row->name] = $row->value;
            }
        } else {
            // Fetch default settings for unauthenticated users
            if ($store_id !== null) {
                // Fetch settings based on the provided store_id and theme_id
                $data = Setting::where('store_id', $store_id)
                        ->get();
            } else {
                // Fallback to default settings for unauthenticated users
                $data = Setting::where('created_by', 1)
                        ->where('store_id', 1)
                        ->get();
            }

            // Populate $array with retrieved settings
            foreach ($data as $row) {
                $array[$row->name] = $row->value;
            }
        }
        return $array;
    }

    public static function GetValueByName($name = '', $store_id = '')
    {
        // Set the store_id if not provided: the web-guard store, else the one the request is addressed to (P1-SEC-18 F4, see getRouteStoreId())
        $store_id = !empty($store_id) ? $store_id : (getCurrentStore() ?: getRouteStoreId());
        $return = null;
        if (!empty($name)) {
            // Initialize the query
            $query = Setting::query();

            // Apply the store_id condition only if it's not empty
            if (!empty($store_id)) {
                $query->where('store_id', $store_id);
            }

            // Return the result as an associative array (pluck)
            $settings =  $query->pluck('value', 'name')->toArray();

            // Check if the setting exists in the cached data
            if (isset($settings[$name])) {
                $return = $settings[$name];
            } else {
                // If the setting is not found, fall back to the utility settings
                $utility_setting = Self::Setting($store_id);
                if (!empty($utility_setting[$name])) {
                    $return = $utility_setting[$name];
                }
            }
        }

        return \App\Payments\RetiredGateways::providerForEnableKey($name) !== null ? 'off' : \App\Support\Money\CurrencySymbol::cleanSetting($name, $return); // P1-SEC-80 round 4: a symbol or a code is cleaned where it is read
    }

    public static function GetValByName($name = '', $store_id = '')
    {
        $store_id = !empty($store_id) ? $store_id : getCurrentStore();
        $return = '';

        if (!empty($name)) {
            // NOT CACHED HERE (R-FINAL 2026-12-22). This was a rememberForever() under the
            // store-wide key `settings_store_<id>` whose closure loaded ONE name, so the entry held
            // only whichever name was asked for first. Every other name fell through to the
            // defaults, and nothing forgot the entry when a merchant saved a setting. MEASURED on
            // api/v1/{slug}/config: a dinar store answered {code: KD, name: USD}.
            // `Setting` is a cached model that flushes on write, which is all the caching needed.
            //
            // No store, no row: without the predicate every store's rows matched and the last one won,
            // so a payment page could show another store's logo. The platform's own value is used below.
            $stored = empty($store_id) ? [] : Setting::query()
                ->where('name', $name)
                ->where('store_id', $store_id)
                ->pluck('value', 'name')
                ->toArray();

            // Not found: this store's defaults. With no argument Setting() answers a guest with store
            // 1's rows, so a store with no currency row reported store 1's currency.
            if (isset($stored[$name])) {
                $return = $stored[$name];
            } else {
                $utility_setting = Self::Setting($store_id ?: null);
                if (!empty($utility_setting[$name])) {
                    $return = $utility_setting[$name];
                }
            }
        }

        return \App\Payments\RetiredGateways::providerForEnableKey($name) !== null ? 'off' : $return;
    }

    public static function dateFormat($date)
    {
        $settings = Utility::GetValueByName('site_date_format');

        return self::formatMomentForLocale($date, $settings);
    }

    /**
     * The merchant's own TIME format, in the merchant's own language. `J183` / `GAP-531`.
     *
     * THIS METHOD DID NOT EXIST, AND THAT WAS THE WHOLE DEFECT. `setting/system_setting.blade.php`
     * offers three time formats, `SettingController::SystemSettings()` stores the choice and
     * `defaultSetting()` seeds `g:i A` into every store -- and nothing in `app/`,
     * `resources/views/` or `packages/workdo/` ever formatted a time with the value. A merchant
     * could pick the 24-hour clock, save it, and every clock in the panel stayed on whatever
     * literal its view had been written with. The owner ruled: *"Implement the declared time-format
     * preference correctly."* (`J183`.)
     *
     * IT IS `dateFormat()`'s SIBLING ON PURPOSE, not a second implementation, so a time gets
     * `formatMomentForLocale()`'s Carbon `translatedFormat()` exactly as a date does. That is not
     * decoration: `date('g:i A')` emits a LATIN `PM` whatever the locale is, which is the defect
     * `P2.5-PKG-M` fixed for dates (a Latin `Nov 6, 2026` inside a right-to-left line) and which a
     * plain `date()` call here would have reintroduced for two of the three offered formats.
     *
     * THE DEFAULT IS THE SHIPPED ONE, AND THE FALLBACK MATTERS MORE THAN IT LOOKS.
     * `formatMomentForLocale('')` answers `''` by design -- an unusable format must not throw --
     * so without this limb a store with no `site_time_format` row would print a BLANK where a time
     * used to be, which is every store created before the setting existed. `g:i A` is the value
     * `defaultSetting()` seeds and `Utility::Setting()`'s own defaults bag carries.
     */
    public static function timeFormat($date)
    {
        $format = (string) Utility::GetValueByName('site_time_format');

        return self::formatMomentForLocale($date, $format !== '' ? $format : 'g:i A');
    }

    /**
     * A date and a time, each with its OWN stored pattern. `J183` / `GAP-531`.
     *
     * WHY THIS EXISTS RATHER THAN A VIEW JOINING THE TWO CALLS: two panel views printed
     * `->format('Y-m-d H:i')` whole, so the DATE half was ignoring `site_date_format` as well --
     * a second finding from the same census, and one that contradicted the Date Format control's
     * own instruction ("The pattern every date in this panel is printed with"). One method means
     * the join is written once and a view carries no literal at all.
     */
    public static function dateTimeFormat($date)
    {
        $formatted = trim(self::dateFormat($date) . ' ' . self::timeFormat($date));

        return $formatted;
    }

    /**
     * P2.5-PKG-M -- the merchant's own date format, in the merchant's own language.
     *
     * FOUND BY LOOKING AT THE ORDER LIST at 390px in Arabic: every row read `Nov 6, 2026`, a Latin
     * month abbreviation inside a right-to-left line, and the status chip read `معلق : Nov 6, 2026`
     * -- an Arabic status and a Latin date in one control.
     *
     * THE CAUSE IS `date()`, WHICH IS NOT LOCALE-AWARE AT ALL. It emits English month and day names
     * whatever the application locale is; no setting changes that, and the only fix is a different
     * formatter. Carbon's `translatedFormat()` takes THE SAME `date()` format characters and
     * translates only the textual ones, so `site_date_format` keeps working exactly as configured:
     *
     *     date('M j, Y')                      Nov 6, 2026
     *     translatedFormat('M j, Y')  en      Nov 6, 2026            <- byte-identical
     *     translatedFormat('M j, Y')  ar_SY   تشرين الثاني 6, 2026
     *
     * The English half is not a hope: MerchantDateFormatTest asserts byte-identity across a format
     * set that exercises every textual token `date()` can emit.
     *
     * `ar_SY`, NOT `ar`, for the reason P2.5-PKG-L recorded on the customer timeline -- the generic
     * Arabic locale gives the transliterated Gregorian names (`نوفمبر`), the Syrian variant gives
     * the Levantine ones a merchant here actually writes (`تشرين الثاني`). Set PER INSTANCE, never
     * with `Carbon::setLocale()`, which would reach every date in the process.
     *
     * THE ARITHMETIC IS DELIBERATELY `strtotime()` AND A TIMESTAMP, not `Carbon::parse()`. An
     * unusable value must behave EXACTLY as it did: `strtotime(null)` is false, `date($f, false)`
     * is the epoch, and callers already guard that themselves -- OrderDataTable carries a
     * `hasDate()` check and a docblock about precisely this. Parsing instead would throw, or
     * answer `now()`, and either one moves a goalpost somebody is already standing on.
     *
     * NOT APPLIED TO THE OTHER TWO COPIES OF THIS FUNCTION, and that is a scope decision rather
     * than an oversight. `User::dateFormat()` has the same bug, but four of its seven call sites
     * are the API -- Api\DashboardController:7461/7464/7472/7473 return `plan_expire_date` and
     * `trial_expire_date` to the Flutter app, which DISPLAYS them verbatim and never parses them
     * (my_plan_widget.dart:128). Localising would help rather than break, but the server's locale
     * is not necessarily the app's, and public API compatibility is the owner's call.
     * `Customer::dateFormat()` has zero call sites anywhere in the repository.
     */
    public static function formatMomentForLocale($date, $format)
    {
        $format = (string) $format;

        if ($format === '') {
            return '';
        }

        $timestamp = is_numeric($date) ? (int) $date : (int) @strtotime((string) $date);

        $locale = (string) app()->getLocale();
        $locale = str_starts_with($locale, 'ar') ? 'ar_SY' : $locale;

        return \Carbon\Carbon::createFromTimestamp($timestamp, date_default_timezone_get())
            ->locale($locale)
            ->translatedFormat($format);
    }

    public static function success($data = [], $message = "successfull", int $code = 200, $count_data = '')
    {
        $res_array = [
            'status' => 1,
            'message' => $message,
            'data' => $data
        ];

        if ($count_data != '') {
            $count_data_ARRAY['count'] = $count_data;
            $res_array = array_merge($count_data_ARRAY, $res_array);
        }
        return $res_array;
    }

    public static function error($data = [], $message = 'fail', int $code = 200, $status = 0, $count_data = '')
    {
        $res_array = [
            'status' => $status,
            'message' => $message,
            'data' => $data
        ];

        if ($count_data != '') {
            $count_data_ARRAY['count'] = $count_data;
            $res_array = array_merge($count_data_ARRAY, $res_array);
        }
        return $res_array;
    }

    protected static function getStorageSettings()
    {
        // Retrieve storage settings from the database
        $settings = Setting::where('store_id', 1)->pluck('value', 'name')->toArray();

        // If the 'storage_setting' key is not set, try to get default settings
        if (!isset($settings['storage_setting'])) {
            $defaultSettings = self::getDefaultStorageSettings();
            $settings += $defaultSettings;
        }

        return $settings;
    }

    protected static function getDefaultStorageSettings()
    {
        // Define default settings if 'storage_setting' is not set
        return [
            'storage_setting' => 'local',
            // Add other default settings here
        ];
    }

    public static function upload_file($request, $key_name, $name, $path, $custom_validation = [], $image = '')
    {
        try {
            $store_id = getCurrentStore() ?? 1;
            $settings = Setting::where('created_by', 1)->pluck('value', 'name')->toArray();
            if (!isset($settings['storage_setting'])) {
                $settings = Utility::Setting();
            }

            if (!empty($settings['storage_setting'])) {
                if ($settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.endpoint' => 'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com'
                        ]
                    );

                    $max_size = !empty($settings['wasabi_max_upload_size']) ? $settings['wasabi_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['wasabi_storage_validation']) ? $settings['wasabi_storage_validation'] : '';
                } else if ($settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $settings['s3_key'],
                            'filesystems.disks.s3.secret' => $settings['s3_secret'],
                            'filesystems.disks.s3.region' => $settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $settings['s3_bucket'],
                            'filesystems.disks.s3.use_path_style_endpoint' => false,
                        ]
                    );
                    $max_size = !empty($settings['s3_max_upload_size']) ? $settings['s3_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['s3_storage_validation']) ? $settings['s3_storage_validation'] : '';
                } else {
                    $max_size = !empty($settings['local_storage_max_upload_size']) ? $settings['local_storage_max_upload_size'] : '2048';

                    $mimes =  !empty($settings['local_storage_validation']) ? $settings['local_storage_validation'] : '';
                }


                $file = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->$key_name);

                // P1-SEC-73 (upload_file): ONE decision for every caller -- see App\Services\PlatformUploadPolicy. This was `mimes:<list>` and `max:` alone, built only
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

                    // P1-SEC-71 (upload_file): a stranger's upload never replaces a file that is already there -- see PlatformUploadPolicy::nonReplacingName().
                    $name = \App\Services\PlatformUploadPolicy::nonReplacingName($settings['storage_setting'] == 'local' ? 'theme' : (string) $settings['storage_setting'], (string) $path, $name);

                    if ($settings['storage_setting'] == 'local') {
                        $path = Str::finish($path, '/');
                        createAndSetPermissionsRecursively($path, 'theme');
                       
                        $image = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->file($key_name));
                        $written = \Storage::disk('theme')->putFileAs(
                            $path,
                            $image,
                            $name
                        );
                        // P1-SEC-73 (upload_file): `putFileAs()` answers false when the write fails, and this reported success with a URL for a file that was never written.
                        if (! is_string($written) || $written === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                        $path = $path . $name;
                    } else if ($settings['storage_setting'] == 'wasabi') {
                        $image = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->file($key_name));
                        $path = \Storage::disk('wasabi')->putFileAs($path, $image, $name);
                        // P1-SEC-73 (upload_file, wasabi): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                    } else if ($settings['storage_setting'] == 's3') {
                        $path = \Storage::disk('s3')->putFileAs(
                            $path,
                            $file,
                            $name
                        );
                        // P1-SEC-73 (upload_file, s3): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                    }

                    $image_url = '';
                    if ($settings['storage_setting'] == 'local') {
                        $image_url = url($path);
                    } else if ($settings['storage_setting'] == 'wasabi') {
                        $image_url = \Storage::disk('wasabi')->url($path);
                    } else if ($settings['storage_setting'] == 's3') {
                        $image_url = \Storage::disk('s3')->url($path);
                    }

                    $res = [
                        'flag' => 1,
                        'msg'  => 'success',
                        'url'  => $path,
                        'image_path'  => $path,
                        'full_url'  => $image_url
                    ];
                    return $res;
                }
            } else {
                $res = [
                    'flag' => 0,
                    'msg' => __('Please set proper configuration for storage.'),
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

    public static function languages()
    {
        $dir = base_path() . '/resources/lang/';
        $glob = glob($dir . "*", GLOB_ONLYDIR);
        $arrLang = array_map(
            function ($value) use ($dir) {
                return str_replace($dir, '', $value);
            },
            $glob
        );
        $arrLang = array_map(
            function ($value) use ($dir) {
                return preg_replace('/[0-9]+/', '', $value);
            },
            $arrLang
        );
        $arrLang = array_filter($arrLang);

        $test = base_path('resources/lang/language.json');
        $arrLang = json_decode(file_get_contents($test), true);

        // If user is super admin, show all languages
        if (auth()->check() && auth()->user()->type == 'super-admin') {
            return $arrLang;
        }
        // Default settings
        $setting = [];

        // Get disabled languages from settings for admin and non-authenticated users
        if (!auth()->check() || (auth()->check() && auth()->user()->type == 'admin')) {
            $supperadminSetting = Setting::where('name', 'disable_lang')
                ->where('created_by', 1)
                ->value('value');

            if (!empty($supperadminSetting)) {
                $disabledLangs = explode(',', $supperadminSetting);
            }

            // Filter out the disabled languages
            if (!empty($disabledLangs)) {
                $arrLang = array_filter($arrLang, function ($key) use ($disabledLangs) {
                    return !in_array($key, $disabledLangs);
                }, ARRAY_FILTER_USE_KEY);
            }
        }
        return $arrLang;
    }

    public static function delete_directory($dir)
    {
        /*
         * A SYMLINK IS UNLINKED, NEVER RECURSED INTO -- AND IT IS CHECKED FIRST.
         *
         * P06-MOD-2. This recursion decided with `is_dir($dir)`, which FOLLOWS links, so a symlink
         * to a directory anywhere under the tree being removed had every file beneath its TARGET
         * unlinked through it. The same defect as `ModuleController::deleteDirectory()` (fixed in
         * `c3010288`), in a second copy of the same helper -- which is why the confinement half now
         * lives in one shared class instead of being written a third time.
         *
         * BEFORE `file_exists`, not after, and that ordering does real work: `file_exists()` follows
         * the link too, so for a BROKEN symlink it answers false and the old code returned true
         * while leaving the dangling link in place. Checking `is_link` first removes it.
         *
         * Not live on this checkout -- `find` reports zero symlinks under `resources/lang` or
         * `packages/workdo` -- so this is hardening, and it is here because the only caller that
         * takes a caller-named path is the language-delete door, where the requirement names unsafe
         * symlink resolution explicitly.
         */
        if (is_link($dir)) {
            return unlink($dir);
        }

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
            if (!self::delete_directory($dir . DIRECTORY_SEPARATOR . $item)) {
                return false;
            }
        }

        return rmdir($dir);
    }

    public static function remove_file($value)
    {
        try {
            // P1-SEC-28: a stored value is a literal path inside uploads/, never a pattern or a path elsewhere
            \App\Services\StoredUpload::delete(is_string($value) ? $value : null, \Auth::check() ? \Auth::user()->creatorId() : null);
            $res = [
                'flag' => 1,
                'msg' => __('File removed successfully'),
            ];
            return $res;
        } catch (\Exception $e) {
            $res = [
                'flag' => 0,
                'msg' => $e->getMessage(),
            ];
            return $res;
        }
    }

    // For Email template Module
    public static function defaultEmail()
    {
        // Email Template
        $emailTemplate = [
            'Order Created',
            'Status Change',
            'Order Created For Owner',
            'Stock Status',
            'Abandon Cart',
            'Abandon Wishlist',
        ];
        $createdBy = auth()->check() ? auth()->id() : 1;
        foreach ($emailTemplate as $eTemp) {
                EmailTemplate::firstOrCreate(
                    ['name' => $eTemp],
                    [
                        'from' => env('APP_NAME', 'YourApp'),
                        'subject' => $eTemp . ' Subject',
                        'created_by' => $createdBy,
                    ]
                );
            }

        $defaultTemplate = [
            'Order Created' => [
                'subject' => 'Order Complete',
                'language' => [
                    'ar' => '<p>مرحبا ،</p><p>مرحبا بك في {app_name}.</p><p>مرحبا ، {order_id} ، شكرا للتسوق</p><p>لقد تلقينا طلب الشراء الخاص بك ، سنكون على اتصال بعد وقت قصير !</p><p>شكرا ،</p><p>{app_name}</p><p>{order_url}</p>',
                    'da' => '<p>Hej, &nbsp;</p><p>Velkommen til {app_name}.</p><p>Hej, {order_id}, Tak for din indkøbsanmodning</p><p>Vi har modtaget din købsanmodning.</p><p>Tak,</p><p>{app_name}</p><p>{order_url}</p>',
                    'de' => '<p>Hallo, &nbsp;</p><p>Willkommen bei {app_name}.</p><p>Hi, {order_id}, Vielen Dank für Shopping</p><p>Wir haben Ihre Kaufanforderung erhalten, wir werden in Kürze in Kontakt sein!</p><p>Danke,</p><p>{app_name}</p><p>{order_url}</p>',
                    'en' => '<p>Hello,&nbsp;</p><p>Welcome to {app_name}.</p><p>Hi, {order_id}, Thank you for Shopping</p><p>We received your purchase request, we\'ll be in touch shortly!</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'es' => '<p>Hola, &nbsp;</p><p>Bienvenido a {app_name}.</p><p>Hi, {order_id}, Thank you for Shopping</p><p>Recibimos su solicitud de compra, ¡estaremos en contacto en breve!</p><p>Gracias,</p><p>{app_name}</p><p>{order_url}</p>',
                    'fr' => '<p>Bonjour, &nbsp;</p><p>Bienvenue dans {app_name}.</p><p>Hi, {order_id}, Thank you for Shopping</p><p>We reçus your purchase request, we \'ll be in touch incess!</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'it' => '<p>Ciao, &nbsp;</p><p>Benvenuti in {app_name}.</p><p>Ciao, {order_id}, Grazie per Shopping</p><p>Abbiamo ricevuto la tua richiesta di acquisto, noi \ saremo in contatto a breve!</p><p>Grazie,</p><p>{app_name}</p><p>{order_url}</p>',
                    'ja' => '<p>こんにちは &nbsp;</p><p>{app_name}にようこそ。</p><p>こんにちは、 {order_id}、ショッピング</p>ありがとうございます。</p><p>購入要求を受け取りました。すぐに連絡を取ります。</p><p>ありがとうございます。</p><p>{app_name}</p><p>{order_url}</p>',
                    'nl' => '<p>Hallo, &nbsp;</p><p>Welkom bij {app_name}.</p><p>Hallo, {order_id}, Dank u voor Winkelen</p><p>We hebben uw aankoopaanvraag ontvangen, we zijn binnenkort in contact!</p><p>Bedankt,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pl' => '<p>Witaj, &nbsp;</p><p>Witamy w aplikacji {app_name}.</p><p>Hi, {order_id}, Dziękujemy za zakupy</p><p>Otrzymamy Twój wniosek o zakup, wkrótce skontaktujemy się z Tobą!</p><p>Dzięki,</p><p>{app_name}</p><p>{order_url}</p>',
                    'ru' => '<p>Hello, &nbsp;</p><p>Добро пожаловать в {app_name}.</p><p>Hi, {order_id}, Thank you for Shopping</p><p>Мы получили ваш запрос на покупку, мы \ скоро свяжемся!</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pt' => '<p>Olá, &nbsp;</p><p>Bem-vindo a {app_name}.</p><p>Oi, {order_id}, Obrigado por Shopping</p><p>Recebemos o seu pedido de compra, nós \ estaremos em contato em breve!</p><p>Obrigado,</p><p>{app_name}</p><p>{order_url}</p>',
                    'zh' => '<p>您好，</p><p>欢迎访问 {app_name}。</p><p>您好， {order_id}，感谢购物</p><p>我们收到您的购买请求，我们很快就会联系到 !</p><p>谢谢，</p><p>{app_name}</p><p>{order_url}</p>',
                    'he' => '<p>שלום, &nbsp;</p><p>ברוכים הבאים אל {app_name}.</p><p>היי, {order_id}, תודה על Shopping</p><p>קיבלנו את בקשת הרכש שלכם, נהיה בקשר בקרוב!</p><p>תודה,</p><p>{app_name}</p><p>{order_url}</p>',
                    'tr' => '<p>Merhaba, &nbsp;</p><p>{app_name} olanağına hoş geldiniz.</p><p>Merhaba, {order_id}, Alışveriş için teşekkür ederiz</p><p>Satın alma talebinizi aldık, kısa süre içinde olacağız!</p><p>Teşekkürler,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pt-br' => '<p>Olá, &nbsp;</p><p>Bem-vindo a {app_name}.</p><p>Oi, {order_id}, Obrigado por Shopping</p><p>Recebemos o seu pedido de compra, nós \ estaremos em contato em breve!</p><p>Obrigado,</p><p>{app_name}</p><p>{order_url}</p>',

                ],
            ],
            'Status Change' => [
                'subject' => 'Order Status',
                'language' => [
                    'ar' => '<p>مرحبا ،</p><p>مرحبا بك في {app_name}.</p><p>الأمر الخاص بك هو {order_status} !</p><p>مرحبا {order_id} ، شكرا للتسوق</p><p>شكرا ،</p><p>{app_name}</p><p>{order_url}</p>',
                    'da' => '<p>Hej, &nbsp;</p><p>Velkommen til {app_name}.</p><p>Din ordre er {order_status}!</p><p>Hej {order_id}, Tak for at Shopping</p><p>Tak,</p><p>{app_name}</p><p>{order_url}</p>',
                    'de' => '<p>Hello, &nbsp;</p><p>Willkommen bei {app_name}.</p><p>Ihre Bestellung lautet {order_status}!</p><p>Hi {order_id}, Danke für Shopping</p><p>Danke,</p><p>{app_name}</p><p>{order_url}</p>',
                    'en' => '<p>Hello,&nbsp;</p><p>Welcome to {app_name}.</p><p>Your Order is {order_status}!</p><p>Hi {order_id}, Thank you for Shopping</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'es' => '<p>Hola, &nbsp;</p><p>Bienvenido a {app_name}.</p><p>Your Order is {order_status}!</p><p>Hi {order_id}, Thank you for Shopping</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'fr' => '<p>Bonjour, &nbsp;</p><p>Bienvenue dans {app_name}.</p><p>Votre commande est {order_status} !</p><p>Hi {order_id}, Thank you for Shopping</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'it' => '<p>Ciao, &nbsp;</p><p>Benvenuti in {app_name}.</p><p>Il tuo ordine è {order_status}!</p><p>Ciao {order_id}, Grazie per Shopping</p><p>Grazie,</p><p>{app_name}</p><p>{order_url}</p>',
                    'ja' => '<p>こんにちは &nbsp;</p><p>{app_name}へようこそ</p><p>注文は {order_status}です。</p><p>ハイ・ {order_id}、<p>{app_name}</p><p><p>{order_url}</p></p><p>{app_name}</p>に感謝しています。</p>',
                    'nl' => '<p>Hallo, &nbsp;</p><p>Welkom bij {app_name}.</p><p>Uw bestelling is {order_status}!</p><p>Hi {order_id}, Dank u voor Winkelen</p><p>Bedankt,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pl' => '<p>Hello, &nbsp;</p><p>Witamy w aplikacji {app_name}.</p><p>Twoje zamówienie to {order_status}!</p><p>Hi {order_id}, Dziękujemy za zakupy</p><p>Thanks,</p><p>{app_name}</p><p>{order_url }</p>',
                    'ru' => '<p>Здравствуйте, &nbsp;</p><p>Вас приветствует {app_name}.</p><p>Ваш заказ-{order_status}!</p><p>Hi {order_id}, Thank you for Shopping</p><p>Thanks,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pt' => '<p>Olá, &nbsp;</p><p>Bem-vindo a {app_name}.</p><p>Sua Ordem é {order_status}!</p><p>Hi {order_id}, Obrigado por Shopping</p><p>Obrigado,</p><p>{app_name}</p><p>{order_url}</p>',
                    'zh' => '<p>您好，</p><p>欢迎访问 {app_name}。</p><p>您的订单为 {order_status}!</p><p>Hi {order_id}，感谢购物</p><p>谢谢，</p><p>{app_name}</p><p>{order_url}</p>',
                    'he' => '<p>שלום, &nbsp;</p><p>ברוכים הבאים אל {app_name}.</p><p>ההזמנה שלכם היא {order_status}!</p><p>היי {order_id}, תודה על Shopping</p><p>תודה,</p><p>{app_name}</p><p>{order_url}</p>',
                    'tr' => '<p>Merhaba, &nbsp;</p><p>{app_name} olanağına hoş geldiniz.</p><p>Siparişiniz {order_status}!</p><p>Merhaba {order_id}, Alışveriş için teşekkür ederiz</p><p>Teşekkürler,</p><p>{app_name}</p><p>{order_url}</p>',
                    'pt-br' => '<p>Olá, &nbsp;</p><p>Bem-vindo a {app_name}.</p><p>Sua Ordem é {order_status}!</p><p>Hi {order_id}, Obrigado por Shopping</p><p>Obrigado,</p><p>{app_name}</p><p>{order_url}</p>',
                ],
            ],

            'Order Created For Owner' => [
                'subject' => 'Order Detail',
                'language' => [
                    'ar' => '<p> مرحبًا ، </ p> <p> عزيزي {owner_name}. </p> <p> هذا أمر تأكيد {order_id} ضعه على <span style = \"font-size: 1rem؛\"> {order_date}. </span> </p> <p> شكرًا ، </ p> <p> {order_url} </p>',
                    'da' => '<p>Hej </p><p>Kære {owner_name}.</p><p>Dette er ordrebekræftelse {order_id} sted på <span style=\"font-size: 1rem;\">{order_date}. </span></p><p>Tak,</p><p>{order_url}</p>',
                    'de' => '<p>Hallo, </p><p>Sehr geehrter {owner_name}.</p><p>Dies ist die Auftragsbestätigung {order_id}, die am <span style=\"font-size: 1rem;\">{order_date} aufgegeben wurde. </span></p><p>Danke,</p><p>{order_url}</p>',
                    'en' => '<p>Hello,&nbsp;</p><p>Dear {owner_name}.</p><p>This is Confirmation Order {order_id} place on&nbsp;<span style=\"font-size: 1rem;\">{order_date}.</span></p><p>Thanks,</p><p>{order_url}</p>',
                    'es' => '<p> Hola, </p> <p> Estimado {owner_name}. </p> <p> Este es el lugar de la orden de confirmación {order_id} en <span style = \"font-size: 1rem;\"> {order_date}. </span> </p> <p> Gracias, </p> <p> {order_url} </p>',
                    'fr' => '<p>Bonjour, </p><p>Cher {owner_name}.</p><p>Ceci est la commande de confirmation {order_id} passée le <span style=\"font-size: 1rem;\">{order_date}. </span></p><p>Merci,</p><p>{order_url}</p>',
                    'it' => '<p>Ciao, </p><p>Gentile {owner_name}.</p><p>Questo è l\'ordine di conferma {order_id} effettuato su <span style=\"font-size: 1rem;\">{order_date}. </span></p><p>Grazie,</p><p>{order_url}</p>',
                    'ja' => '<p>こんにちは、</ p> <p>親愛なる{owner_name}。</ p> <p>これは、<span style = \"font-size：1rem;\"> {order_date}の確認注文{order_id}の場所です。 </ span> </ p> <p>ありがとうございます</ p> <p> {order_url} </ p>',
                    'nl' => '<p>Hallo, </p><p>Beste {owner_name}.</p><p>Dit is de bevestigingsopdracht {order_id} die is geplaatst op <span style=\"font-size: 1rem;\">{order_date}. </span></p><p>Bedankt,</p><p>{order_url}</p>',
                    'pl' => '<p>Witaj, </p><p>Drogi {owner_name}.</p><p>To jest potwierdzenie zamówienia {order_id} złożone na <span style=\"font-size: 1rem;\">{order_date}. </span></p><p>Dzięki,</p><p>{order_url}</p>',
                    'ru' => '<p> Здравствуйте, </p> <p> Уважаемый {owner_name}. </p> <p> Это подтверждение заказа {order_id} на <span style = \"font-size: 1rem;\"> {order_date}. </span> </p> <p> Спасибо, </p> <p> {order_url} </p>',
                    'pt' => '<p> Térica-Dicas de Cadeia Pública de Тутутугальский (owner_name}). </p> <p> Тугальстугальстугальский (order_id} ний <span style = \" font-size: 1rem; \ "> {order_date}. </span> </p> <p> nome_do_chave de vida, </p> <p> {order_url} </p> <p> {order_url}',
                    'zh' => '<p>您好，</p><p>尊敬的 {owner_name}。</p><p>这是 " font-size: 1rem;\">{order_date}上的 " 确认订单 " {order_id} 场所。</span></p><p>谢谢，</p><p>{order_url}</p>"',
                    'he' => '<p>שלום, &nbsp;</p><p>היקר {owner_name}.</p><p>זוהי הזמנת אישור {order_id} מקום ב &nbsp; <span style= \" fontsize: 1rem;\"> {order_date}.</span></p><p>תודה,</p><p>{order_url}</p>',
                    'tr' => '<p>Merhaba, &nbsp;</p><p>Sayın {owner_name}.</p><p>Bu, &nbsp; <span style= \" font-size: 1rem; \ "> { order_date }.</span></p><p>Teşekkürler,</p><p>{order_url}</p>üzerinde bulunan Doğrulama Siparişi {order_id } yer',
                    'pt-br' => '<p> Térica-Dicas de Cadeia Pública de Тутутугальский (owner_name}). </p> <p> Тугальстугальстугальский (order_id} ний <span style = \" font-size: 1rem; \ "> {order_date}. </span> </p> <p> nome_do_chave de vida, </p> <p> {order_url} </p> <p> {order_url}',
                ],
            ],

            'Stock Status' => [
                'subject' => 'Stock Detail',
                'language' => [
                    'ar' => '<p>مرحبا ،</p><p>عزيزي {customer_name}.</p><p>نحن متحمسون لاعلامك بأن المنتج الذي كنت تنتظره الآن قد عاد الى المخزن. لا تفوت هذه الفرصة للحصول على المعلومات الخاصة بك !</p><b>معلومات المنتج :</b><br><p>اسم المنتج : {product_name}</p><br><p>كود المنتج : {product_id}</p><p>شكرا ،</p><p>{app_name}</p>',
                    'da' => '<p>Hej, &nbsp;</p><p>Kære {customer_name}.</p><p>Vi glæder os til at informere dig om, at det produkt, du har ventet på, nu er tilbage på lager. Gå ikke glip af denne mulighed for at få dine hænder på det!</p><b>Produktoplysninger:</b><br><p>Produktnavn: {product_name}</p><br><p>Produkt-id: {product_id}</p><p>Tak,</p><p>{app_name}</p>',
                    'de' => '<p>Hallo, &nbsp;</p><p>Liebe {customer_name}.</p><p>Wir freuen uns darauf, Ihnen mitzuteilen, dass das Produkt, auf das Sie gewartet haben, jetzt wieder auf Lager ist. Verpassen Sie nicht diese Gelegenheit, um Ihre Hände dazu zu erhalten!</p><b>Produktinformationen:</b><br><p>Produktname: {product_name}</p><br><p>Produkt-ID: {product_id}</p><p>Danke,</p><p>{app_name}</p>',
                    'en' => '<p>Hello,&nbsp;</p><p>Dear {customer_name}.</p><p>We are excited to inform you that the product you have been waiting for is now back in stock. Do not miss this opportunity to get your hands on it!</p><b>Product Information:</b><br><p>Product Name: {product_name}</p><br><p>Product Id:  {product_id}</p><p>Thanks,</p><p>{app_name}</p>',
                    'es' => '<p>Hola, &nbsp;</p><p>Estimado {customer_name}.</p><p>Estamos entusiasmados de informarle de que el producto que ha estado esperando está ahora de nuevo en stock. No se pierda esta oportunidad de obtener las manos en él!</p><b>Información del producto:</b><br><p>Nombre del producto: {product_name}</p><br><p>Product Id: {product_id}</p><p>Thanks,</p><p>{app_name}</p>',
                    'fr' => '<p>Bonjour, &nbsp;</p><p>Cher {customer_name}.</p><p>Nous sommes ravis de vous informer que le produit que vous attendez est maintenant de nouveau en stock. Ne manquez pas cette occasion de vous en procurer les mains !</p><b>Informations sur le produit:</b><br><p>Nom du produit: {product_name}</p><br><p>ID produit: {product_id}</p><p>Merci,</p><p>{app_name}</p>',
                    'it' => '<p>Ciao, &nbsp;</p><p>Caro {customer_name}.</p><p>Siamo entusiici di informarti che il prodotto che hai atteso è ora tornato in stock. Non perderti questa opportunità di mettere le mani su!</p><b>Informazioni sul prodotto:</b><br><p>Nome prodotto: {product_name}</p><br><p>Id prodotto: {product_id}</p><p>Grazie,</p><p>{app_name}</p>',
                    'ja' => '<p>Hello,&nbsp;</p><p>Dear {customer_name}.</p><p>お客様が待っていた製品が現在在庫に戻っていることをお知らせすることができます。 この機会を逃してはいけません。</p><b>製品情報:</b><br><p>製品名: {product_name}</p><br><p>製品 ID: {product_id}</p><p>ありがとうございます。</p><p>{app_name}</p>',
                    'nl' => '<p>Hallo, &nbsp;</p><p>Beste {customer_name}.</p><p>We zijn enthousiast om u te informeren dat het product dat u hebt gewacht, nu weer op voorraad is. Mis deze kans niet om uw handen erop te krijgen!</p><b>Productinformatie:</b><br><p>Productnaam: {product_name}</p><br><p>Product-ID: {product_id}</p><p>Bedankt,</p><p>{app_name}</p>',
                    'pl' => '<p>Hello, &nbsp;</p><p>Szanowny {customer_name}.</p><p>Jesteśmy podekscytowani informując, że produkt, na który czekałeś, jest teraz ponownie dostępny na magazynie. Nie przegap tej okazji, aby uzyskać na niej ręce!</p><b>Informacje o produkcie:</b><br><p>Nazwa produktu: {product_name}</p><br><p>Identyfikator produktu: {product_id}</p><p>Dzięki,</p><p>{app_name}</p>',
                    'ru' => '<p>Здравствуйте, &nbsp;</p><p>Уважаемый пользователь {customer_name}.</p><p>Мы рады сообщить вам о том, что продукт, которого вы ждали, сейчас находится на складе. Не упустите эту возможность, чтобы получить от вас руки!</p><b>Информация о продукте:</b><br><p>Имя продукта: {product_name}</p><br><p>Product Id: {product_id}</p><p>Thanks,</p><p>{app_name}</p>',
                    'pt' => '<p>Olá, &nbsp;</p><p>Dear {customer_name}.</p><p>Estamos entusiasmados em informar que o produto que você estava esperando está agora de volta em estoque. Não perca esta oportunidade de ficar com as mãos nele!</p><b>Informações do Produto:</b><br><p>Nome do Produto: {product_name}</p><br><p>Id do produto: {product_id}</p><p>Obrigado,</p><p>{app_name}</p>',

                    'zh' => '<p>您好，</p><p>尊敬的 {customer_name}。</p><p>我们很高兴地通知您，您所等待的产品现在已恢复库存。 请不要错过此商机 !</p><b>产品信息:</b><br><p>产品名称: {product_name}</p><br><p>产品标识: {product_id}</p><p>谢谢，</p><p>{app_name}</p>',
                    'tr' => '<p>Merhaba, &nbsp;</p><p>Sayın {customer_name}.</p><p>Beklediğiniz ürünün şu anda stokta geri dönmekte olduğunu size bildirmekten heyecan duyuyoruz. ellerinizi ona almak için bu fırsatı kaçırmayın!</p><b>ürün bilgileri:</b><br><p>ürün adı: {product_name}</p><br><p>Ürün Tanıtıcısı: {product_id}</p><p>Teşekkürler,</p><p>{app_name}</p>',

                    'pt-br' => '<p>Olá, &nbsp;</p><p>Dear {customer_name}.</p><p>Estamos entusiasmados em informar que o produto que você estava esperando está agora de volta em estoque. Não perca esta oportunidade de ficar com as mãos nele!</p><b>Informações do Produto:</b><br><p>Nome do Produto: {product_name}</p><br><p>Id do produto: {product_id}</p><p>Obrigado,</p><p>{app_name}</p>',
                ],
            ],
            'Abandon Cart' => [
                'subject' => 'Abandon Cart',
                'language' => [
                    'ar' => '<p>مرحبا&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">مرحبا بك في { app_name }.</span></p><p>لاحظنا أنك قمت مؤخرا بزيارة موقع { app_name } وقمت باضافة بعض البنود الرائعة الى عربة التسوق الخاصة بك. نحن مبتهجون بأنك وجدت منتجات تحبها ومع ذلك ، يبدو أنك لم تنهي عملية الشراء الخاصة بك والانتهاء من طلبك في أقرب وقت ممكن</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">معلومات منتج عربة الرسم :</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">شكرا</span></p><p>{ app_name }</p><p><br></p>',
                    'da' => '<p>Hallo?&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Velkommen til { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Vi har bemærket, at du for nylig besøgte vores websted og tilføjede nogle fantastiske varer til indkøbsvognen. Vi er henrykte over, at du fandt produkter, du elsker! Men det ser ud til, at du ikke er færdig med dit køb.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Oplysninger om Cart-produkter:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Tak.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name }</span></p><p><br></p>',
                    'de' => '<p>Hallo,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Willkommen bei {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Wir haben bemerkt, dass Sie kürzlich unsere Website {app_name} besucht und einige fantastische Artikel in Ihren Warenkorb gelegt haben. Wir sind begeistert, dass Sie Produkte gefunden haben, die Sie lieben! Allerdings scheint es, als würden Sie Ihre Einkäufe nicht beenden. Sie beenden Ihren Bestellprozess so schnell wie möglich</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Warenkorb Produktinformation:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Danke,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{Anwendungsname}</span></p><p><br></p>',
                    'en' => '<p></p><p></p><p></p><p>Hello,&nbsp;</p><p>Welcome to {app_name}.</p><p><span style="text-align: var(--bs-body-text-align);">We noticed that you recently visited our&nbsp;</span>{app_name}&nbsp;<span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">site and added some fantastic items to your shopping cart. We are thrilled that you found products you love! However, it seems like you did not finish your purchase.</span><span style="text-align: var(--bs-body-text-align);">You finish your order process as soon as possible</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);"><br></span></p><span style="font-weight: 600;">Cart Product Information:</span><p></p><p><span style="font-weight: 600;"><br></span></p><p></p><p></p><p></p><p></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);"><br></span></p><div><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Thanks,</span></p></div><p>{app_name}</p><p><br></p><p></p><p></p><p></p>',
                    'es' => '<p>Hola,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bienvenido a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Hemos notado que recientemente ha visitado nuestro sitio {app_name} y ha añadido algunos artículos fantásticos a su carrito de la compra. ¡Estamos encantados de que encontraste productos que amas! Sin embargo, parece que usted no terminó su compra. Usted termina su proceso de pedido tan pronto como sea posible</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Información del producto del carro:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Gracias,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',
                    'fr' => '<p>Bonjour,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bienvenue dans { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Nous avons remarqué que vous avez récemment visité notre site { app_name } et ajouté des articles fantastiques à votre panier. Nous sommes ravis que vous avez trouvé des produits que vous aimez ! Cependant, il semble que vous navez pas fini votre achat. Vous terminez votre commande dès que possible</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Cart Renseignements sur le produit:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ Table_cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Merci,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ nom_app }</span></p><p><br></p>',
                    'it' => '<p>Ciao,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Benvenuti in {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Abbiamo notato che recentemente hai visitato il nostro sito {app_name} e aggiunto alcuni articoli fantastici al tuo carrello. Siamo entusiasti di aver trovato dei prodotti che ami! Tuttavia, sembra che tu non abbia finito il tuo acquisto, finisci il tuo processo di ordine il prima possibile</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Informazioni sul prodotto del carrello:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Grazie,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',

                    'ja' => '<p>こんにちは。&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}へようこそ。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">最近、弊社の {app_name} サイトを訪問し、お客様のショッピング・カートに素晴らしいアイテムをいくつか追加しました。 あなたが愛する製品を見つけたと私たちはワクワクしている ! しかし、購入を完了していないようですが、できるだけ早く注文処理を完了します。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">カート製品情報:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">ありがとう。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',

                    'nl' => '<p>Hallo,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Welkom bij { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">We hebben gemerkt dat u onlangs onze site { app_name } hebt bezocht en enkele fantastische items aan uw winkelwagen heeft toegevoegd. We zijn blij dat je gevonden producten van je houdt! Echter, het lijkt alsof je niet klaar bent met uw aankoop. U klaar bent met uw bestelling proces zo snel mogelijk</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Productinformatie winkelwagen:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ order_tabel }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bedankt.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name }</span></p><p><br></p>',

                    'pl' => '<p>Witaj,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Witamy w aplikacji {app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Zauważyliśmy, że niedawno odwiedziliście naszą stronę {app_name } i dodaliśmy kilka fantastycznych pozycji do koszyka. Jesteśmy zachwyceni, że znalazłeś produkty, które kochasz! Jednak wydaje się, że nie skończyłaś swój zakup. Zakończ proces zamówienia tak szybko, jak to możliwe</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Informacje o produkcie koszyka:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Dziękuję,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name }</span></p><p><br></p>',

                    'ru' => '<p>Привет.&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Вас приветствует { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Мы заметили, что вы недавно посетили наш сайт { app_name } и добавили несколько фантастических предметов в вашу корзину. Мы в восторге от того, что вы нашли продукты, которые вы любите! Однако, похоже, вы не закончили свою покупку. Вы закончите процесс заказа как можно скорее</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Информация о продукте корзины:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Спасибо.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ имя_программы }</span></p><p><br></p>',

                    'pt' => '<p>Olá,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bem-vindo a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Notamos que você visitou recentemente o nosso site {app_name} e adicionou alguns itens fantásticos ao seu carrinho de compras. Estamos emocionados por você ter encontrado produtos que você ama! No entanto, parece que você não terminou a sua compra, termina o seu processo de encomenda o mais rápido possível</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Informações do Produto do carrinho:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Obrigado,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p>',

                    'zh' => '<p>你好， </p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">欢迎使用 {app_name}。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">我们注意到您最近访问了我们的 {app_name} 站点，并将一些精彩项目添加到购物车。 我们很高兴你找到了爱的产品 但是，你好像没有完成你的购买，你尽快完成你的订单流程</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">购物车产品信息:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">谢谢，</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name}</span></p><div><br></div>',

                    'tr' => '<p>Merhaba.&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name } için hoş geldiniz.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Kısa bir süre önce { app_name } sitemizi ziyaret ettiniz ve alışveriş sepetinize bazı fantastik öğeler eklediğinizi fark ettik. Sevdiğiniz ürünleri bulmanıza sevindik! Ancak, satın alma işleminizi tamamlamamış gibi görünmektedir.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Alışveriş Sepeti Ürün Bilgileri:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ cart_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Teşekkürler.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ uyg_adı }</span></p><p><br></p>',

                    'he' => '<p>שלום,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">ברוכים הבאים אל {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">שמנו לב שלאחרונה ביקרת באתר שלנו ב - {app_name} והוספת כמה פריטים נפלאים לעגלת הקניות שלך. אנחנו שמחים שמצאת מוצרים שאתה אוהב! עם זאת, זה נראה כאילו לא סיימת את הרכישה שלך.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">פרטי מוצר של עגלה:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">תודה,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',

                    'pt-br' => '<p>Olá,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bem-vindo a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Notamos que você visitou recentemente o nosso site {app_name} e adicionou alguns itens fantásticos ao seu carrinho de compras. Estamos emocionados por você ter encontrado produtos que você ama! No entanto, parece que você não terminou a sua compra, termina o seu processo de encomenda o mais rápido possível</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Informações do Produto do carrinho:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{cart_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Obrigado,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',
                ],
            ],
            'Abandon Wishlist' => [
                'subject' => 'Abandon Wishlist',
                'language' => [
                    'ar' => '<p>مرحبا&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">مرحبا بك في { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">لاحظنا أنك كنت تقوم بتصفح الموقع الخاص بنا وقمت باضافة بعض البنود المذهلة الى كشف wishlist الخاص بك. بسرعة ، بعض من هذه الأشياء ستباع بسرعة مع المخزون المحدود والطلب العالي ، الآن هو الوقت المثالي لجعل مشتريات حلمك.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">معلومات منتج كشف wishlist :</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wislist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">شكرا</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name }</span></p><p><br></p><p><br></p>',
                    'da' => '<p>Hallo?&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Velkommen til { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Vi har lagt mærke til, at du har gennemset vores hjemmeside og har tilføjet nogle fantastiske ting til din ønskeliste. Skynd dig, nogle af disse ting sælger hurtigt, og vi ville hade for dig at gå glip af dem. Med begrænset lager og høj efterspørgsel, er det nu det perfekte tidspunkt til at gøre dine drømme indkøb.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Oplysninger om ønskelisteoplysninger:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wishlist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Tak.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name }</span></p><p><br></p><p><br></p>',
                    'de' => '<p>Hallo,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Willkommen bei {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Wir haben bemerkt, dass Sie unsere Website durchstöbern und einige fantastische Artikel zu Ihrer Wunschliste hinzugefügt haben. Beeilen Sie sich, einige dieser Artikel verkaufen sich schnell, und wir würden es hassen, dass Sie sie vermissen. Mit begrenztem Bestand und hoher Nachfrage ist jetzt die perfekte Zeit, um Ihre Traumkäufe zu tätigen.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Wishlist Produktinformation:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_tabelle}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Danke,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{Anwendungsname}</span></p><p><br></p><p><br></p>',

                    'en' => '<p>Hello,&nbsp;</p><p>Welcome to {app_name}.</p><p>We noticed that you have been browsing our site and have added some fantastic items to your wishlist. Hurry, some of these items are selling out fast. With limited stock and high demand, now is the perfect time to make your dream purchases.</p><p></p><p style="box-sizing: border-box; margin-top: 0px; margin-bottom: 1rem; font-size: 14px; color: rgb(0, 0, 0); font-family: " open="" sans",="" sans-serif;="" font-style:="" normal;="" font-variant-ligatures:="" font-variant-caps:="" font-weight:="" 400;="" letter-spacing:="" orphans:="" 2;="" text-align:="" start;="" text-indent:="" 0px;="" text-transform:="" none;="" white-space:="" widows:="" word-spacing:="" -webkit-text-stroke-width:="" text-decoration-thickness:="" initial;="" text-decoration-style:="" text-decoration-color:="" initial;"=""></p><p></p><p style="box-sizing: border-box; margin-top: 0px; margin-bottom: 1rem;" open="" sans",="" sans-serif;="" font-style:="" normal;="" font-variant-ligatures:="" font-variant-caps:="" font-weight:="" 400;="" letter-spacing:="" orphans:="" 2;="" text-align:="" start;="" text-indent:="" 0px;="" text-transform:="" none;="" white-space:="" widows:="" word-spacing:="" -webkit-text-stroke-width:="" text-decoration-thickness:="" initial;="" text-decoration-style:="" text-decoration-color:="" initial;"=""><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);"><b>Wishlist</b></span><span style="font-family: var(--bs-body-font-family); text-align: var(--bs-body-text-align); font-weight: 600;">&nbsp;Product Information:</span></p><p open="" sans",="" sans-serif;="" font-style:="" normal;="" font-variant-ligatures:="" font-variant-caps:="" font-weight:="" 400;="" letter-spacing:="" orphans:="" 2;="" text-align:="" start;="" text-indent:="" 0px;="" text-transform:="" none;="" white-space:="" widows:="" word-spacing:="" -webkit-text-stroke-width:="" text-decoration-thickness:="" initial;="" text-decoration-style:="" text-decoration-color:="" initial;"=""><span style="text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Thanks,</span></p><p>{app_name}</p><p><br></p>',
                    'es' => '<p>Hola,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bienvenido a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Nos dimos cuenta de que has estado navegando por nuestro sitio y hemos añadido algunos artículos fantásticos a tu lista de deseos. Date prisa, algunos de estos artículos se están vendiendo rápido, y nos gustaría que te pierdas de ellos. Con un stock limitado y una alta demanda, ahora es el momento perfecto para hacer sus compras de ensueño.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Información del producto de lista de deseos:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Gracias,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p><p><br></p>',
                    'fr' => '<p>Bonjour,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bienvenue dans { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Nous avons remarqué que vous naviguez sur notre site et que vous avez ajouté des objets fantastiques à votre liste de cadeaux. Dépêchez, certains de ces objets se vendent vite, et nous vous haïrions de les manquer. Avec un stock limité et une forte demande, cest le moment idéal pour faire vos achats de rêve.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Wishlist Renseignements sur le produit:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ table_wishliste_wishs }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Merci,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ nom_app }</span></p><p><br></p><p><br></p><p><br></p>',

                    'it' => '<p>Ciao,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Benvenuti in {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Abbiamo notato che hai sfogliato il nostro sito e che hai aggiunto alcuni articoli fantastici alla tua wishlist. Svelto, alcuni di questi articoli si vendono in fretta, e odieremmo per farvi mancare su di loro. Con stock limitati e ad alta richiesta, ora è il momento perfetto per fare i tuoi acquisti da sogno.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Informazioni sul prodotto:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Grazie,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p><p><br></p><p><br></p>',

                    'ja' => '<p>こんにちは。&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}へようこそ。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">私たちは、あなたが私たちのサイトを閲覧していることに気付き、あなたの wishlistに素晴らしいアイテムを追加している 急いでこれらのアイテムの一部は売り切れですし、あなたが彼らを見逃すのを嫌っています 株式と需要が限られていることから、今は理想的な夢の購入に最適です。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist 製品情報:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">ありがとう。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p><p><br></p><p><br></p>',

                    'nl' => '<p>Hallo,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Welkom bij { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">We hebben gemerkt dat u surfen op onze site en hebben enkele fantastische items toegevoegd aan uw wishlist. Snel, sommige van deze items verkopen snel. Met beperkte voorraad en hoge vraag, is nu de perfecte tijd om uw droom aankopen te maken.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Productinformatie:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wishlist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bedankt.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name }</span></p><p><br></p><p><br></p>',

                    'pl' => '<p>Witaj,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Witamy w aplikacji {app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Zauważyliśmy, że przeglądałeś naszą stronę i dodaliśmy kilka fantastycznych przedmiotów do Twojej wiszliwi. Pospiesz się, niektóre z tych rzeczy sprzedają się szybko. Dzięki ograniczonym zapasom i wysokim popytem, teraz jest idealny czas na to, aby Twoje marzenie zakupów.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Informacje o produkcie:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Dziękuję,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name }</span></p><p><br></p><p><br></p>',

                    'ru' => '<p>Привет.&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Вас приветствует { app_name }.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Мы заметили, что вы просматриваете наш сайт и добавили в ваш список некоторые фантастические предметы. Поторопись, некоторые из этих предметов быстро продаются. С ограниченным западом и высоким спросом, сейчас идеальное время для того, чтобы совершить покупку мечты.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Информация о продукте wishlist:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wishlist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Спасибо.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ имя_программы }</span></p><p><br></p>',

                    'pt' => '<p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Olá, </span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bem-vindo a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Notamos que você tem navegado no nosso site e adicionamos alguns itens fantásticos à sua wishlist. Com pressa, alguns desses itens estão vendendo rápido. Com estoque limitado e alta demanda, agora é o momento perfeito para fazer as suas compras de sonho.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Produto Informações:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Obrigado,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',

                    'zh' => '<p>你好，&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">欢迎使用 {app_name}。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">我们注意到您一直在浏览我们的站点，并已将一些精彩项目添加到您的 wishlist中。 快点这些物品有些卖得很快 拥有有限的股票和高需求，现在是实现梦想购买的完美时机。</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist 产品信息:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">谢谢，</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name}</span></p><p><br></p><div><br></div>',

                    'tr' => '<p>Merhaba. </p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ app_name } için hoş geldiniz.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">sitemize göz attığınız ve wishlist e bazı fantastik öğeler eklediğinizi fark ettik. Acele edin, bu maddelerden bazıları hızlı satıyorlar. sınırlı hisse senedi ve yüksek talep ile artık hayalinizdeki satın alımlarınızı yapmak için mükemmel bir zaman.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Ürün Bilgileri:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ wishlist_table }</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Teşekkürler.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{ uyg_adı }</span></p><p><br></p>',

                    'he' => '<p>שלום,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">ברוכים הבאים אל {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">שמנו לב כי אתה כבר עיון באתר שלנו ויש הוסיף כמה פריטים נפלאים לרשימת המשאלות שלך. מהר, חלק מהפריטים האלה נמכרים מהר. עם מלאי מוגבל וביקוש גבוה, עכשיו זה הזמן המושלם לעשות רכישות החלום שלך.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">פרטי מוצר ברשימת wishlist:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">תודה,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',

                    'pt-br' => '<p>Olá,&nbsp;</p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Bem-vindo a {app_name}.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Notamos que você tem navegado no nosso site e adicionamos alguns itens fantásticos à sua wishlist. Com pressa, alguns desses itens estão vendendo rápido. Com estoque limitado e alta demanda, agora é o momento perfeito para fazer as suas compras de sonho.</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">wishlist Produto Informações:</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{wishlist_table}</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">Obrigado,</span></p><p><span style="font-family: var(--bs-body-font-family); font-weight: var(--bs-body-font-weight); text-align: var(--bs-body-text-align);">{app_name}</span></p><p><br></p>',
                ],
            ],
        ];

        $email = EmailTemplate::where('created_by', Auth::user()->id)->get();

        foreach ($email as $e) {
            if (isset($defaultTemplate[$e->name])) {
                foreach ($defaultTemplate[$e->name]['language'] as $lang => $content) {
                    $emailNoti = EmailTemplateLang::where('parent_id', $e->id)->where('language', $lang)->count();
                    if ($emailNoti == 0) {
                        EmailTemplateLang::create(
                            [
                                'parent_id' => $e->id,
                                'language' => $lang,
                                'subject' => $defaultTemplate[$e->name]['subject'],
                                'content' => $content,
                            ]
                        );
                    }
                }
            }
        }
    }

    // Email Template Modules Function start
    public static function userDefaultData($id)
    {
        // Make Entry In User_Email_Template
        $allEmail = EmailTemplate::all();
        foreach ($allEmail as $email) {
            $userEmailTemplate = UserEmailTemplate::firstOrNew(
                [
                    'template_id' => $email->id,
                    'user_id' => $id
                ]
            );

            if (!$userEmailTemplate->exists) {
                // Set additional attributes or modify the existing ones if needed
                $userEmailTemplate->is_active = 0;
                // Save the record
                $userEmailTemplate->save();
            }
        }
    }
    public static function GetCacheSize()
    {
        $file_size = 0;
        foreach (\File::allFiles(storage_path('/framework')) as $file) {
            try {
                $file_size += $file->getSize();
            } catch (\Exception $e) {
                // Log the error message and continue
                \Log::error("Error getting size for file: " . $file->getPathname() . " - " . $e->getMessage());
                continue;
            }
        }
        $file_size = number_format($file_size / 1000000, 4);
        return $file_size;
    }

    public static function pixel_plateforms()
    {
        $plateforms = [
            'facebook' => 'Facebook',
            'twitter' => 'Twitter',
            'linkedin' => 'Linkedin',
            'pinterest' => 'Pinterest',
            'quora' => 'Quora',
            'bing' => 'Bing',
            'google-adwords' => 'Google Adwords',
            'google-analytics' => 'Google Analytics',
            'snapchat' => 'Snapchat',
            'tiktok' => 'Tiktok',
        ];

        return $plateforms;
    }



    //for storage limit start
    /**
     * THE CHARGE SIDE. Every merchant upload in the application comes through here -- 40 call sites.
     *
     * It computed `number_format($image_size / 1048576, 2)` and then used that DISPLAY STRING as a
     * number, so **every file under 5,243 bytes was charged 0.00** and a merchant had unlimited
     * free storage in files of that size. The plan check below compared against the same quantised
     * figure. `App\Support\Storage\StorageUsage` has the full measurement, the latent
     * thousands-separator half, and why the persisted form is a fixed-point string rather than a
     * raw float -- this column is a VARCHAR and a raw float stringifies to scientific notation for
     * a small file.
     *
     * THE COMPARISON IS UNCHANGED IN MEANING AND DELIBERATELY SO: still `<=`, still exempting `-1`,
     * now against exact floats on both sides instead of a rounded string on one. A plan whose limit
     * equals the new total still refuses; that is shipped policy, not something this fix decides.
     */
    /**
     * CHARGE AN UPLOAD AGAINST AN ACCOUNT'S STORAGE QUOTA.
     *
     * `$createdId` IS RESOLVED THROUGH `QuotaOwner` AND NOT TRUSTED AS GIVEN -- `P1-SEC-64b (f)`.
     * About fifty call sites reach this method and most pass `Auth::user()->creatorId()`, which is
     * the PLATFORM OPERATOR's id for a merchant who used the product's own supported self-demotion.
     * This method reads that account's `plans.storage_limit` AND increments its
     * `users.storage_limit` (consumed mebibytes), so such a caller was enforced against the
     * operator's plan and charged to the operator's figure. MEASURED through `POST /product`: the
     * operator's figure moved 0 -> 0.001326 and the merchant's never moved at all, which makes their
     * own allowance unbounded in practice.
     *
     * THE REWRITE IS HERE AND NOT AT THE CALL SITES BECAUSE IT CANNOT BE AT THE CALL SITES:
     * TWENTY-FOUR of them are inside `packages/workdo/`, which this project does not edit, so a
     * sweep would have left the vendored uploaders wrong. `QuotaOwner::forPresentedId()` returns its
     * argument unchanged for every ordinary owner id and rewrites only when the operator's own id is
     * presented by a non-operator panel principal -- see that method for the three conditions.
     */
    public static function updateStorageLimit($createdId, $image_size)
    {
        $createdId = \App\Support\Saas\QuotaOwner::forPresentedId($createdId);

        return \App\Support\Storage\StorageUsage::onAccount($createdId, function ($user) use ($image_size) {
            if ($user) {
                $plan = Plan::find($user->plan_id);
                $total_storage = \App\Support\Storage\StorageUsage::plus($user->storage_limit, $image_size);
                if (isset($plan) && (float) $plan->storage_limit <= $total_storage && (float) $plan->storage_limit != -1) {
                    $error = __('Plan storage limit is over so please upgrade the plan.');
                    return $error;
                } else {
                    $user->storage_limit = \App\Support\Storage\StorageUsage::persist($total_storage);
                }

                $user->save();
            }

            return 1;
        });
    }

    public static function  changeStorageLimit($createdId, $file_path)
    {
        $files = \App\Services\StoredUpload::resolveAll($file_path, $createdId); // P1-SEC-18 F6: one literal file inside this tenant's uploads/ -- never a glob of a stored value
        $fileSize = self::deleteFiles($files);

        /*
         * THE CREDIT-BACK, and it has to use the same arithmetic as the charge or usage drifts on
         * every upload-delete cycle. Clamped at zero by `StorageUsage::minus()`: a file charged
         * 0.00 before this fix is credited its real size now, which could otherwise drive the
         * stored figure negative and hand the merchant free quota on top of the plan limit.
         *
         * AND IT HAS TO LAND ON THE SAME ACCOUNT -- `P1-SEC-64b (f)`. `updateStorageLimit()` resolves
         * the charged account through `QuotaOwner`, so the credit resolves it the same way or the
         * two drift by exactly the amount this row is about. The id handed to `resolveAll()` above is
         * DELIBERATELY left as the caller gave it: that argument answers a different question (whose
         * store folder may this path name) and `StoredUpload` already applies the operator-acting
         * rule to it itself, under P1-SEC-67d. Two questions, two resolutions, one shape.
         */
        \App\Support\Storage\StorageUsage::giveBack(
            \App\Support\Saas\QuotaOwner::forPresentedId($createdId),
            $fileSize
        );

        return true;
    }

    /**
     * Deletes $files and answers how many bytes went.
     *
     * Two requests can ask for the same file at the same moment: one blog post deleted twice, or one product saved
     * twice with a new cover. Only the request that really removed the file counts it. If both did, the account got
     * its bytes back twice, and a merchant could bring the figure down to 0 with the files still there.
     *
     * @param  list<string>  $files  real paths, as `StoredUpload::resolveAll()` answers them
     */
    private static function deleteFiles(array $files): int
    {
        $bytes = 0;
        foreach ($files as $file) {
            $size = @filesize($file);
            $bytes += \File::delete($file) ? (int) $size : 0;
        }

        return $bytes;
    }

    public static function cookies()
    {
        $data = DB::table('settings');
        if (\Auth::check()) {
            $userId = \Auth::user()->creatorId();
            $data = $data->where('created_by', '=', $userId);
        } else {
            $data = $data->where('created_by', '=', 1);
        }
        $data = $data->get();
        $cookies = [
            'enable_cookie' => 'on',
            'necessary_cookies' => 'on',
            'cookie_logging' => 'on',
            'cookie_title' => 'We use cookies!',
            'cookie_description' => 'Hi, this website uses essential cookies to ensure its proper operation and tracking cookies to understand how you interact with it',
            'strictly_cookie_title' => 'Strictly necessary cookies',
            'strictly_cookie_description' => 'These cookies are essential for the proper functioning of my website. Without these cookies, the website would not work properly',
            'more_information_description' => 'For any queries in relation to our policy on cookies and your choices, please ',
            "more_information_title" => "",
            'contactus_url' => '#',
        ];
        foreach ($data as $key => $row) {
            if (in_array($row->name, $cookies)) {
                $cookies[$row->name] = $row->value;
            }
        }
        return $cookies;
    }
    public static function  changeproductStorageLimit($company_id, $file_path)
    {
        $files = [];
        foreach ($file_path as $key => $file_p) {
            $files1 = \App\Services\StoredUpload::resolveAll($file_p, $company_id); // P1-SEC-18 F6: the same defect as changeStorageLimit() --
            // a stored product path (ImportExport writes it straight from a CSV column) was a glob; it is now one literal file in this tenant's uploads/.
            if (!empty($files1)) {
                $files = array_merge($files, $files1);
            }
        }
        $fileSize = self::deleteFiles($files);
        /*
         * The product credit-back -- the same arithmetic as `changeStorageLimit()` above, for the
         * same reason. `$user` is dereferenced unguarded here and that is PRE-EXISTING: this method
         * has always assumed `$company_id` names a row. Left as it is, because adding a guard would
         * change which callers silently stop crediting, and that is a separate decision from the
         * arithmetic this slice was opened for.
         *
         * THE ACCOUNT IS RESOLVED THE SAME WAY THE CHARGE RESOLVES IT -- `P1-SEC-64b (f)`; see
         * `updateStorageLimit()`. `QuotaOwner::forPresentedId()` only ever answers with an id that
         * names a row (the caller's own, or the input unchanged), so the unguarded dereference below
         * is no more exposed than it was.
         */
        $companyId = \App\Support\Saas\QuotaOwner::forPresentedId($company_id);
        \App\Support\Storage\StorageUsage::onAccount($companyId, function ($user) use ($fileSize) {
            $total_storage = \App\Support\Storage\StorageUsage::minus($user->storage_limit, $fileSize);

            $user->storage_limit = \App\Support\Storage\StorageUsage::persist($total_storage);
            $user->save();
        });

        return true;
    }


    public static function keyWiseUpload_file($request, $key_name, $name, $path, $data_key, $custom_validation = [])
    {
        $multifile = [
            $key_name => $request->file($key_name)[$data_key],
        ];
        try {
            $settings = Setting::where('store_id', 1)->pluck('value', 'name')->toArray();

            if (!isset($settings['storage_setting'])) {
                $settings = Utility::Setting();
            }

            if (!empty($settings['storage_setting'])) {

                if ($settings['storage_setting'] == 'wasabi') {

                    config(
                        [
                            'filesystems.disks.wasabi.key' => $settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.endpoint' => 'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com'
                        ]
                    );

                    $max_size = !empty($settings['wasabi_max_upload_size']) ? $settings['wasabi_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['wasabi_storage_validation']) ? $settings['wasabi_storage_validation'] : '';
                } else if ($settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $settings['s3_key'],
                            'filesystems.disks.s3.secret' => $settings['s3_secret'],
                            'filesystems.disks.s3.region' => $settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $settings['s3_bucket'],
                            'filesystems.disks.s3.use_path_style_endpoint' => false,
                        ]
                    );
                    $max_size = !empty($settings['s3_max_upload_size']) ? $settings['s3_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['s3_storage_validation']) ? $settings['s3_storage_validation'] : '';
                } else {
                    $max_size = !empty($settings['local_storage_max_upload_size']) ? $settings['local_storage_max_upload_size'] : '2048';

                    $mimes =  !empty($settings['local_storage_validation']) ? $settings['local_storage_validation'] : '';
                }


                $file = $request->$key_name;

                // P1-SEC-73 (keyWiseUpload_file): ONE decision for every caller -- see App\Services\PlatformUploadPolicy. This was `mimes:<list>` and `max:` alone, built only
                // `if (empty($image))`: the sixth argument skipped it, the CLIENT'S extension was never looked at (the stored name keeps it, and a
                // server acts on the name), and an empty list parsed to `mimes:[null]` and passed everything.
                $refusal = \App\Services\PlatformUploadPolicy::refusal($multifile[$key_name], (string) $name, (string) $mimes, $max_size, $custom_validation);

                if ($refusal !== null) {
                    $res = [
                        'flag' => 0,
                        'msg' => $refusal,
                    ];
                    return $res;
                } else {

                    // P1-SEC-71 (keyWiseUpload_file): a stranger's upload never replaces a file that is already there -- see PlatformUploadPolicy::nonReplacingName().
                    $name = \App\Services\PlatformUploadPolicy::nonReplacingName($settings['storage_setting'] == 'local' ? 'theme' : (string) $settings['storage_setting'], $settings['storage_setting'] == 'local' ? 'uploads/' . $path : (string) $path, $name);

                    if ($settings['storage_setting'] == 'local') {
                        // $path = $path . '/';
                        $path = 'uploads/' . $path . '/';
                        createAndSetPermissionsRecursively($path, 'theme');
                        $written = \Storage::disk('theme')->putFileAs(
                            $path,
                            $request->file($key_name)[$data_key],
                            $name
                        );
                        // P1-SEC-73 (keyWiseUpload_file): a failed write is a failure, not a URL for a file that does not exist.
                        if (! is_string($written) || $written === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }


                        $path = $path . $name;
                    } else if ($settings['storage_setting'] == 'wasabi') {

                        $path = \Storage::disk('wasabi')->putFileAs(
                            $path,
                            $request->file($key_name)[$data_key],
                            $name
                        );
                        // P1-SEC-73 (keyWiseUpload_file, wasabi): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }

                        // $path = $path.$name;

                    } else if ($settings['storage_setting'] == 's3') {

                        $path = \Storage::disk('s3')->putFileAs(
                            $path,
                            $request->file($key_name)[$data_key],
                            $name
                        );
                        // P1-SEC-73 (keyWiseUpload_file, s3): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                    }

                    $image_url = '';
                    if ($settings['storage_setting'] == 'local') {
                        $image_url = url($path);
                    } else if ($settings['storage_setting'] == 'wasabi') {
                        $image_url = \Storage::disk('wasabi')->url($path);
                    } else if ($settings['storage_setting'] == 's3') {
                        $image_url = \Storage::disk('s3')->url($path);
                    }


                    $res = [
                        'flag' => 1,
                        'msg'  => 'success',
                        'url'  => $path,
                        'full_url'  => $image_url
                    ];
                    return $res;
                }
            } else {
                $res = [
                    'flag' => 0,
                    'msg' => __('Please set proper configuration for storage.'),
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

    public static function get_theme()
    {
        $theme = Theme::active();
        if (!$theme) {
            $theme = config('theme.parent');
        }
        return $theme;
    }

    /**
     * Is the signed-in customer a customer OF THIS STORE?  P4-F123.
     *
     * THIS USED TO MEMOISE ITS ANSWER IN TWO PROCESS-GLOBAL STATICS KEYED ON NOTHING:
     *
     *     private static $store_id = null;
     *     private static $customer = null;
     *     ...
     *     if (is_null(self::$store_id)) { self::$store_id = Store::where('slug', $slug)->...; }
     *     else                          { $store_id = self::$store_id; }
     *     if (is_null(self::$customer)) { self::$customer = Customer::where('store_id', $store_id)
     *                                        ->where('email', $auth_customer->email)->count(); }
     *     else                          { $customer = self::$customer; }
     *
     * The first call for ANY slug filled both, and every later call in the process returned them --
     * whatever slug it was given, whoever was signed in. Not keyed on the slug, not on the customer,
     * not on anything.
     *
     * WHAT IT DECIDES, which is why this was worth removing rather than documenting: this function is
     * the switch that chooses which cart reader prices a basket --
     * `ApiController::couponSpendBaseline:118` and `apply_coupon:4619` both branch on it between
     * `Cart::cart_list_cookie()` and `cart_list()`. A stale answer prices the signed-in `carts` rows
     * where the guest cookie basket was intended, or the reverse, underneath the whole coupon
     * arithmetic.
     *
     * PRODUCTION WAS HARDENING, NOT A HOLE, and that was measured rather than assumed: all 21 call
     * sites are controllers, middleware or views -- no job, listener, command or observer -- so under
     * PHP-FPM the statics died with the request, and within one request the slug is the route's store
     * and the authenticated customer does not change.
     *
     * IN THE TEST SUITE IT WAS LIVE. MEASURED: `CustomerAuthCheck()` returned TRUE for a customer of
     * another store, because the previous test in the same PHPUnit process had filled the memo and
     * `RefreshDatabase` had meanwhile restarted the id space.
     * `tests/Feature/Security/CustomerAuthCheckIsNotMemoisedTest` drives exactly that sequence.
     *
     * THE RULE THIS BELONGS TO, worth stating because this codebase has three recorded variants of
     * it: a process-static memo of SCHEMA is safe (`BulkDeleteTenantGuard::$storeColumnMemo` caches
     * which tables carry a store column, and the schema does not change inside a test process); a
     * process-static memo of ROWS, IDS or COUNTS is not, because `RefreshDatabase` restarts the id
     * space inside the static's lifetime. Where a request-scoped memo really is needed, `StoreScope`
     * already solves it properly -- it pairs each memo with the container instance it was built under
     * and discards it when that changes (`forgetSlugMemoIfStale()`, `forgetOwnedStoreMemoIfStale()`).
     * Here the two queries are a slug lookup and a count against `Cachable` models, which is cheaper
     * than a global.
     *
     * Found by independent review sweeping for the shape of a defect this phase had just introduced
     * and removed in `App\Support\Commerce\StorePlan`.
     */
    public static function CustomerAuthCheck($slug = null)
    {
        if ($slug == null) {
            $slug = \Request::segment(1);
        }
        $auth_customer = auth('customers')->user();
        if (!empty($auth_customer)) {
            $store_id = Store::where('slug', $slug)->pluck('id')->first();
            $customer = Customer::where('store_id', $store_id)
                ->where('email', $auth_customer->email)
                ->count();
            if ($customer > 0) {
                return true;
            } else {
                return false;
            }
        } else {
            return false;
        }
    }

    /**
     * THE VENDOR'S ADD-ON CATALOGUE, AND IT MUST NOT BE ABLE TO TAKE A SCREEN DOWN. MARKET-001.
     *
     * WHAT THIS RETURNED BEFORE, AND WHAT THAT COST. The body was
     * `json_decode(file_get_contents('https://ecom-demo.workdo.io/cronjob/addon.json'), true)`
     * inside a `try`, with `return []` in the catch and **no return statement on the fall-through**:
     *
     *   - the fetch fails -> Laravel's `HandleExceptions::handleError` turns the warning into an
     *     `ErrorException`, which IS an `Exception`, so the catch fires -> `[]`;
     *   - the fetch succeeds but the payload is empty -> falls off the end -> **null**.
     *
     * Both values go straight into a view. `resources/views/module/index.blade.php` guards every
     * use; `addon/index.blade.php` does `@foreach ($theme['theme'] ...)` and `addon/apps.blade.php`
     * does `@foreach ($apps['apps'] ...)`, neither guarded. MEASURED by rendering those two views
     * with each value: **"Undefined array key"**, which Laravel raises as an `ErrorException` and
     * the operator sees as **HTTP 500**. So `GET /addon` and `GET /addon-apps` were down for any
     * installation whose egress does not reach that host -- which is the normal state of a
     * restricted production network, and is not an edge case.
     *
     * THREE THINGS CHANGE AND NOTHING ELSE:
     *
     *  1. THE SHAPE IS GUARANTEED. The three keys every view reads -- `theme`, `apps`, `add_ons` --
     *     are always present and always arrays, whatever the remote said. The views are guarded as
     *     well (belt and braces, since either alone would do and neither is where a reader looks).
     *  2. `\Throwable`, NOT `\Exception`. A PHP `Error` -- `json_decode` on a resource, a TypeError
     *     from a changed payload -- is not an `Exception` and was not caught at all. The same
     *     correction `PackageServiceProvider`'s addon loader needed, for the same reason.
     *  3. A TIMEOUT. `file_get_contents` on a URL uses `default_socket_timeout`, which is **60
     *     seconds** by default, so a hanging vendor host held the operator's screen for a minute
     *     before failing. Six seconds is enough for a catalogue nobody is waiting on.
     *
     * WHAT DELIBERATELY DOES NOT CHANGE: the call is still made, to the same host. Whether a
     * first-party catalogue should replace the vendor's is `MARKET-001`'s question and is coupled to
     * `MARKET-003`'s unapproved commercial model -- an owner decision, not a bug fix. And the result
     * is still not cached: `Cache::remember` here would need a TTL nobody has chosen, and the
     * failure mode this closes was a 500, not a slow page.
     */
    public static function BuyMoreTheme(): array
    {
        $empty = ['theme' => [], 'apps' => [], 'add_ons' => []];

        try {
            $raw = @file_get_contents(
                'https://ecom-demo.workdo.io/cronjob/addon.json',
                false,
                stream_context_create(['http' => ['timeout' => 6]])
            );

            if (! is_string($raw) || $raw === '') {
                return $empty;
            }

            $json = json_decode($raw, true);

            if (! is_array($json)) {
                return $empty;
            }

            foreach (array_keys($empty) as $key) {
                $json[$key] = isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];
            }

            return $json;
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    public static function flagOfCountry()
    {
        $arr = [
            'ar' => '🇦🇪 ar',
            'da' => '🇩🇰 ad',
            'de' => '🇩🇪 de',
            'es' => '🇪🇸 es',
            'fr' => '🇫🇷 fr',
            'it'    =>  '🇮🇹 it',
            'ja' => '🇯🇵 ja',
            'nl' => '🇳🇱 nl',
            'pl' => '🇵🇱 pl',
            'ru' => '🇷🇺 ru',
            'pt' => '🇵🇹 pt',
            'en' => '🇮🇳 en',
            'tr' => '🇹🇷 tr',
            'pt-br' => '🇧🇷 pt-br',
        ];
        return $arr;
    }

    public static function replaceVariable($content, $obj)
    {
        $arrVariable = [
            '{store_name}',
            '{order_no}',
            '{customer_name}',
            '{billing_address}',
            '{billing_country}',
            '{billing_city}',
            '{billing_postalcode}',
            '{shipping_address}',
            '{shipping_country}',
            '{shipping_city}',
            '{shipping_postalcode}',
            '{item_variable}',
            '{qty_total}',
            '{sub_total}',
            '{discount_amount}',
            '{shipping_amount}',
            '{total_tax}',
            '{final_total}',
            '{sku}',
            '{quantity}',
            '{product_name}',
            '{product_id}',
            '{variant_name}',
            '{item_tax}',
            '{item_total}',
            '{app_name}',
            '{cart_table}',
            '{wish-list_table}',
        ];
        $arrValue = [
            'store_name' => '',
            'order_no' => '',
            'customer_name' => '',
            'billing_address' => '',
            'billing_country' => '',
            'billing_city' => '',
            'billing_postalcode' => '',
            'shipping_address' => '',
            'shipping_country' => '',
            'shipping_city' => '',
            'shipping_postalcode' => '',
            'item_variable' => '',
            'qty_total' => '',
            'sub_total' => '',
            'discount_amount' => '',
            'shipping_amount' => '',
            'total_tax' => '',
            'final_total' => '',
            'sku' => '',
            'quantity' => '',
            'product_name' => '',
            'product_id' => '',
            'variant_name' => '',
            'item_tax' => '',
            'item_total' => '',
            'app_name' => '',
            'cart_table' => '',
            'wishlist_table' => '',
        ];

        foreach ($obj as $key => $val) {
            $arrValue[$key] = $val;
        }

        $arrValue['app_name'] = env('APP_NAME');
        $arrValue['app_url'] = '<a href="' . env('APP_URL') . '" target="_blank">' . env('APP_URL') . '</a>';

        return str_replace($arrVariable, array_values($arrValue), $content);
    }

    public static function payment_data($payment = '', $store_id = '')
    {
        if (empty($theme_id)) {
            $theme_id = APP_THEME();
        }
        if (empty($store_id)) {
            $store_id = getCurrentStore();
        }

        $Setting_array['status'] = 'off';
        $Setting_array['name'] = 'Other Payment';
        $Setting_array['image'] = '';
        $Setting_array['detail'] = '';

        // COD
        if ($payment == 'cod') {
            $is_cod_enabled = Utility::GetValueByName('is_cod_enabled', $store_id);
            $cod_info = Utility::GetValueByName('cod_info', $store_id);
            $cod_image = Utility::GetValueByName('cod_image', $store_id);
            $Setting_array['status'] = (!empty($is_cod_enabled) && $is_cod_enabled == 'on') ? 'on' : 'off';
            $Setting_array['name'] = 'COD';
            $Setting_array['image'] = $cod_image;
            $Setting_array['detail'] = $cod_info;
        }

        // Bank Transfer
        if ($payment == 'bank_transfer') {
            $bank_transfer_info = Utility::GetValueByName('bank_transfer', $store_id);
            $is_bank_transfer_enabled = Utility::GetValueByName('is_bank_transfer_enabled', $store_id);
            $bank_transfer_image = Utility::GetValueByName('bank_transfer_image', $store_id);
            $Setting_array['status'] = (!empty($is_bank_transfer_enabled) && $is_bank_transfer_enabled == 'on') ? 'on' : 'off';
            $Setting_array['name'] = 'Bank Transfer';
            $Setting_array['image'] = $bank_transfer_image;
            $Setting_array['detail'] = !empty($bank_transfer_info) ? $bank_transfer_info : '';
        }

        // Stripe (Creadit card)
        if ($payment == 'stripe') {
            $is_Stripe_enabled = \App\Models\Utility::GetValueByName('is_stripe_enabled', $store_id);
            $publishable_key = \App\Models\Utility::GetValueByName('publishable_key', $store_id);
            $stripe_secret = \App\Models\Utility::GetValueByName('stripe_secret', $store_id);
            $Stripe_image = \App\Models\Utility::GetValueByName('stripe_image', $store_id);

            $Setting_array['status'] = $is_Stripe_enabled;
            $Setting_array['name'] = 'Stripe';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $Stripe_image;
            $Setting_array['stripe_publishable_key'] = $publishable_key;
            $Setting_array['stripe_secret_key'] = $stripe_secret;
        }

        // Paystack
        if ($payment == 'paystack') {
            $is_paystack_enabled = \App\Models\Utility::GetValueByName('is_paystack_enabled', $store_id);
            $paystack_public_key = \App\Models\Utility::GetValueByName('paystack_public_key', $store_id);
            $paystack_secret = \App\Models\Utility::GetValueByName('paystack_secret', $store_id);
            $paystack_image = \App\Models\Utility::GetValueByName('paystack_image', $store_id);

            $Setting_array['status'] = $is_paystack_enabled;
            $Setting_array['name'] = 'Paystack';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paystack_image;
            $Setting_array['paystack_public_key'] = $paystack_public_key;
            $Setting_array['paystack_secret'] = $paystack_secret;
        }

        // Skrill
        if ($payment == 'skrill') {
            $is_skrill_enabled = \App\Models\Utility::GetValueByName('is_skrill_enabled', $store_id);
            $skrill_email = \App\Models\Utility::GetValueByName('skrill_email', $store_id);
            $skrill_image = \App\Models\Utility::GetValueByName('skrill_image', $store_id);

            $Setting_array['status'] = $is_skrill_enabled;
            $Setting_array['name'] = 'Mercado Pago';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $skrill_image;
            $Setting_array['skrill_email'] = $skrill_email;
        }

        // Mercado
        if ($payment == 'Mercado') {
            $is_mercado_enabled = \App\Models\Utility::GetValueByName('is_mercado_enabled', $store_id);
            $mercado_mode = \App\Models\Utility::GetValueByName('mercado_mode', $store_id);
            $mercado_access_token = \App\Models\Utility::GetValueByName('mercado_access_token', $store_id);
            $mercado_image = \App\Models\Utility::GetValueByName('mercado_image', $store_id);

            $Setting_array['status'] = $is_mercado_enabled;
            $Setting_array['name'] = 'Mercado Pago';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $mercado_image;
            $Setting_array['mercado_mode'] = $mercado_mode;
            $Setting_array['mercado_access_token'] = $mercado_access_token;
        }

        // PaymentWall
        if ($payment == 'paymentwall') {
            $is_paymentwall_enabled = \App\Models\Utility::GetValueByName('is_paymentwall_enabled', $store_id);
            $paymentwall_public_key = \App\Models\Utility::GetValueByName('paymentwall_public_key', $store_id);
            $paymentwall_private_key = \App\Models\Utility::GetValueByName('paymentwall_private_key', $store_id);
            $paymentwall_image = \App\Models\Utility::GetValueByName('paymentwall_image', $store_id);

            $Setting_array['status'] = $is_paymentwall_enabled;
            $Setting_array['name'] = 'PaymentWall';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paymentwall_image;
            $Setting_array['paymentwall_public_key'] = $paymentwall_public_key;
            $Setting_array['paymentwall_private_key'] = $paymentwall_private_key;
        }

        // Razorpay
        if ($payment == 'Razorpay') {
            $is_razorpay_enabled = \App\Models\Utility::GetValueByName('is_razorpay_enabled', $store_id);
            $razorpay_public_key = \App\Models\Utility::GetValueByName('razorpay_public_key', $store_id);
            $razorpay_secret_key = \App\Models\Utility::GetValueByName('razorpay_secret_key', $store_id);
            $razorpay_image = \App\Models\Utility::GetValueByName('razorpay_image', $store_id);

            $Setting_array['status'] = $is_razorpay_enabled;
            $Setting_array['name'] = 'Razorpay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $razorpay_image;
            $Setting_array['razorpay_public_key'] = $razorpay_public_key;
            $Setting_array['razorpay_secret_key'] = $razorpay_secret_key;
        }
        //paypal
        if ($payment == 'paypal') {
            $is_paypal_enabled = \App\Models\Utility::GetValueByName('is_paypal_enabled', $store_id);
            $paypal_client_id = \App\Models\Utility::GetValueByName('paypal_client_id', $store_id);
            $paypal_secret = \App\Models\Utility::GetValueByName('paypal_secret', $store_id);
            $paypal_mode = \App\Models\Utility::GetValueByName('paypal_mode', $store_id);
            $paypal_image = \App\Models\Utility::GetValueByName('paypal_image', $store_id);

            $Setting_array['status'] = $is_paypal_enabled;
            $Setting_array['name'] = 'Paypal';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paypal_image;
            $Setting_array['paypal_client_id'] = $paypal_client_id;
            $Setting_array['paypal_secret'] = $paypal_secret;
            $Setting_array['paypal_mode'] = $paypal_mode;
        }

        //flutterwave
        if ($payment == 'flutterwave') {
            $is_flutterwave_enabled = \App\Models\Utility::GetValueByName('is_flutterwave_enabled', $store_id);
            $public_key = \App\Models\Utility::GetValueByName('public_key', $store_id);
            $flutterwave_secret = \App\Models\Utility::GetValueByName('flutterwave_secret', $store_id);
            $flutterwave_image = \App\Models\Utility::GetValueByName('flutterwave_image', $store_id);

            $Setting_array['status'] = $is_flutterwave_enabled;
            $Setting_array['name'] = 'Flutterwave';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $flutterwave_image;
            $Setting_array['public_key'] = $public_key;
            $Setting_array['flutterwave_secret'] = $flutterwave_secret;
        }
        //paytm
        if ($payment == 'paytm') {
            $is_paytm_enabled = \App\Models\Utility::GetValueByName('is_paytm_enabled', $store_id);
            $paytm_merchant_id = \App\Models\Utility::GetValueByName('paytm_merchant_id', $store_id);
            $paytm_industry_type = \App\Models\Utility::GetValueByName('paytm_industry_type', $store_id);
            $paytm_merchant_key = \App\Models\Utility::GetValueByName('paytm_merchant_key', $store_id);
            $paytm_image = \App\Models\Utility::GetValueByName('paytm_image', $store_id);
            $paypm_mode = \App\Models\Utility::GetValueByName('paypm_mode', $store_id);


            $Setting_array['status'] = $is_paytm_enabled;
            $Setting_array['name'] = 'Paytm';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paytm_image;
            $Setting_array['paytm_merchant_id'] = $paytm_merchant_id;
            $Setting_array['paytm_industry_type'] = $paytm_industry_type;
            $Setting_array['paytm_merchant_key'] = $paytm_merchant_key;
            $Setting_array['paypm_mode'] = $paypm_mode;
        }
        //mollie
        if ($payment == 'mollie') {
            $is_mollie_enabled = \App\Models\Utility::GetValueByName('is_mollie_enabled', $store_id);
            $mollie_api_key = \App\Models\Utility::GetValueByName('mollie_api_key', $store_id);
            $mollie_profile_id = \App\Models\Utility::GetValueByName('mollie_profile_id', $store_id);
            $mollie_partner_id = \App\Models\Utility::GetValueByName('mollie_partner_id', $store_id);
            $mollie_image = \App\Models\Utility::GetValueByName('mollie_image', $store_id);
            $mollie_unfo = \App\Models\Utility::GetValueByName('mollie_unfo', $store_id);


            $Setting_array['status'] = $is_mollie_enabled;
            $Setting_array['name'] = 'Mollie';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $mollie_image;
            $Setting_array['mollie_api_key'] = $mollie_api_key;
            $Setting_array['mollie_profile_id'] = $mollie_profile_id;
            $Setting_array['mollie_partner_id'] = $mollie_partner_id;
            $Setting_array['mollie_unfo'] = $mollie_unfo;
        }
        //coingate
        if ($payment == 'coingate') {
            $is_coingate_enabled = \App\Models\Utility::GetValueByName('is_coingate_enabled', $store_id);
            $coingate_mode = \App\Models\Utility::GetValueByName('coingate_mode', $store_id);
            $coingate_auth_token = \App\Models\Utility::GetValueByName('coingate_auth_token', $store_id);
            $coingate_image = \App\Models\Utility::GetValueByName('coingate_image', $store_id);
            $coingate_unfo = \App\Models\Utility::GetValueByName('coingate_unfo', $store_id);


            $Setting_array['status'] = $is_coingate_enabled;
            $Setting_array['name'] = 'coingate';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $coingate_image;
            $Setting_array['coingate_mode'] = $coingate_mode;
            $Setting_array['coingate_auth_token'] = $coingate_auth_token;
            $Setting_array['coingate_image'] = $coingate_image;
        }
        // toyyibpay
        if ($payment == 'toyyibpay') {
            $is_toyyibpay_enabled = \App\Models\Utility::GetValueByName('is_toyyibpay_enabled', $store_id);
            $toyyibpay_category_code = \App\Models\Utility::GetValueByName('toyyibpay_category_code', $store_id);
            $toyyibpay_secret_key = \App\Models\Utility::GetValueByName('toyyibpay_secret_key', $store_id);
            $toyyibpay_image = \App\Models\Utility::GetValueByName('toyyibpay_image', $store_id);
            $toyyibpay_unfo = \App\Models\Utility::GetValueByName('toyyibpay_unfo', $store_id);


            $Setting_array['status'] = $is_toyyibpay_enabled;
            $Setting_array['name'] = 'toyyibpay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $toyyibpay_image;
            $Setting_array['toyyibpay_category_code'] = $toyyibpay_category_code;
            $Setting_array['toyyibpay_secret_key'] = $toyyibpay_secret_key;
            $Setting_array['toyyibpay_image'] = $toyyibpay_image;
        }
        // sspay
        if ($payment == 'sspay') {
            $is_sspay_enabled = \App\Models\Utility::GetValueByName('is_sspay_enabled', $store_id);
            $sspay_category_code = \App\Models\Utility::GetValueByName('sspay_category_code', $store_id);
            $sspay_secret_key = \App\Models\Utility::GetValueByName('sspay_secret_key', $store_id);
            $sspay_image = \App\Models\Utility::GetValueByName('sspay_image', $store_id);
            $sspay_unfo = \App\Models\Utility::GetValueByName('sspay_unfo', $store_id);


            $Setting_array['status'] = $is_sspay_enabled;
            $Setting_array['name'] = 'sspay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $sspay_image;
            $Setting_array['sspay_category_code'] = $sspay_category_code;
            $Setting_array['sspay_secret_key'] = $sspay_secret_key;
            $Setting_array['sspay_image'] = $sspay_image;
        }
        // paytabs
        if ($payment == 'Paytabs') {
            $is_paytabs_enabled = \App\Models\Utility::GetValueByName('is_paytabs_enabled', $store_id);
            $paytabs_profile_id = \App\Models\Utility::GetValueByName('paytabs_profile_id', $store_id);
            $paytabs_server_key = \App\Models\Utility::GetValueByName('paytabs_server_key', $store_id);
            $paytabs_region = \App\Models\Utility::GetValueByName('paytabs_region', $store_id);
            $paytabs_image = \App\Models\Utility::GetValueByName('paytabs_image', $store_id);
            $paytabs_unfo = \App\Models\Utility::GetValueByName('paytabs_unfo', $store_id);


            $Setting_array['status'] = $is_paytabs_enabled;
            $Setting_array['name'] = 'Paytabs';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paytabs_image;
            $Setting_array['paytabs_profile_id'] = $paytabs_profile_id;
            $Setting_array['paytabs_server_key'] = $paytabs_server_key;
            $Setting_array['paytabs_region'] = $paytabs_region;
            $Setting_array['paytabs_image'] = $paytabs_image;
        }
        //iyzipay
        if ($payment == 'iyzipay') {
            $is_iyzipay_enabled = \App\Models\Utility::GetValueByName('is_iyzipay_enabled', $store_id);
            $iyzipay_unfo = \App\Models\Utility::GetValueByName('iyzipay_unfo', $store_id);
            $iyzipay_secret_key = \App\Models\Utility::GetValueByName('iyzipay_secret_key', $store_id);
            $iyzipay_private_key = \App\Models\Utility::GetValueByName('iyzipay_private_key', $store_id);
            $iyzipay_image = \App\Models\Utility::GetValueByName('iyzipay_image', $store_id);
            $iyzipay_mode = \App\Models\Utility::GetValueByName('iyzipay_mode', $store_id);

            $Setting_array['status'] = $is_iyzipay_enabled;
            $Setting_array['name'] = 'IyziPay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $iyzipay_image;
            $Setting_array['iyzipay_mode'] = $iyzipay_mode;
            $Setting_array['iyzipay_private_key'] = $iyzipay_private_key;
            $Setting_array['iyzipay_secret_key'] = $iyzipay_secret_key;
            $Setting_array['iyzipay_image'] = $iyzipay_image;
        }
        //PayFast
        if ($payment == 'payfast') {
            $is_payfast_enabled = \App\Models\Utility::GetValueByName('is_payfast_enabled', $store_id);
            $payfast_unfo = \App\Models\Utility::GetValueByName('payfast_unfo', $store_id);
            $payfast_merchant_id = \App\Models\Utility::GetValueByName('payfast_merchant_id', $store_id);
            $payfast_salt_passphrase = \App\Models\Utility::GetValueByName('payfast_salt_passphrase', $store_id);
            $payfast_merchant_key = \App\Models\Utility::GetValueByName('payfast_merchant_key', $store_id);
            $payfast_image = \App\Models\Utility::GetValueByName('payfast_image', $store_id);
            $payfast_mode = \App\Models\Utility::GetValueByName('payfast_mode', $store_id);

            $Setting_array['status'] = $is_payfast_enabled;
            $Setting_array['name'] = 'payfast';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $payfast_image;
            $Setting_array['payfast_mode'] = $payfast_mode;
            $Setting_array['payfast_merchant_key'] = $payfast_merchant_key;
            $Setting_array['payfast_salt_passphrase'] = $payfast_salt_passphrase;
            $Setting_array['payfast_merchant_id'] = $payfast_merchant_id;
            $Setting_array['payfast_image'] = $payfast_image;
        }
        //Benefit
        if ($payment == 'benefit') {
            $is_benefit_enabled = \App\Models\Utility::GetValueByName('is_benefit_enabled', $store_id);
            $benefit_unfo = \App\Models\Utility::GetValueByName('benefit_unfo', $store_id);
            $benefit_secret_key = \App\Models\Utility::GetValueByName('benefit_secret_key', $store_id);
            $benefit_private_key = \App\Models\Utility::GetValueByName('benefit_private_key', $store_id);
            $benefit_image = \App\Models\Utility::GetValueByName('benefit_image', $store_id);

            $Setting_array['status'] = $is_benefit_enabled;
            $Setting_array['name'] = 'Benefit';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $benefit_image;
            $Setting_array['benefit_private_key'] = $benefit_private_key;
            $Setting_array['benefit_secret_key'] = $benefit_secret_key;
            $Setting_array['benefit_image'] = $benefit_image;
        }

        //Cashfree
        if ($payment == 'cashfree') {
            $is_cashfree_enabled = \App\Models\Utility::GetValueByName('is_cashfree_enabled', $store_id);
            $cashfree_unfo = \App\Models\Utility::GetValueByName('cashfree_unfo', $store_id);
            $cashfree_secret_key = \App\Models\Utility::GetValueByName('cashfree_secret_key', $store_id);
            $cashfree_key = \App\Models\Utility::GetValueByName('cashfree_key', $store_id);
            $cashfree_image = \App\Models\Utility::GetValueByName('cashfree_image', $store_id);

            $Setting_array['status'] = $is_cashfree_enabled;
            $Setting_array['name'] = 'Cashfree';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $cashfree_image;
            $Setting_array['cashfree_key'] = $cashfree_key;
            $Setting_array['cashfree_secret_key'] = $cashfree_secret_key;
            $Setting_array['cashfree_image'] = $cashfree_image;
        }

        //Aamarpay
        if ($payment == 'aamarpay') {
            $is_aamarpay_enabled = \App\Models\Utility::GetValueByName('is_aamarpay_enabled', $store_id);
            $aamarpay_unfo = \App\Models\Utility::GetValueByName('aamarpay_unfo', $store_id);
            $aamarpay_signature_key = \App\Models\Utility::GetValueByName('aamarpay_signature_key', $store_id);
            $aamarpay_description = \App\Models\Utility::GetValueByName('aamarpay_description', $store_id);
            $aamarpay_store_id = \App\Models\Utility::GetValueByName('aamarpay_store_id', $store_id);
            $aamarpay_image = \App\Models\Utility::GetValueByName('aamarpay_image', $store_id);

            $Setting_array['status'] = $is_aamarpay_enabled;
            $Setting_array['name'] = 'Aamarpay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $aamarpay_image;
            $Setting_array['aamarpay_store_id'] = $aamarpay_store_id;
            $Setting_array['aamarpay_description'] = $aamarpay_description;
            $Setting_array['aamarpay_signature_key'] = $aamarpay_signature_key;
            $Setting_array['aamarpay_image'] = $aamarpay_image;
        }

        //Telegram
        if ($payment == 'telegram') {
            $is_telegram_enabled = \App\Models\Utility::GetValueByName('is_telegram_enabled', $store_id);
            $telegram_unfo = \App\Models\Utility::GetValueByName('telegram_unfo', $store_id);
            $telegram_access_token = \App\Models\Utility::GetValueByName('telegram_access_token', $store_id);
            $telegram_chat_id = \App\Models\Utility::GetValueByName('telegram_chat_id', $store_id);
            $telegram_image = \App\Models\Utility::GetValueByName('telegram_image', $store_id);

            $Setting_array['status'] = $is_telegram_enabled;
            $Setting_array['name'] = 'Telegram';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $telegram_image;
            $Setting_array['telegram_chat_id'] = $telegram_chat_id;
            $Setting_array['telegram_access_token'] = $telegram_access_token;
            $Setting_array['telegram_image'] = $telegram_image;
        }

        //Whatsapp
        if ($payment == 'whatsapp') {
            $is_whatsapp_enabled = \App\Models\Utility::GetValueByName('is_whatsapp_enabled', $store_id);
            $whatsapp_unfo = \App\Models\Utility::GetValueByName('whatsapp_unfo', $store_id);
            $whatsapp_number = \App\Models\Utility::GetValueByName('whatsapp_number', $store_id);
            $whatsapp_image = \App\Models\Utility::GetValueByName('whatsapp_image', $store_id);

            $Setting_array['status'] = $is_whatsapp_enabled;
            $Setting_array['name'] = 'Whatsapp';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $whatsapp_image;
            $Setting_array['whatsapp_number'] = $whatsapp_number;
            $Setting_array['whatsapp_image'] = $whatsapp_image;
        }

        //PayTR
        if ($payment == 'paytr') {
            $is_paytr_enabled = \App\Models\Utility::GetValueByName('is_paytr_enabled', $store_id);
            $paytr_unfo = \App\Models\Utility::GetValueByName('paytr_unfo', $store_id);
            $paytr_merchant_id = \App\Models\Utility::GetValueByName('paytr_merchant_id', $store_id);
            $paytr_merchant_key = \App\Models\Utility::GetValueByName('paytr_merchant_key', $store_id);
            $paytr_salt_key = \App\Models\Utility::GetValueByName('paytr_salt_key', $store_id);
            $paytr_image = \App\Models\Utility::GetValueByName('paytr_image', $store_id);

            $Setting_array['status'] = $is_paytr_enabled;
            $Setting_array['name'] = 'PayTR';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paytr_image;
            $Setting_array['paytr_salt_key'] = $paytr_salt_key;
            $Setting_array['paytr_merchant_key'] = $paytr_merchant_key;
            $Setting_array['paytr_merchant_id'] = $paytr_merchant_id;
            $Setting_array['paytr_image'] = $paytr_image;
        }

        //Yookassa
        if ($payment == 'yookassa') {
            $is_yookassa_enabled = \App\Models\Utility::GetValueByName('is_yookassa_enabled', $store_id);
            $yookassa_unfo = \App\Models\Utility::GetValueByName('yookassa_unfo', $store_id);
            $yookassa_shop_id_key = \App\Models\Utility::GetValueByName('yookassa_shop_id_key', $store_id);
            $yookassa_secret_key = \App\Models\Utility::GetValueByName('yookassa_secret_key', $store_id);
            $yookassa_image = \App\Models\Utility::GetValueByName('yookassa_image', $store_id);

            $Setting_array['status'] = \App\Payments\RetiredGateways::status('yookassa', $is_yookassa_enabled);
            $Setting_array['name'] = 'Yookassa';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $yookassa_image;
            $Setting_array['yookassa_secret_key'] = $yookassa_secret_key;
            $Setting_array['yookassa_shop_id_key'] = $yookassa_shop_id_key;
            $Setting_array['yookassa_image'] = $yookassa_image;
        }
        //Xendit
        if ($payment == 'Xendit') {
            $is_Xendit_enabled = \App\Models\Utility::GetValueByName('is_Xendit_enabled', $store_id);
            $Xendit_unfo = \App\Models\Utility::GetValueByName('Xendit_unfo', $store_id);
            $Xendit_api_key = \App\Models\Utility::GetValueByName('Xendit_api_key', $store_id);
            $Xendit_token_key = \App\Models\Utility::GetValueByName('Xendit_token_key', $store_id);
            $Xendit_image = \App\Models\Utility::GetValueByName('Xendit_image', $store_id);

            $Setting_array['status'] = $is_Xendit_enabled;
            $Setting_array['name'] = 'Xendit';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $Xendit_image;
            $Setting_array['Xendit_token_key'] = $Xendit_token_key;
            $Setting_array['Xendit_api_key'] = $Xendit_api_key;
            $Setting_array['Xendit_image'] = $Xendit_image;
        }

        //Midtrans
        if ($payment == 'midtrans') {
            $is_midtrans_enabled = \App\Models\Utility::GetValueByName('is_midtrans_enabled', $store_id);
            $midtrans_unfo = \App\Models\Utility::GetValueByName('midtrans_unfo', $store_id);
            $midtrans_secret_key = \App\Models\Utility::GetValueByName('midtrans_secret_key', $store_id);
            $midtrans_image = \App\Models\Utility::GetValueByName('midtrans_image', $store_id);

            $Setting_array['status'] = $is_midtrans_enabled;
            $Setting_array['name'] = 'Midtrans';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $midtrans_image;
            $Setting_array['midtrans_secret_key'] = $midtrans_secret_key;
            $Setting_array['midtrans_image'] = $midtrans_image;
        }

        //POS
        if ($payment == 'POS') {
            $Setting_array['name'] = 'POS';
        }

        //Nepalste
        if ($payment == 'Nepalste') {
            $is_nepalste_enabled = \App\Models\Utility::GetValueByName('is_nepalste_enabled', $store_id);
            $nepalste_unfo = \App\Models\Utility::GetValueByName('nepalste_unfo', $store_id);
            $nepalste_public_key = \App\Models\Utility::GetValueByName('nepalste_public_key', $store_id);
            $nepalste_secret_key = \App\Models\Utility::GetValueByName('nepalste_secret_key', $store_id);
            $nepalste_image = \App\Models\Utility::GetValueByName('nepalste_image', $store_id);

            $Setting_array['status'] = $is_nepalste_enabled;
            $Setting_array['name'] = 'Nepalste';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $nepalste_image;
            $Setting_array['nepalste_secret_key'] = $nepalste_secret_key;
            $Setting_array['nepalste_public_key'] = $nepalste_public_key;
            $Setting_array['nepalste_image'] = $nepalste_image;
        }

        //AuthorizeNet
        if ($payment == 'AuthorizeNet') {
            $is_authorizenet_enabled = \App\Models\Utility::GetValueByName('is_authorizenet_enabled', $store_id);
            $authorizenet_unfo = \App\Models\Utility::GetValueByName('authorizenet_unfo', $store_id);
            $authorizenet_login_id = \App\Models\Utility::GetValueByName('authorizenet_login_id', $store_id);
            $authorizenet_transaction_key = \App\Models\Utility::GetValueByName('authorizenet_transaction_key', $store_id);
            $authorizenet_mode = \App\Models\Utility::GetValueByName('authorizenet_mode', $store_id);
            $authorizenet_image = \App\Models\Utility::GetValueByName('authorizenet_image', $store_id);

            $Setting_array['status'] = $is_authorizenet_enabled;
            $Setting_array['name'] = 'AuthorizeNet';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $authorizenet_image;
            $Setting_array['authorizenet_transaction_key'] = $authorizenet_transaction_key;
            $Setting_array['authorizenet_login_id'] = $authorizenet_login_id;
            $Setting_array['authorizenet_mode'] = $authorizenet_mode;
            $Setting_array['authorizenet_image'] = $authorizenet_image;
        }

        //PayHere
        if ($payment == 'PayHere') {
            $is_payhere_enabled = \App\Models\Utility::GetValueByName('is_payhere_enabled', $store_id);
            $payhere_unfo = \App\Models\Utility::GetValueByName('payhere_unfo', $store_id);
            $payhere_merchant_id = \App\Models\Utility::GetValueByName('payhere_merchant_id', $store_id);
            $payhere_merchant_secret = \App\Models\Utility::GetValueByName('payhere_merchant_secret', $store_id);
            $payhere_mode = \App\Models\Utility::GetValueByName('payhere_mode', $store_id);
            $payhere_app_secret = \App\Models\Utility::GetValueByName('payhere_app_secret', $store_id);
            $payhere_app_id = \App\Models\Utility::GetValueByName('payhere_app_id', $store_id);
            $payhere_image = \App\Models\Utility::GetValueByName('payhere_image', $store_id);

            $Setting_array['status'] = \App\Payments\RetiredGateways::status('payhere', $is_payhere_enabled);
            $Setting_array['name'] = 'PayHere';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $payhere_image;
            $Setting_array['payhere_merchant_secret'] = $payhere_merchant_secret;
            $Setting_array['payhere_merchant_id'] = $payhere_merchant_id;
            $Setting_array['payhere_mode'] = $payhere_mode;
            $Setting_array['payhere_app_secret'] = $payhere_app_secret;
            $Setting_array['payhere_app_id'] = $payhere_app_id;
            $Setting_array['payhere_image'] = $payhere_image;
        }

        //Khalti
        if ($payment == 'khalti') {
            $is_khalti_enabled = \App\Models\Utility::GetValueByName('is_khalti_enabled', $store_id);
            $khalti_unfo = \App\Models\Utility::GetValueByName('khalti_unfo', $store_id);
            $khalti_public_key = \App\Models\Utility::GetValueByName('khalti_public_key', $store_id);
            $khalti_secret_key = \App\Models\Utility::GetValueByName('khalti_secret_key', $store_id);
            $khalti_image = \App\Models\Utility::GetValueByName('khalti_image', $store_id);

            $Setting_array['status'] = $is_khalti_enabled;
            $Setting_array['name'] = 'Khalti';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $khalti_image;
            $Setting_array['khalti_secret_key'] = $khalti_secret_key;
            $Setting_array['khalti_public_key'] = $khalti_public_key;
            $Setting_array['khalti_image'] = $khalti_image;
        }

        //Tap
        if ($payment == 'Tap') {
            $is_tap_enabled = \App\Models\Utility::GetValueByName('is_tap_enabled', $store_id);
            $tap_unfo = \App\Models\Utility::GetValueByName('tap_unfo', $store_id);
            $tap_secret_key = \App\Models\Utility::GetValueByName('tap_secret_key', $store_id);
            $tap_image = \App\Models\Utility::GetValueByName('tap_image', $store_id);

            $Setting_array['status'] = $is_tap_enabled;
            $Setting_array['name'] = 'Tap';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $tap_image;
            $Setting_array['tap_secret_key'] = $tap_secret_key;
            $Setting_array['tap_image'] = $tap_image;
        }

        //PhonePe
        if ($payment == 'PhonePe') {
            $is_phonepe_enabled = \App\Models\Utility::GetValueByName('is_phonepe_enabled', $store_id);
            $phonepe_unfo = \App\Models\Utility::GetValueByName('phonepe_unfo', $store_id);
            $phonepe_mode = \App\Models\Utility::GetValueByName('phonepe_mode', $store_id);
            $phonepe_image = \App\Models\Utility::GetValueByName('phonepe_image', $store_id);
            $phonepe_client_id = \App\Models\Utility::GetValueByName('phonepe_client_id', $store_id);
            $phonepe_client_secret = \App\Models\Utility::GetValueByName('phonepe_client_secret', $store_id);
            $phonepe_client_version = \App\Models\Utility::GetValueByName('phonepe_client_version', $store_id);

            $Setting_array['status'] = $is_phonepe_enabled;
            $Setting_array['name'] = 'PhonePe';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $phonepe_image;
            $Setting_array['phonepe_mode'] = $phonepe_mode;
            $Setting_array['phonepe_image'] = $phonepe_image;
            $Setting_array['phonepe_client_id'] = $phonepe_client_id;
            $Setting_array['phonepe_client_secret'] = $phonepe_client_secret;
            $Setting_array['phonepe_client_version'] = $phonepe_client_version;
        }

        //Paddle
        if ($payment == 'Paddle') {
            $is_paddle_enabled = \App\Models\Utility::GetValueByName('is_paddle_enabled', $store_id);
            $paddle_unfo = \App\Models\Utility::GetValueByName('paddle_unfo', $store_id);
            $paddle_mode = \App\Models\Utility::GetValueByName('paddle_mode', $store_id);
            $paddle_image = \App\Models\Utility::GetValueByName('paddle_image', $store_id);
            $paddle_vendor_id = \App\Models\Utility::GetValueByName('paddle_vendor_id', $store_id);
            $paddle_vendor_auth_code = \App\Models\Utility::GetValueByName('paddle_vendor_auth_code', $store_id);
            $paddle_public_key = \App\Models\Utility::GetValueByName('paddle_public_key', $store_id);

            $Setting_array['status'] = $is_paddle_enabled;
            $Setting_array['name'] = 'Paddle';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paddle_image;
            $Setting_array['paddle_mode'] = $paddle_mode;
            $Setting_array['paddle_image'] = $paddle_image;
            $Setting_array['paddle_vendor_id'] = $paddle_vendor_id;
            $Setting_array['paddle_vendor_auth_code'] = $paddle_vendor_auth_code;
            $Setting_array['paddle_public_key'] = $paddle_public_key;
        }

        //Paiement Pro
        if ($payment == 'Paiementpro') {
            $is_paiementpro_enabled = \App\Models\Utility::GetValueByName('is_paiementpro_enabled', $store_id);
            $paiementpro_unfo = \App\Models\Utility::GetValueByName('paiementpro_unfo', $store_id);
            $paiementpro_merchant_id = \App\Models\Utility::GetValueByName('paiementpro_merchant_id', $store_id);
            $paiementpro_image = \App\Models\Utility::GetValueByName('paiementpro_image', $store_id);

            $Setting_array['status'] = $is_paiementpro_enabled;
            $Setting_array['name'] = 'Paiement Pro';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paiementpro_image;
            $Setting_array['paiementpro_merchant_id'] = $paiementpro_merchant_id;
            $Setting_array['paiementpro_image'] = $paiementpro_image;
        }

        //FedPay
        if ($payment == 'FedPay') {
            $is_fedpay_enabled = \App\Models\Utility::GetValueByName('is_fedpay_enabled', $store_id);
            $fedpay_unfo = \App\Models\Utility::GetValueByName('fedpay_unfo', $store_id);
            $fedpay_public_key = \App\Models\Utility::GetValueByName('fedpay_public_key', $store_id);
            $fedpay_secret_key = \App\Models\Utility::GetValueByName('fedpay_secret_key', $store_id);
            $fedpay_image = \App\Models\Utility::GetValueByName('fedpay_image', $store_id);

            $Setting_array['status'] = $is_fedpay_enabled;
            $Setting_array['name'] = 'FedPay';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $fedpay_image;
            $Setting_array['fedpay_secret_key'] = $fedpay_secret_key;
            $Setting_array['fedpay_public_key'] = $fedpay_public_key;
            $Setting_array['fedpay_image'] = $fedpay_image;
        }

        //CinetPay
        if ($payment == 'CinetPay') {
            $is_cinetpay_enabled = \App\Models\Utility::GetValueByName('is_cinetpay_enabled', $store_id);
            $cinet_pay_unfo = \App\Models\Utility::GetValueByName('cinet_pay_unfo', $store_id);
            $cinet_pay_site_id = \App\Models\Utility::GetValueByName('cinet_pay_site_id', $store_id);
            $cinet_pay_image = \App\Models\Utility::GetValueByName('cinet_pay_image', $store_id);
            $cinet_pay_api_key = \App\Models\Utility::GetValueByName('cinet_pay_api_key', $store_id);
            $cinet_pay_secret_key = \App\Models\Utility::GetValueByName('cinet_pay_secret_key', $store_id);

            $Setting_array['status'] = $is_cinetpay_enabled;
            $Setting_array['name'] = 'CinetPay';
            $Setting_array['detail'] = $cinet_pay_unfo;
            $Setting_array['image'] = $cinet_pay_image;
            $Setting_array['cinet_pay_site_id'] = $cinet_pay_site_id;
            $Setting_array['cinet_pay_api_key'] = $cinet_pay_api_key;
            $Setting_array['cinet_pay_secret_key'] = $cinet_pay_secret_key;
            $Setting_array['cinet_pay_image'] = $cinet_pay_image;
        }

        // SenagePay
        if ($payment == 'SenagePay') {
            $is_Senangpay_enabled = Utility::GetValueByName('is_Senangpay_enabled');
            $senang_pay_image = Utility::GetValueByName('senang_pay_image');
            $senang_pay_unfo = Utility::GetValueByName('senang_pay_unfo');
            $Senangpay_mode = Utility::GetValueByName('Senangpay_mode');
            $senang_pay_merchant_id = Utility::GetValueByName('senang_pay_merchant_id');
            $senang_pay_secret_key = Utility::GetValueByName('senang_pay_secret_key');

            $Setting_array['status'] = !empty($is_Senangpay_enabled) ? $is_Senangpay_enabled : 'off';
            $Setting_array['name'] = 'SenagePay';
            $Setting_array['detail'] = $senang_pay_unfo;
            $Setting_array['image'] = $senang_pay_image;
            $Setting_array['Senangpay_mode'] = $Senangpay_mode;
            $Setting_array['senang_pay_merchant_id'] = $senang_pay_merchant_id;
            $Setting_array['senang_pay_secret_key'] = $senang_pay_secret_key;
        }

        //cybersource
        if ($payment == 'CyberSource') {
            $is_cybersource_enabled = Utility::GetValueByName('is_cybersource_enabled');
            $cybersource_pay_image = Utility::GetValueByName('cybersource_pay_image');
            $cybersource_pay_unfo = Utility::GetValueByName('cybersource_pay_unfo');
            $cybersource_pay_merchant_id = Utility::GetValueByName('cybersource_pay_merchant_id');
            $cybersource_pay_secret_key = Utility::GetValueByName('cybersource_pay_secret_key');
            $cybersource_pay_api_key = Utility::GetValueByName('cybersource_pay_api_key');

            $Setting_array['status'] = !empty($is_cybersource_enabled) ? $is_cybersource_enabled : 'off';
            $Setting_array['name'] = 'CyberSource';
            $Setting_array['detail'] = $cybersource_pay_unfo;
            $Setting_array['image'] = $cybersource_pay_image;
            $Setting_array['cybersource_pay_merchant_id'] = $cybersource_pay_merchant_id;
            $Setting_array['cybersource_pay_secret_key'] = $cybersource_pay_secret_key;
            $Setting_array['cybersource_pay_api_key'] = $cybersource_pay_api_key;
        }

        //ozow
        if ($payment == 'Ozow') {
            $is_ozow_enabled = Utility::GetValueByName('is_ozow_enabled');
            $ozow_pay_image = Utility::GetValueByName('ozow_pay_image');
            $ozow_pay_unfo = Utility::GetValueByName('ozow_pay_unfo');
            $ozow_mode = Utility::GetValueByName('ozow_mode');
            $ozow_pay_Site_key = Utility::GetValueByName('ozow_pay_Site_key');
            $ozow_pay_private_key = Utility::GetValueByName('ozow_pay_private_key');
            $ozow_pay_api_key = Utility::GetValueByName('ozow_pay_api_key');

            $Setting_array['status'] = !empty($is_ozow_enabled) ? $is_ozow_enabled : 'off';
            $Setting_array['name'] = 'Ozow';
            $Setting_array['detail'] = $ozow_pay_unfo;
            $Setting_array['image'] = $ozow_pay_image;
            $Setting_array['ozow_mode'] = $ozow_mode;
            $Setting_array['ozow_pay_Site_key'] = $ozow_pay_Site_key;
            $Setting_array['ozow_pay_private_key'] = $ozow_pay_private_key;
            $Setting_array['ozow_pay_api_key'] = $ozow_pay_api_key;
        }

        //MyFatoorah
        if ($payment == 'MyFatoorah') {
            $is_myfatoorah_enabled = Utility::GetValueByName('is_myfatoorah_enabled', $store_id);
            $myfatoorah_pay_image = Utility::GetValueByName('myfatoorah_pay_image', $store_id);
            $myfatoorah_pay_unfo = Utility::GetValueByName('myfatoorah_pay_unfo', $store_id);
            $myfatoorah_mode = Utility::GetValueByName('myfatoorah_mode', $store_id);
            $myfatoorah_pay_country_iso = Utility::GetValueByName('myfatoorah_pay_country_iso', $store_id);
            $myfatoorah_pay_api_key = Utility::GetValueByName('myfatoorah_pay_api_key', $store_id);

            $Setting_array['status'] = !empty($is_myfatoorah_enabled) ? $is_myfatoorah_enabled : 'off';
            $Setting_array['name'] = 'MyFatoorah';
            $Setting_array['detail'] = $myfatoorah_pay_unfo;
            $Setting_array['image'] = $myfatoorah_pay_image;
            $Setting_array['myfatoorah_mode'] = $myfatoorah_mode;
            $Setting_array['myfatoorah_pay_country_iso'] = $myfatoorah_pay_country_iso;
            $Setting_array['myfatoorah_pay_api_key'] = $myfatoorah_pay_api_key;
        }

        // easebuzz
        if ($payment == 'easebuzz') {
            $is_easebuzz_enabled = Utility::GetValueByName('is_easebuzz_enabled');
            $easebuzz_image = Utility::GetValueByName('easebuzz_image');
            $easebuzz_unfo = Utility::GetValueByName('easebuzz_unfo');
            $easebuzz_enviroment_name = Utility::GetValueByName('easebuzz_enviroment_name');
            $easebuzz_merchant_key = Utility::GetValueByName('easebuzz_merchant_key');
            $easebuzz_salt_key = Utility::GetValueByName('easebuzz_salt_key');

            $Setting_array['status'] = !empty($is_easebuzz_enabled) ? $is_easebuzz_enabled : 'off';
            $Setting_array['name'] = 'Easebuzz';
            $Setting_array['detail'] = $easebuzz_unfo;
            $Setting_array['image'] = $easebuzz_image;
            $Setting_array['easebuzz_enviroment_name'] = $easebuzz_enviroment_name;
            $Setting_array['easebuzz_merchant_key'] = $easebuzz_merchant_key;
            $Setting_array['easebuzz_salt_key'] = $easebuzz_salt_key;
        }

        //NMI
        if ($payment == 'NMI') {

            $is_nmi_enabled = Utility::GetValueByName('is_nmi_enabled');
            $nmi_image = Utility::GetValueByName('nmi_image');
            $nmi_unfo = Utility::GetValueByName('nmi_unfo');
            $nmi_api_private_key = Utility::GetValueByName('nmi_api_private_key');

            $Setting_array['status'] = !empty($is_nmi_enabled) ? $is_nmi_enabled : 'off';
            $Setting_array['name'] = 'NMI';
            $Setting_array['detail'] = $nmi_unfo;
            $Setting_array['image'] = $nmi_image;
            $Setting_array['nmi_api_private_key'] = $nmi_api_private_key;
        }

        //PayU
        if ($payment == 'PayU') {
            $is_payu_enabled = \App\Models\Utility::GetValueByName('is_payu_enabled', $store_id);
            $payu_unfo = \App\Models\Utility::GetValueByName('payu_unfo', $store_id);
            $payu_merchant_key = \App\Models\Utility::GetValueByName('payu_merchant_key', $store_id);
            $payu_salt_key = \App\Models\Utility::GetValueByName('payu_salt_key', $store_id);
            $payu_image = \App\Models\Utility::GetValueByName('payu_image', $store_id);
            $payu_mode = \App\Models\Utility::GetValueByName('payu_mode', $store_id);

            $Setting_array['status'] = $is_payu_enabled;
            $Setting_array['name'] = 'Payu';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $payu_image;
            $Setting_array['payu_mode'] = $payu_mode;
            $Setting_array['payu_salt_key'] = $payu_salt_key;
            $Setting_array['payu_merchant_key'] = $payu_merchant_key;
            $Setting_array['payu_image'] = $payu_image;
        }

        // Sofort
        if ($payment == 'sofort') {
            $is_sofort_enabled = \App\Models\Utility::GetValueByName('is_sofort_enabled', $store_id);
            $sofort_publishable_key = \App\Models\Utility::GetValueByName('sofort_publishable_key', $store_id);
            $sofort_secret_key = \App\Models\Utility::GetValueByName('sofort_secret_key', $store_id);
            $sofort_image = \App\Models\Utility::GetValueByName('sofort_image', $store_id);

            $Setting_array['status'] = $is_sofort_enabled;
            $Setting_array['name'] = 'Sofort';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $sofort_image;
            $Setting_array['sofort_publishable_key'] = $sofort_publishable_key;
            $Setting_array['sofort_secret_key_key'] = $sofort_secret_key;
        }

        // ESewa
        if ($payment == 'esewa') {
            $is_esewa_enabled = \App\Models\Utility::GetValueByName('is_esewa_enabled', $store_id);
            $esewa_merchant_key = \App\Models\Utility::GetValueByName('esewa_merchant_key', $store_id);
            $esewa_mode = \App\Models\Utility::GetValueByName('esewa_mode', $store_id);
            $esewa_image = \App\Models\Utility::GetValueByName('esewa_image', $store_id);

            $Setting_array['status'] = $is_esewa_enabled;
            $Setting_array['name'] = 'ESewa';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $esewa_image;
            $Setting_array['esewa_merchant_key'] = $esewa_merchant_key;
            $Setting_array['esewa_mode'] = $esewa_mode;
        }

        //Paynow
        if ($payment == 'Paynow') {
            $is_paynow_enabled = Utility::GetValueByName('is_paynow_enabled', $store_id);
            $paynow_pay_image = Utility::GetValueByName('paynow_pay_image', $store_id);
            $paynow_pay_unfo = Utility::GetValueByName('paynow_pay_unfo', $store_id);
            $paynow_mode = Utility::GetValueByName('paynow_mode', $store_id);
            $paynow_pay_integration_id = Utility::GetValueByName('paynow_pay_integration_id', $store_id);
            $paynow_pay_integration_key = Utility::GetValueByName('paynow_pay_integration_key', $store_id);
            $paynow_pay_merchant_email = Utility::GetValueByName('paynow_pay_merchant_email', $store_id);

            $Setting_array['status'] = !empty($is_paynow_enabled) ? $is_paynow_enabled : 'off';
            $Setting_array['name'] = 'Paynow';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $paynow_pay_image;
            $Setting_array['paynow_mode'] = $paynow_mode;
            $Setting_array['paynow_pay_integration_id'] = $paynow_pay_integration_id;
            $Setting_array['paynow_pay_integration_key'] = $paynow_pay_integration_key;
            $Setting_array['paynow_pay_merchant_email'] = $paynow_pay_merchant_email;
        }

        //DPO
        if ($payment == 'DPO') {
            $is_dpopay_enabled = Utility::GetValueByName('is_dpopay_enabled', $store_id);
            $dpo_pay_image = Utility::GetValueByName('dpo_pay_image', $store_id);
            $dpo_pay_unfo = Utility::GetValueByName('dpo_pay_unfo', $store_id);
            $dpo_pay_Company_Token = Utility::GetValueByName('dpo_pay_Company_Token', $store_id);
            $dpo_pay_Service_Type = Utility::GetValueByName('dpo_pay_Service_Type', $store_id);

            $Setting_array['status'] = ! empty($is_dpopay_enabled) ? $is_dpopay_enabled : 'off';
            $Setting_array['name'] = 'DPO';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $dpo_pay_image;
            $Setting_array['dpo_pay_Company_Token'] = $dpo_pay_Company_Token;
            $Setting_array['dpo_pay_Service_Type'] = $dpo_pay_Service_Type;
        }


        //Braintree
        if ($payment == 'Braintree') {
            $is_braintree_enabled = Utility::GetValueByName('is_braintree_enabled', $store_id);
            $braintree_pay_image = Utility::GetValueByName('braintree_pay_image', $store_id);
            $braintree_pay_unfo = Utility::GetValueByName('braintree_pay_unfo', $store_id);
            $braintree_mode = Utility::GetValueByName('braintree_mode', $store_id);
            $braintree_pay_merchant_id = Utility::GetValueByName('braintree_pay_merchant_id', $store_id);
            $braintree_pay_public_key = Utility::GetValueByName('braintree_pay_public_key', $store_id);
            $braintree_pay_private_key = Utility::GetValueByName('braintree_pay_private_key', $store_id);

            $Setting_array['status'] = !empty($is_braintree_enabled) ? $is_braintree_enabled : 'off';
            $Setting_array['name'] = 'Braintree';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $braintree_pay_image;
            $Setting_array['braintree_mode'] = $braintree_mode;
            $Setting_array['braintree_pay_merchant_id'] = $braintree_pay_merchant_id;
            $Setting_array['braintree_pay_public_key'] = $braintree_pay_public_key;
            $Setting_array['braintree_pay_private_key'] = $braintree_pay_private_key;
        }


        //PowerTranz
        if ($payment == 'PowerTranz') {
            $is_powertranz_enabled = Utility::GetValueByName('is_powertranz_enabled', $store_id);
            $powertranz_pay_image = Utility::GetValueByName('powertranz_pay_image', $store_id);
            $powertranz_pay_unfo = Utility::GetValueByName('powertranz_pay_unfo', $store_id);
            $powertranz_mode = Utility::GetValueByName('powertranz_mode', $store_id);
            $powertranz_pay_production_url = Utility::GetValueByName('powertranz_pay_production_url', $store_id);
            $powertranz_pay_merchant_id = Utility::GetValueByName('powertranz_pay_merchant_id', $store_id);
            $powertranz_pay_processing_password = Utility::GetValueByName('powertranz_pay_processing_password', $store_id);

            $Setting_array['status'] = !empty($is_powertranz_enabled) ? $is_powertranz_enabled : 'off';
            $Setting_array['name'] = 'PowerTranz';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $powertranz_pay_image;
            $Setting_array['powertranz_mode'] = $powertranz_mode;
            $Setting_array['powertranz_pay_production_url'] = $powertranz_pay_production_url;
            $Setting_array['powertranz_pay_merchant_id'] = $powertranz_pay_merchant_id;
            $Setting_array['powertranz_pay_processing_password'] = $powertranz_pay_processing_password;
        }

        //SSLCommerz
        if ($payment == 'SSLCommerz') {
            $is_sslcommerz_enabled = Utility::GetValueByName('is_sslcommerz_enabled', $store_id);
            $sslcommerz_pay_image = Utility::GetValueByName('sslcommerz_pay_image', $store_id);
            $sslcommerz_pay_unfo = Utility::GetValueByName('sslcommerz_pay_unfo', $store_id);
            $sslcommerz_mode = Utility::GetValueByName('sslcommerz_mode', $store_id);
            $sslcommerz_pay_store_id = Utility::GetValueByName('sslcommerz_pay_store_id', $store_id);
            $sslcommerz_pay_secret_key = Utility::GetValueByName('sslcommerz_pay_secret_key', $store_id);

            $Setting_array['status'] = !empty($is_sslcommerz_enabled) ? $is_sslcommerz_enabled : 'off';
            $Setting_array['name'] = 'SSLCommerz';
            $Setting_array['detail'] = '';
            $Setting_array['image'] = $sslcommerz_pay_image;
            $Setting_array['sslcommerz_mode'] = $sslcommerz_mode;
            $Setting_array['sslcommerz_pay_store_id'] = $sslcommerz_pay_store_id;
            $Setting_array['sslcommerz_pay_secret_key'] = $sslcommerz_pay_secret_key;
        }

        return $Setting_array;
    }

    /**
     * The webhook configured for one store and one module, or `false`.
     *
     * S39-6 / #62 — THIS ANSWERS `false` WHILE THE CURRENT REQUEST IS UNDER SUPPRESSION, AND THAT
     * IS A TENANCY CONTROL RATHER THAN A CONFIGURATION ANSWER.
     *
     * A vendored handler asks this function *"is a webhook configured"* before it builds a payload
     * at all, and `false` makes it skip its own block — which is the only host-side lever on a sink
     * that lives in `packages/workdo/` and must not be edited. `ModuleOrderMutationGuard::
     * withholdForeignHostOrderWebhook()` arms the flag when the payload the handler is about to
     * build would describe an order outside the caller's store; `App\Support\Webhooks\
     * ForeignOrderWebhookSuppression` holds the reasoning and the measurement.
     *
     * The check is FIRST, before the row is read, so no `webhooks` row is consulted for a request
     * whose egress is already withheld. It is scoped to the request that armed it and is `false`
     * everywhere else — in a queue job, in a console command, and in the other eight call sites of
     * this function — so a merchant's New Order, New User and New Product webhooks are untouched.
     */
    public static function webhook($module, $store_id)
    {
        if (\App\Support\Webhooks\ForeignOrderWebhookSuppression::isArmed()) {
            return false;
        }

        $webhook = Webhook::where('module', $module)->where('store_id', '=', $store_id)->first();
        if (!empty($webhook)) {
            $url = $webhook->url;
            $method = $webhook->method;
            $reference_url  = "https://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";

            $data['method'] = $method;
            $data['reference_url'] = $reference_url;
            $data['url'] = $url;

            return $data;
        }
        return false;
    }

    public static function WebhookCall($url = null, $parameter = null, $method = '')
    {
        if (!empty($url) && !empty($parameter)) {
            try {
                // P1-SEC-33: the URL and method come from the merchant's `webhooks` row. SafeWebhook judges the address like the image
                // importers' fetch (http/https only, no private/loopback/metadata address), pins it, allows GET/POST only and bounds the time.
                $curlResponse = \App\Services\SafeWebhook::send((string) $url, $parameter, (string) $method);
                if ($curlResponse === null) {
                    return false;               // refused: nothing was sent
                }
                return empty($curlResponse);
            } catch (\Throwable $th) {
                return false;
            }
        } else {
            return false;
        }
    }

    /**
     * Fire the New Order webhook for the store the ORDER belongs to.
     *
     * P1-ORD-01, found while building a test for place_order's totals: every assertion about the
     * stored total was unreachable because the request never returned 200.
     *
     * THIS METHOD WAS A GUARANTEED FATAL ON THE ONE PATH THAT STILL CALLS IT. The first act was
     * `Store::find(getCurrentStore())->id` with no null check, and `getCurrentStore()` resolves
     * through `auth()->user()` -- the **web** guard (app/Helper/helper.php:398). On a storefront
     * API request the shopper is authenticated by a Sanctum token that `custom.auth` logs into the
     * **customers** guard, so `auth()->user()` is null, `getCurrentStore()` falls off the end
     * returning null, and `Store::find(null)` is null. Reading `->id` on it threw
     * "Attempt to read property \"id\" on null". There is no storefront request on which
     * `getCurrentStore()` CAN resolve, so this was not an edge case.
     *
     * AND THE ORDER IS ALREADY WRITTEN WHEN IT FIRES (ApiController::place_order()), which is
     * what made it worse than a 500: the row exists, the caller is told the request failed, and a
     * client that retries on error places the order twice -- for COD, two deliveries. Measured.
     *
     * THE EVIDENCE THAT THIS WAS KNOWN: `grep -rn paymentWebhook app/` finds TEN call sites and
     * NINE are commented out -- PaymentService, PaymentController x2, AuthorizeNet, PayU, NMI,
     * Khalti, Easebuzz, PaiementPro, CinetPay. Only place_order's is live. The crash was worked
     * around by disabling the callers, and this one was missed.
     *
     * THE STORE NOW COMES FROM THE ORDER, which is the right answer independently of the crash: it
     * is the order's own store whose webhook should fire, and an ambient merchant session is not
     * what decides that -- the same "derive the target from the subject, not from context"
     * rule the tenancy work applies everywhere else. `getCurrentStore()` is kept only as a
     * fallback for a caller whose order carries no `store_id`, and when neither resolves the
     * method returns without calling anything, because there is no webhook to look up.
     */
    public static function paymentWebhook($order)
    {
        $module = 'New Order';

        $storeId = is_object($order) ? ($order->store_id ?? null) : null;

        if (empty($storeId)) {
            $storeId = getCurrentStore();
        }

        if (empty($storeId)) {
            \Log::warning('New Order webhook skipped: no store could be resolved for the order', [
                'order_id' => is_object($order) ? ($order->id ?? null) : null,
            ]);

            return;
        }

        $store = Store::find($storeId);

        if (empty($store)) {
            \Log::warning('New Order webhook skipped: the resolved store does not exist', [
                'order_id' => is_object($order) ? ($order->id ?? null) : null,
                'store_id' => $storeId,
            ]);

            return;
        }

        $webhook =  Utility::webhook($module, $store->id);
        if ($webhook) {
            $parameter = json_encode($order);

            // 1 parameter is  URL , 2 parameter is data , 3 parameter is method
            $status = Utility::WebhookCall($webhook['url'], $parameter, $webhook['method']);
            if ($status != true) {
                $msg  = 'Webhook call failed.';
            }
        }
    }

    //woocommerce
    public static function upload_woo_file($request, $name, $path)
    {
        try {
            $settings = Utility::Setting();

            if (!empty($settings['storage_setting'])) {
                if ($settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.endpoint' => 'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com'
                        ]
                    );

                    $max_size = !empty($settings['wasabi_max_upload_size']) ? $settings['wasabi_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['wasabi_storage_validation']) ? $settings['wasabi_storage_validation'] : '';
                } else if ($settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $settings['s3_key'],
                            'filesystems.disks.s3.secret' => $settings['s3_secret'],
                            'filesystems.disks.s3.region' => $settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $settings['s3_bucket'],
                            'filesystems.disks.s3.use_path_style_endpoint' => false,
                        ]
                    );
                    $max_size = !empty($settings['s3_max_upload_size']) ? $settings['s3_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['s3_storage_validation']) ? $settings['s3_storage_validation'] : '';
                } else {
                    $max_size = !empty($settings['local_storage_max_upload_size']) ? $settings['local_storage_max_upload_size'] : '2048';

                    $mimes =  !empty($settings['local_storage_validation']) ? $settings['local_storage_validation'] : '';
                }


                // P1-SEC-06: the address comes from a remote payload the caller controls; nothing is written unless it passes
                // App\Services\SafeRemoteFetch (http/https only, no private or metadata address, pinned, redirects re-checked, size-capped).
                $file = \App\Services\SafeRemoteFetch::contents($request);
                // and what is stored is an image under a name built here, never the name or extension the remote chose (ImportedImage)
                $name = \App\Services\ImportedImage::storedName($file, (string) $name);
                if ($name === null) {
                    // empty keys, not absent ones: every caller reads $result['url'] / ['full_url'] next, and an absent key is a 500 mid-import
                    return ['flag' => 0, 'msg' => __('The remote file is not a supported image.'), 'url' => '', 'image_path' => '', 'full_url' => ''];
                }
                if ($settings['storage_setting'] == 'local') {
                    $path = Str::finish($path, '/');
                    $save = Storage::disk('theme')->put($path . '/' . $name, $file);
                } else {
                    $save = Storage::disk($settings['storage_setting'])->put($path . '/' . $name, $file);
                }
                $image_url = '';
                if ($settings['storage_setting'] == 'wasabi') {
                    $url = $path . $name;
                    $image_url = \Storage::disk('wasabi')->url($url);
                } elseif ($settings['storage_setting'] == 's3') {
                    $url = $path . $name;
                    $image_url = \Storage::disk('s3')->url($url);
                } else {

                    $url = $path . $name;
                    $image_url = url($path  . $name);
                }

                $res = [
                    'flag' => 1,
                    'msg'  => 'success',
                    'url'  => $url,
                    'image_path'  => $url,
                    'full_url'    => $image_url
                ];
                return $res;
            } else {
                $res = [
                    'flag' => 0,
                    'msg' => 'not set configurations',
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

    public static function replaceVariables($content, $obj, $store, $order, $user_id = 0)
    {

        $arrVariable = [
            '{app_name}',
            '{order_id}',
            '{order_status}',
            '{app_url}',
            '{order_url}',
            '{owner_name}',
            '{order_date}',
            '{cart_table}',
            '{wishlist_table}',
        ];
        $arrValue = [
            'app_name' => '-',
            'order_id' => '-',
            'order_status' => '-',
            'app_url' => '-',
            'order_url' => '-',
            'owner_name' => '-',
            'order_date' => '-',
            'cart_table' => '-',
            'wishlist_table' => '-',


        ];

        foreach ($obj as $key => $val) {
            $arrValue[$key] = $val;
        }

        $enable_storelink = Utility::GetValueByName('enable_storelink', $store->id);
        $enable_domain = Utility::GetValueByName('enable_domain', $store->id);
        $enable_subdomain = Utility::GetValueByName('enable_subdomain', $store->id);
        $domains = Utility::GetValueByName('domains', $store->id);
        $subdomain = Utility::GetValueByName('subdomain', $store->id);

        if ($enable_domain == 'on') {
            $theme_url = 'https://' . $domains;
        } elseif ($enable_subdomain == 'on') {
            $theme_url = 'https://' . $subdomain;
        } elseif ($enable_storelink) {
            $theme_url = env('APP_URL');
        } else {
            $theme_url = env('APP_URL');
        }

        $arrValue['app_name'] = $store->name;
        $arrValue['app_url'] = '<a href="' . $theme_url . '" target="_blank">' . $theme_url . '</a>';
        $arrValue['order_url'] = '<a href="' . $theme_url . '/' . $store->slug . '/order/' . $order . '" target="_blank">' . $theme_url . '/' . $store->slug . '/order/' . $order . '</a>';

        $ownername = User::where('id', $store->created_by)->first();
        $id = Crypt::decrypt($order);
        $order = Order::where('id', $id)->first();

        if (module_is_active('AuctionProduct')) {
            $order = AuctionProductOrder::where('id', $id)->first();
        }
        $arrValue['owner_name'] = $ownername->name;
        if (isset($obj['order_id']) && empty($order)) {
            $order = Order::where('product_order_id', $obj['order_id'])->first();
        }
        $arrValue['order_id'] = isset($order->product_order_id) ? $order->product_order_id : 0;
        $arrValue['order_status'] = isset($order->delivered_status_string) ? $order->delivered_status_string : '-';
        $arrValue['order_date'] = isset($order->order_date) ? self::dateFormat($order->order_date) : 0;

        /*
         * `CUST-005` — THE ORDER MAIL'S PRODUCT TABLE, AND THE DEAD READ THAT STOOD ABOVE IT.
         *
         * REMOVED: `$cart = Cart::where('customer_id', $user_id)->get();`. The variable was read
         * by nothing — the loop below iterates `$carts`, which comes from `orders.product_json` or
         * from `$obj` — and `$user_id` is 0 on every live path (`replaceVariables()` has one
         * caller and it passes four arguments), so the statement fetched nothing and handed it to
         * nobody. It was also a second unscoped read of a model that IS in `scoped_models` but
         * resolves no tenant in a mail context (`null_tenant => 'open'`), which is the worst kind
         * of reassuring: a reader sees a scoped model and assumes a predicate.
         *
         * Removing a statement is itself a census edit — `CLAUDE.md` records a removal from THIS
         * file reddening three inventories — so this was checked first: nothing in `tests/` keys on
         * this line or on `cart_table`, and `EloquentScopeBypassInventoryTest`'s entries for
         * `Utility.php` are method-keyed and name `city_insert()`, `state_insert()` and
         * `country_insert()`, none of which is touched here.
         */
        if (!is_array($obj) ||(isset($order->product_json) && !empty($order->product_json))) {
            if (!empty($order)) {
                $carts = json_decode($order->product_json);
            } else {
                $carts = $obj;
            }
            $listItems = '    <table style="width:100%"><thead>';
            $listItems .= '    <tr>';
            $listItems .= '    <th style="">'.__("Image").'</th>';
            $listItems .= '    <th>'.__("Name").' </th>';
            $listItems .= '    <th>'.__("Quantity").'</th>';
            $listItems .= '    <th>'.__("Price").'</th>';
            $listItems .= '    </tr></thead><tbody>';

            /*
             * THE PAYLOAD IS THE RECORD; THE PRODUCT ROW IS ONLY A PICTURE.
             *
             * `orders.product_json` is written by three writers (`OrderController`,
             * `Api\DashboardController`, `OrderReplacement`) and every row carries `name`,
             * `quantity`, `price`, `final_price` and `image`. That is the HISTORICAL record of what
             * was bought, which is what a receipt should state — and it is also why the tenancy
             * question on the product read below has a better answer than a predicate alone: the
             * line does not need the product to be nameable.
             *
             * FOUR DEFECTS MEASURED HERE, ALL ON A LIVE PATH. This block runs whenever
             * `$order->product_json` is set, i.e. on every `Order Created` mail.
             *
             * 1. `Product::where('id', $item->product_id)->first()` carried NO store predicate.
             *    `Product` registers `StoreScope` and is NOT in `config/tenancy.php`'s
             *    `scoped_models`, so the scope adds no predicate for any principal — a product id
             *    that is another store's resolved to that store's product, and a deleted one
             *    resolved to null and was dereferenced on the next two lines.
             *
             * 2. **THE QUANTITY COLUMN WAS EMPTY IN EVERY ORDER MAIL.** The loop read `$item->qty`
             *    and every writer stores `quantity`. On PHP 8.3 that is a warning evaluating to
             *    `''`, so the column rendered blank rather than failing — a transactional email
             *    with a Quantity heading and no quantities, invisible to any status assertion.
             *
             * 3. **THE PRICE FALLBACK WAS DEAD, BY OPERATOR PRECEDENCE.** `'<td>' .
             *    $item->final_price ?? $item->price . '</td>'` parses as
             *    `('<td>' . $item->final_price) ?? ($item->price . '</td>')`, and the left side is
             *    a string — never null — so `?? $item->price` could never run. A row carrying only
             *    `price` printed an empty cell. Parenthesised now, which is the whole fix.
             *
             * 4. The markup emitted a stray `</td>` before `</tr>`.
             *
             * WHAT THIS DELIBERATELY DOES NOT DO: drop a line it cannot name. A receipt that
             * silently loses a row is worse than one naming a product the merchant has deleted, so
             * the payload's own `name` is preferred, the product is the fallback, and only a row
             * with neither — which renders blank today — is skipped.
             */
            foreach ($carts as $item) {
                if (!is_object($item) || !isset($item->product_id)) {
                    continue;
                }

                $product = Product::where('id', $item->product_id)
                    ->where('store_id', $store->id)
                    ->first();

                $lineName = isset($item->name) ? trim((string) $item->name) : '';

                if ($lineName === '') {
                    $lineName = trim((string) ($product->name ?? ''));
                }

                if ($lineName === '') {
                    continue;
                }

                $lineQuantity = $item->quantity ?? $item->qty ?? '';
                $linePrice = $item->final_price ?? $item->price ?? '';
                $lineImage = $product
                    ? get_file($product->cover_image_path)
                    : (isset($item->image) ? $item->image : '');

                $listItems .= '<tr>';
                $listItems .= '<td>' . (empty($lineImage) ? '' : '<img src="' . $lineImage . '" height="60" width="80">') . '</td>';
                $listItems .= '<td>' . $lineName . '</td>';
                $listItems .= '<td>' . $lineQuantity . '</td>';
                $listItems .= '<td>' . $linePrice . '</td>';
                $listItems .= '</tr>';
            }
            $listItems .= '</tbody></table>';

            $arrValue['cart_table'] = $listItems;
        }

        /*
         * `CUST-005` — THE ABANDONED-FAVOURITES SECTION, WHICH READ EVERY STORE'S FAVOURITES.
         *
         * `->where('store_id', $store->id)`. `Wishlist` is in NO `scoped_models` entry and
         * registers NO global scope (`tests/Unit/Tenancy/ClaudeMdScopedModelClaimTest` measures
         * both halves), so there was nothing to lean on: `where('customer_id', $user_id)` was the
         * whole predicate. `$store` is this method's own argument, passed by
         * `Utility::sendEmailTemplate()` from the caller's resolved store — not request input.
         *
         * THREE THINGS MEASURED HERE, AND THE FIRST CHANGES WHAT THE OTHER TWO MEAN.
         *
         * 1. `replaceVariables()` HAS EXACTLY ONE CALLER and it passes FOUR arguments, so
         *    `$user_id` is **0** on every live path. `Wishlist::where('customer_id', 0)` matches no
         *    row, `isEmpty()` is therefore always true, and this whole block has never executed in
         *    production: `{wishlist_table}` is replaced by the `'-'` default. So the tenancy hole
         *    is LATENT, not live — it opens the moment anybody passes a real customer id, which is
         *    the obvious next change to this mailer. Fixed now, while nothing depends on it.
         *
         * 2. THE GATE AND THE BODY DISAGREED. The gate counted `$Wishlist`; the loop iterated
         *    `$obj`, the cart or order payload. With a real `$user_id` this section would have
         *    printed the shopper's BASKET under a "favourites" heading — and `$obj`'s elements are
         *    not wishlist rows, so `$item->product_id` is whatever that payload happens to carry.
         *    The loop now reads the rows the gate counted, which is what the gate claims.
         *
         * 3. A DELETED PRODUCT WAS A FATAL ERROR IN A MAILER. `Product::where('id', …)->first()`
         *    answers null for a favourite whose product the merchant has since removed, and the
         *    next line dereferenced it. Skipped instead, and the product read carries the store
         *    predicate too — `Product` is the other model that registers `StoreScope` and is NOT
         *    allowlisted, so it adds no predicate for any principal; with the row-level predicate
         *    above it this is belt and braces, and it makes a cross-store row a SKIPPED row rather
         *    than another store's product name in a customer's email.
         *
         * THE TWO READS THIS PARAGRAPH USED TO DEFER ARE CLOSED, AND THE PARAGRAPH ITSELF WAS THE
         * STALE THING. It said *"the cart reads two blocks above are deliberately untouched"* and
         * named both, and the very commit it was written in took them: the dead
         * `Cart::where('customer_id', $user_id)` was removed (the `CUST-005` note at the head of
         * this block records it) and the cart loop's `Product::where('id', …)` now carries
         * `where('store_id', $store->id)` like the one below. Corrected on 2026-12-06 rather than
         * deleted, because a comment claiming a live defect is still open is worse than no
         * comment: a reader goes looking for it, does not find it, and concludes the note is about
         * something else they have not understood. This is `CLAUDE.md`'s stale-citation hazard in
         * prose rather than in a line number, and nothing asserts prose.
         */
        $Wishlist = Wishlist::where('customer_id', $user_id)
            ->where('store_id', $store->id)
            ->get();
        if (!$Wishlist->isEmpty()) {
            // Abandon  Wishlist
            $wishItems = '    <table style="width:50%">';
            $wishItems .= '    <tr>';
            $wishItems .= '    <th style="">Image</th>';
            $wishItems .= '    <th>Name </th>';
            $wishItems .= '    </tr>';

            foreach ($Wishlist as $item) {
                $product = Product::where('id', $item->product_id)
                    ->where('store_id', $store->id)
                    ->first();

                if (empty($product)) {
                    continue;
                }

                $wishItems .= '<tr>';

                $wishItems .= '<td>' . '<img src="' . get_file($product->cover_image_path) . '" height="60" width="80" ">' . '</td>';
                $wishItems .= '<td>' . $product->name . '</td>';
                $wishItems .= '</tr>';
            }
            $wishItems .= '</table>';

            $arrValue['wishlist_table'] = $wishItems;
        }
        return str_replace($arrVariable, array_values($arrValue), $content);
    }

    // Common Function That used to send mail with check all cases
    public static function sendEmailTemplate($emailTemplate, $mailTo, $obj, $owner, $store, $order)
    {
        // find template is exist or not in our record
        $template = EmailTemplate::where('name', 'LIKE', $emailTemplate)->first();

        if (isset($template) && !empty($template)) {

            // check template is active or not by company
            $is_actives = UserEmailTemplate::where('template_id', '=', $template->id)->where('user_id', $owner->id)->first();

            $setting = getAdminAllSetting($owner->id);

            if ($is_actives->is_active == 1) {

                // get email content language base
                $content = EmailTemplateLang::where('parent_id', '=', $template->id)->where('language', 'LIKE', $owner->language)->first();

                $content->from = $template->from;
                // Set application locale to owner's language
                \App::setLocale($owner->language);
                if (!empty($content->content) && $order != null) {
                    $content->content = self::replaceVariables($content->content, $obj, $store, $order);
                    // send email
                    try {
                        config(
                            [
                                'mail.driver' => $setting['MAIL_DRIVER'],
                                'mail.host' => $setting['MAIL_HOST'],
                                'mail.port' => $setting['MAIL_PORT'],
                                'mail.encryption' => $setting['MAIL_ENCRYPTION'],
                                'mail.username' => $setting['MAIL_USERNAME'],
                                'mail.password' => $setting['MAIL_PASSWORD'],
                                'mail.from.address' => $setting['MAIL_FROM_ADDRESS'],
                                'mail.from.name' => $setting['MAIL_FROM_NAME'],
                            ]
                        );
                        $orders = Order::find(Crypt::decrypt($order));
                        $product = Product::find(Crypt::decrypt($order));

                        $ownername = User::where('id', $store->created_by)->first();
                        if ($mailTo == $ownername->email) {

                            Mail::to(
                                [
                                    $store['email'],
                                ]
                            )->send(new CommonEmailTemplate($content, $setting, $store));
                        } else {
                            Mail::to(
                                [
                                    $mailTo,
                                ]
                            )->send(new CommonEmailTemplate($content, $setting, $store));
                        }
                    } catch (\Exception $e) {
                        /* OPS-001 (`GAP-368`'s mail rail, 2026-12-05). THIS CATCH IS WHY THE RAIL
                           HAD NOTHING: it swallows the transport exception without even logging
                           it, so a platform that had stopped sending mail looked identical to one
                           that was sending it. The row is the first durable trace. It changes
                           nothing about the answer below -- `record()` catches `\Throwable`
                           around everything including its own table check -- and this one call
                           covers all 49 call sites of this function in `app/`, because the
                           function is the funnel. The transport MESSAGE is deliberately not
                           stored: see `PlatformIntegrationFailureLog`. */
                        \App\Services\PlatformIntegrationFailureLog::record(
                            \App\Services\PlatformIntegrationFailureLog::mailerLabel(),
                            $e,
                            \App\Services\PlatformIntegrationFailureLog::KIND_MAIL
                        );

                        $error = __('E-Mail has been not sent due to SMTP configuration');
                    }
                    if (isset($error)) {
                        $arReturn = [
                            'is_success' => false,
                            'error' => $error,
                        ];
                    } else {
                        $arReturn = [
                            'is_success' => true,
                            'error' => false,
                        ];
                    }
                } else if ($order == null) {

                    $content->content = self::replaceVariable($content->content, $obj);

                    // send email
                    try {
                        config(
                            [
                                'mail.driver' => $setting['MAIL_DRIVER'],
                                'mail.host' => $setting['MAIL_HOST'],
                                'mail.port' => $setting['MAIL_PORT'],
                                'mail.encryption' => $setting['MAIL_ENCRYPTION'],
                                'mail.username' => $setting['MAIL_USERNAME'],
                                'mail.password' => $setting['MAIL_PASSWORD'],
                                'mail.from.address' => $setting['MAIL_FROM_ADDRESS'],
                                'mail.from.name' => $setting['MAIL_FROM_NAME'],
                            ]
                        );

                        $ownername = User::where('id', $store->created_by)->first();

                        if ($mailTo != null) {

                            Mail::to(
                                [
                                    $mailTo,
                                ]
                            )->send(new CommonEmailTemplate($content, $setting, $store));
                        }
                    } catch (\Exception $e) {
                        /* OPS-001 (`GAP-368`'s mail rail, 2026-12-05). THIS CATCH IS WHY THE RAIL
                           HAD NOTHING: it swallows the transport exception without even logging
                           it, so a platform that had stopped sending mail looked identical to one
                           that was sending it. The row is the first durable trace. It changes
                           nothing about the answer below -- `record()` catches `\Throwable`
                           around everything including its own table check -- and this one call
                           covers all 49 call sites of this function in `app/`, because the
                           function is the funnel. The transport MESSAGE is deliberately not
                           stored: see `PlatformIntegrationFailureLog`. */
                        \App\Services\PlatformIntegrationFailureLog::record(
                            \App\Services\PlatformIntegrationFailureLog::mailerLabel(),
                            $e,
                            \App\Services\PlatformIntegrationFailureLog::KIND_MAIL
                        );

                        $error = __('E-Mail has been not sent due to SMTP configuration');
                    }
                    if (isset($error)) {
                        $arReturn = [
                            'is_success' => false,
                            'error' => $error,
                        ];
                    } else {
                        $arReturn = [
                            'is_success' => true,
                            'error' => false,
                        ];
                    }
                } else {
                    $arReturn = [
                        'is_success' => false,
                        'error' => __('Mail not send, email is empty'),
                    ];
                }
                return $arReturn;
            } else {
                return [
                    'is_success' => false,
                    'error' => __('Mail not send, email not found'),
                ];
            }
        } else {
            return [
                'is_success' => false,
                'error' => __('Mail not send, email not found'),
            ];
        }
    }

    // Send whatsapp message
    public static function SendMsgs($template, $mobile_no, $msg = '')
    {
        if (request()->route('storeSlug') || request()->route('slug')) {
            $slug = request()->route('storeSlug') ?? request()->route('slug');
        }
        if (empty($slug)) {
            $slug = \Request::segment(1);
        }
        if (getCurrentStore()) {
            $store = getStoreById(getCurrentStore());
        } else {
            $store = getStore($slug);
        }
        $whatstemplate = WhatsappMessage::where('name', 'LIKE', $template)->where('store_id', $store->id)->first();
        $whatsapp_phone_number_id = self::GetValueByName('whatsapp_phone_number_id', $store->id);
        $whatsapp_access_token = self::GetValueByName('whatsapp_access_token', $store->id);
        if ((!empty($whatsapp_phone_number_id)) && (!empty($whatsapp_access_token)) && ($whatstemplate->is_active == 1)) {

            try {

                $url = 'https://graph.facebook.com/v17.0/' . $whatsapp_phone_number_id . '/messages';
                $data = array(
                    'messaging_product' => 'whatsapp',
                    // 'recipient_type' => 'individual',
                    'to' => "+" . str_replace('+', '', $mobile_no),
                    'type' => 'text',
                    'text' => array(
                        'preview_url' => false,
                        'body' => $msg,
                    )
                );
                $headers = array(
                    'Authorization: Bearer ' . $whatsapp_access_token,
                    'Content-Type: application/json'
                );


                $ch = curl_init($url);

                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

                $response = curl_exec($ch);
                $responseData = json_decode($response);
                curl_close($ch);
            } catch (\Exception $e) {
                return redirect()->back()->with('error', $e->getMessage());
            }
        }
    }


    // For whatsapp notification meassage
    public static function WhatsappMeassage($company_id, $store_id = '')
    {
        $whatsappMessage = [
            'Order Created',
            'Status Change',
            'Stock Status',
            'Abandon Cart',
            'Abandon Wishlist',
        ];

        foreach ($whatsappMessage as $wMess) {
            if (!empty($company_id) && ($store_id == '')) {
                $user = User::find($company_id);
                $store = getStoreById($user->current_store);
                $theme = User::$defalut_theme;
                foreach ($theme as $key => $value) {
                    WhatsappMessage::updateOrcreate(
                        [
                            'name' => $wMess,
                            'from' => env('APP_NAME'),
                            'user_id' => $company_id,
                            'is_active' => 0,
                            'store_id' => $store->id,
                            'created_by' => $company_id,
                        ],
                        [
                            'name' => $wMess,
                            'from' => env('APP_NAME'),
                            'user_id' => $company_id,
                            'is_active' => 0,
                            'store_id' => $store->id,
                            'created_by' => $company_id,
                        ]
                    );
                }
            } else {
                if (!empty($company_id) && !empty($store_id)) {
                    $user = User::find($company_id);
                    $store = Store::find($store_id);
                    $data = WhatsappMessage::where('user_id', $company_id)->where('store_id', $store_id)->get();
                    if (count($data) < 5) {
                        WhatsappMessage::updateOrcreate([
                            'name' => $wMess,
                            'from' => env('APP_NAME'),
                            'user_id' => $company_id,
                            'is_active' => 0,
                            'store_id' => $store_id,
                            'created_by' => $company_id,
                        ], [
                            'name' => $wMess,
                            'from' => env('APP_NAME'),
                            'user_id' => $company_id,
                            'is_active' => 0,
                            'store_id' => $store_id,
                            'created_by' => $company_id,
                        ]);
                    }
                }
            }
        }
    }

    public static function GetLogo($app_theme = null)
    {
        $theme_name = (empty($app_theme)) ? (!empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME')) : $app_theme;
        $settings = Setting::where('store_id', getCurrentStore())->pluck('value', 'name')->toArray();

        if (!isset($settings['logo_light'])) {
            $settings = Utility::Setting();
        }
        // if(\Auth::user()){
        // $cust_darklayout = Cookie::get('cust_darklayout');
        // if($cust_darklayout == '' || empty($cust_darklayout)){
        //     $settings['cust_darklayout'] = 'off';
        // }
        if (isset($settings['cust_darklayout']) && $settings['cust_darklayout'] == "on") {
            return Utility::GetValueByName('logo_light', getCurrentStore());
        } else {
            return Utility::GetValueByName('logo_dark', getCurrentStore());
        }
        // }
    }

    public static function reward_point_count($price = 0)
    {
        $reward_point = Utility::GetValueByName('reward_point');
        $reward_point = !empty($reward_point) ? $reward_point : 0;
        $point = $price * $reward_point / 1000;
        return $point;
    }

    public static function ProductAttribute($p_variant)
    {
        $variant = json_decode($p_variant);
        $p_variant = ProductAttribute::find($variant);
        return $p_variant;
    }

    public static function get_device_type($user_agent)
    {
        $mobile_regex = '/(?:phone|windows\s+phone|ipod|blackberry|(?:android|bb\d+|meego|silk|googlebot) .+? mobile|palm|windows\s+ce|opera mini|avantgo|mobilesafari|docomo)/i';
        $tablet_regex = '/(?:ipad|playbook|(?:android|bb\d+|meego|silk)(?! .+? mobile))/i';
        if (preg_match_all($mobile_regex, $user_agent)) {
            return 'mobile';
        } else {
            if (preg_match_all($tablet_regex, $user_agent)) {
                return 'tablet';
            } else {
                return 'desktop';
            }
        }
    }

    /**
     * F197 -- THIS RAN `cache:clear` ON EVERY SUCCESSFUL LOGIN, AND THAT ERASED EVERY TENANT'S
     * PAYMENT STATE.
     *
     * `AuthenticatedSessionController::store()` calls this method unconditionally after
     * `$request->authenticate()`, and the first thing it did was `Artisan::call('cache:clear')` --
     * a flush of the whole default store. In production (`CACHE_STORE=database`) that store holds:
     *
     *   `gateway-return-claim:*`   the replay control that stops ONE capture becoming TWO paid
     *                              orders. It is `Cache::add()` with a 48-hour TTL, so a forgotten
     *                              key is an UN-TAKEN claim.
     *   `paymera_pending_*`        a buyer mid-checkout. Losing it gives them a captured payment
     *                              and no order (F186's outcome), caused by a stranger's login.
     *   `paymera_claim_*`, `paymera_lock_*`   F96's duplicate-order window.
     *   `settings_store_*`         `rememberForever`, so every store re-reads its settings.
     *
     * So on a multi-tenant platform the replay control's real lifetime was "until the next login
     * by anybody", not 48 hours -- which falsifies the invariant F186's own reasoning rests on.
     * F194's model-cache isolation does NOT help here: this is an explicit flush of the DEFAULT
     * store, not a model-triggered one.
     *
     * THE SMALLEST CORRECT FIX, per the owner's §2.3 ("a safe local change consistent with existing
     * rules"): keep the invalidation EXACTLY as it is, and run it only when this method actually
     * created or granted something. On a normal login nothing is created -- the permission rows and
     * role grants already exist -- so the flush simply does not happen. The semantics when a change
     * DOES occur are byte-identical to before, so no permission can go stale that would not have
     * gone stale before.
     *
     * WHY NOT A TARGETED LARATRUST INVALIDATION, which would be better still: Laratrust caches
     * under `laratrust_permissions_for_role_<id>`, `laratrust_roles_for_<model>_<id>` and
     * `laratrust_permissions_for_<model>_<id>`, so a ROLE change has to invalidate every USER whose
     * permissions derive from it. Establishing that set correctly is a larger change than this
     * defect warrants, and getting it wrong leaves a merchant unable to use a permission they
     * hold. Recorded as the follow-up on the F197 row; this change narrows the exposure from every
     * login to the first login after a deploy that adds a permission name.
     */
    public static function addNewData()
    {
        /* Counts every write this method makes. Nothing is invalidated unless one of them fires. */
        $ssSeedChanges = 0;

        $usr = \Auth::user();

        $arrPermissions = [
            "Manage Dashboard",
            "Manage Store Analytics",
            "Manage Store Setting",
            "Manage User",
            "Create User",
            "Edit User",
            "Delete User",
            "Reset Password",
            "Manage Role",
            "Create Role",
            "Delete Role",
            "Edit Role",
            "Manage Orders",
            "Show Orders",
            "Delete Orders",
            "Manage Plan",
            "Create Plan",
            "Edit Plan",
            "Manage Plan Request",
            "Manage Product Category",
            "Create Product Category",
            "Edit Product Category",
            "Delete Product Category",
            "Manage Product Sub Category",
            "Edit Product Sub Category",
            "Delete Product Sub Category",
            "Create Product Sub Category",
            "Manage Testimonial",
            "Create Testimonial",
            "Edit Testimonial",
            "Delete Testimonial",
            "Manage Products",
            "Create Product",
            "Edit Products",
            "Delete Products",
            "Manage Attributes",
            "Create Attributes",
            "Edit Attributes",
            "Delete Attributes",
            "Manage Attributes Option",
            "Create Attributes Option",
            "Edit Attributes Option",
            "Delete Attributes Option",
            "Manage Coupon",
            "Create Coupon",
            "Edit Coupon",
            "Delete Coupon",
            "Manage Setting",
            "Manage Shipping",
            "Manage Shipping Class",
            "Create Shipping Class",
            "Edit Shipping Class",
            "Delete Shipping Class",
            "Manage Shipping Zone",
            "Create Shipping Zone",
            "Show Shipping Zone",
            "Edit Shipping Zone",
            "Delete Shipping Zone",
            "Edit Shipping Method",
            "Manage Faqs",
            "Create Faqs",
            "Edit Faqs",
            "Delete Faqs",
            "Manage Blog",
            "Create Blog",
            "Edit Blog",
            "Delete Blog",
            "Manage Blog Category",
            "Create Blog Category",
            "Edit Blog Category",
            "Delete Blog Category",
            "Replay Support Ticket",
            "Delete Support Ticket",
            "Manage Tag",
            "Create Tag",
            "Edit Tag",
            "Delete Tag",
            "Manage Tax-option",
            "Manage Tax",
            "Create Tax",
            "Show Tax",
            "Edit Tax",
            "Delete Tax",
            "Create Tax Method",
            "Edit Tax Method",
            "Delete Tax Method",
            'Manage Language',
            "Manage Flash Sale",
            "Create Flash Sale",
            "Edit Flash Sale",
            "Delete Flash Sale",

            "Manage Menu",
            "Create Menu",
            "Edit Menu",
            "Delete Menu",

            "Manage Page",
            "Create Page",
            "Edit Page",
            "Delete Page",

            "Manage Coupon",
            "Create Coupon",
            "Edit Coupon",
            "Delete Coupon",
            "Show Coupon",
            "Manage Newsletter",
            "Delete Newsletter",
            "Manage Order",
            "Show Order",
            "Delete Order",
            "Manage Marketing",
            /* `P05-09`. The campaign composer's name, so the ROW exists; it is granted to the
               merchant `admin` role by $companyNewPermission below. See the note there. */
            "Manage Campaigns",
            /* `MKT-005`. The referral programme report's name. Same treatment, same reason. */
            "Manage Referrals",
            /* `MKT-005`. The loyalty rules screen. Same treatment, same reason. */
            "Manage Loyalty",
            /* `MKT-003`. The buy-x-get-y promotion screen. Same treatment, same reason. */
            "Manage Promotions",
            "Manage Woocommerce",
            "Manage Woocommerce Category",
            "Create Woocommerce Category",
            "Edit Woocommerce Category",
            "Manage Woocommerce Coupon",
            "Create Woocommerce Coupon",
            "Edit Woocommerce Coupon",
            "Manage Woocommerce Customer",
            "Create Woocommerce Customer",
            "Edit Woocommerce Customer",
            "Manage Woocommerce Product",
            "Create Woocommerce Product",
            "Edit Woocommerce Product",
            "Manage Woocommerce SubCategory",
            "Create Woocommerce SubCategory",
            "Edit Woocommerce SubCategory",
            "Manage Shopify",
            "Manage Shopify Category",
            "Create Shopify Category",
            "Edit Shopify Category",
            "Manage Shopify Coupon",
            "Create Shopify Coupon",
            "Edit Shopify Coupon",
            "Manage Shopify Customer",
            "Create Shopify Customer",
            "Edit Shopify Customer",
            "Manage Shopify Product",
            "Create Shopify Product",
            "Edit Shopify Product",
            "Manage Shopify SubCategory",
            "Create Shopify SubCategory",
            "Edit Shopify SubCategory",
            "Manage Order Note",
            "Create Order Note",
            "Delete Order Note",
            "Manage Deliveryboy",
            "Create DeliveryBoy",
            "Edit Deliveryboy",
            "Reset password Deliveryboy",
            "Delete Deliveryboy",
            'Manage Order Reports',
            'Manage Reports',
            'Manage Stock Reports',
            'Abandon Wishlist',
            'Abandon Cart',
            "Manage Contact Us",
            "Edit Contact Us",
            "Delete Contact Us",
            'Manage Cart',
            'Show Cart',
            'Delete Cart',
            'Manage Refund Request',
            'Manage Product Brand',
            'Create Product Brand',
            'Edit Product Brand',
            'Delete Product Brand',
            'Manage Product Brand Status',
            'Manage Product Label',
            'Create Product Label',
            'Edit Product Label',
            'Delete Product Label',
            'Manage Product Label Status',
            'Manage Customer',
            'Show Customer',
            'Manage Pos',
            'Create Pos',
            'Manage Product Question',
            'Replay Product Question',
            'Delete Product Question',
            'Manage CMS',
            'Manage Order Refund Request',
            'Manage Support Ticket',
            'Manage Wishlist',
            'Manage Themes',
            'Manage Email Template',
            'Manage Country',
            'Create Language',
            'Manage Module',
            'Module Add',
            'Module remove',
            'Show Wishlist',
            'Delete Wishlist',
            'Manage currency',
            'Create currency',
            'Edit currency',
            'Status Customer',
            'Edit Store Setting',
            'Delete Language',

            // ----------------------------------------------------------------------------
            // FINANCE permissions. Requested by the authorization workstream (Agent 1).
            //
            // These six names are GATED ON but were never SEEDED: before this change
            // app/Models/Utility.php contained ZERO occurrences of the string "Finance",
            // while all six are enforced as hard denials —
            //   routes/web.php:164  middleware 'permission:View Finance Dashboard'
            //   StoreFinanceController.php:19   isAbleTo('Edit Finance Payment Status')
            //   StoreFinanceController.php:71   isAbleTo('View Finance Dashboard')
            //   StoreFinanceController.php:315  isAbleTo('Add Finance Balance')
            //   StoreFinanceController.php:396  isAbleTo('Deduct Finance Balance')
            //   StoreFinanceController.php:494  isAbleTo('Request Finance Withdrawal')
            //   StoreFinanceController.php:624  isAbleTo('View Finance Withdrawal Requests')
            //
            // addNewData() is the ONLY permission-creation mechanism in the application, so a
            // permission absent from here cannot exist in a from-source database, which means
            // it can never be granted to any role through the UI and every gated route above
            // is a permanent 403. Adding the names here is what makes them grantable.
            //
            // THIS LIST CREATES THE Permission ROWS ONLY — it does NOT grant them to any role.
            // That is deliberate and is the whole reason they go in $arrPermissions rather than
            // in $companyNewPermission or $superadminNewPermission below, both of which also
            // call givePermission(). Four of these six move real money (Add / Deduct Finance
            // Balance debit and credit the merchant balance of record; View Finance Withdrawal
            // Requests and Edit Finance Payment Status drive payouts), so WHICH role holds them
            // by default is a privilege decision for the owner, not something to infer from a
            // route file. Rows exist and are tickable in the role editor; nobody is silently
            // handed a money power by this change.
            //
            // SAFE FOR THE LIVE DATABASE: the loop below is additive and idempotent — it
            // creates a Permission row only when no row of that name exists, and addNewData()
            // runs on every login, so this converges without a migration and without touching
            // any existing grant.
            'View Finance Dashboard',
            'Add Finance Balance',
            'Deduct Finance Balance',
            'Request Finance Withdrawal',
            'View Finance Withdrawal Requests',
            'Edit Finance Payment Status',

            // =====================================================================================
            // P03-D-04 / GAP-107 -- OWNER RULING I10 + I19, 2026-12-02.
            //
            //   "Implement the documentation editorial workflow, role-based reviewer permissions,
            //    delegation and version history. The owner will assign actual people later. Do not
            //    invent named personnel."
            //
            // PHASE-03-DOCS-EDITORIAL-WORKFLOW.md shipped with this as its third owner question and
            // said exactly what it needed: "Doing so needs a permission seeded in `Utility.php`,
            // which is a decision about who may read unreleased platform content." These are those
            // two names, and seeding them is what makes them GRANTABLE -- addNewData() is the only
            // host mechanism that creates a Permission row, so a gate naming an unseeded permission
            // is a permanent 403 for everybody.
            //
            // THIS LIST CREATES THE Permission ROWS ONLY -- it does NOT grant them to any role,
            // which is why they are here and not in $companyNewPermission or
            // $superadminNewPermission below, both of which also call givePermission(). That is the
            // same reasoning the six finance names above carry and it matters more here: the ruling
            // says the owner assigns the people later, so nobody is handed documentation review by
            // this change.
            //
            // AND NEITHER PERMISSION GRANTS ANYTHING ON ITS OWN, WHICH IS THE PART A READER OF THIS
            // LIST MUST NOT MISS. A merchant mints their own roles through the product, so a
            // merchant can tick `Review Documentation` on a role and grant it to themselves. The
            // gate is therefore a CONJUNCTION: the permission AND an unrevoked row in
            // `documentation_reviewers`, which only the platform operator can write and which has
            // no merchant-facing writer anywhere in the application. Seeding these names alone
            // changes nobody's access. App\Support\Docs\DocumentationEditorialAccess has the full
            // argument, and its test drives all four combinations.
            //
            // SAFE FOR THE LIVE DATABASE: the loop below is additive and idempotent -- it creates a
            // Permission row only when no row of that name exists, and addNewData() runs on every
            // login, so this converges without a migration and without touching any existing grant.
            \App\Support\Docs\DocumentationEditorialAccess::PERMISSION_REVIEW,
            \App\Support\Docs\DocumentationEditorialAccess::PERMISSION_APPROVE,

            // `KYC-001` / `GAP-379` -- THE STAFF PERMISSION FOR A STORE'S OWN VERIFICATION PAPERS.
            //
            // ROW ONLY, EXACTLY LIKE THE TWO DOCUMENTATION NAMES ABOVE, and for the same reason:
            // this list creates the Permission row and grants it to nobody, so the name becomes
            // GRANTABLE by a merchant to one of their own staff roles and is held by no one until
            // they do. It is deliberately NOT in $companyNewPermission or $superadminNewPermission.
            //
            // WHY IT IS SEEDED NOW AND WAS CORRECTLY LEFT OUT BEFORE. KycAccess's class docblock
            // recorded the refusal and its reason: seeding a name changes what every merchant's
            // role editor offers, and it "would ship a permission for a feature whose policy the
            // owner has not settled". Owner decision `J31` (2026-11-30) settled the part that made
            // the feature inert -- four document kinds for an individual and five for a company
            // under the `store_syria` authority -- so the merchant-side journey is live, and a
            // permission no seeder creates is a PERMANENT refusal for the staff limb of
            // `KycAccess::permitsOwnDocuments()`. The merchant themselves is admitted by OWNERSHIP
            // and never needed this name; only delegation to staff did, and that was unreachable.
            //
            // THE REMAINING `J31` LIMBS ARE UNTOUCHED BY THIS. Validity periods, approvers beyond
            // the platform operator and what a lapse costs stay open, and none of them is decided by
            // making an existing gate grantable. The two `payment_provider` and
            // `government_licence` cells of `config/kyc.php` stay empty, pinned in both directions
            // by `KycDocumentKindsDecisionTest`.
            //
            // SAFE FOR THE LIVE DATABASE: additive and idempotent, like every name in this list.
            \App\Services\Kyc\KycAccess::PERMISSION,
        ];

        $arrPermissions = array_unique($arrPermissions);
        $arrPermissions = array_values($arrPermissions); // Reset array keys if needed
        $permissionQuery = Permission::query();
        foreach ($arrPermissions as $ap) {
            // check if permission is not created then create it.
            $permission = (clone $permissionQuery)->where('name', 'LIKE', $ap)->first();
            if (empty($permission)) {
                (clone $permissionQuery)->create(['name' => $ap, 'guard_name' => 'web']);
                $ssSeedChanges++;
            }
        }
        $companyRole = Role::where('name', 'LIKE', 'admin')->first();
        $companyNewPermission = [
            "Manage Dashboard",
            "Manage Store Analytics",
            "Manage Store Setting",
            "Manage User",
            "Create User",
            "Edit User",
            "Delete User",
            "Reset Password",
            "Manage Role",
            "Create Role",
            "Delete Role",
            "Edit Role",
            "Manage Orders",
            "Show Orders",
            "Delete Orders",
            "Manage Plan",
            "Manage Plan Request",
            "Manage Order",
            "Show Order",
            "Delete Order",
            "Manage Woocommerce",
            "Manage Woocommerce Category",
            "Create Woocommerce Category",
            "Edit Woocommerce Category",
            "Manage Woocommerce Coupon",
            "Create Woocommerce Coupon",
            "Edit Woocommerce Coupon",
            "Manage Woocommerce Customer",
            "Create Woocommerce Customer",
            "Edit Woocommerce Customer",
            "Manage Woocommerce Product",
            "Create Woocommerce Product",
            "Edit Woocommerce Product",
            "Manage Woocommerce SubCategory",
            "Create Woocommerce SubCategory",
            "Edit Woocommerce SubCategory",
            "Manage Shopify",
            "Manage Shopify Category",
            "Create Shopify Category",
            "Edit Shopify Category",
            "Manage Shopify Coupon",
            "Create Shopify Coupon",
            "Edit Shopify Coupon",
            "Manage Shopify Customer",
            "Create Shopify Customer",
            "Edit Shopify Customer",
            "Manage Shopify Product",
            "Create Shopify Product",
            "Edit Shopify Product",
            "Manage Shopify SubCategory",
            "Create Shopify SubCategory",
            "Edit Shopify SubCategory",
            'Edit Shopify Coupon',
            'Manage Refund Request',
            "Manage Order Note",
            "Create Order Note",
            "Delete Order Note",
            "Manage Deliveryboy",
            "Create DeliveryBoy",
            "Edit Deliveryboy",
            "Reset password Deliveryboy",
            "Delete Deliveryboy",
            'Manage Order Reports',
            'Manage Reports',
            'Manage Stock Reports',
            'Abandon Wishlist',
            'Abandon Cart',
            "Manage Contact Us",
            "Edit Contact Us",
            "Delete Contact Us",
            'Manage Cart',
            'Show Cart',
            'Delete Cart',
            "Manage Marketing",
            /*
             * `P05-09` -- THE CAMPAIGN COMPOSER'S OWN NAME, SEEDED HERE RATHER THAN RE-USING
             * "Manage Marketing", AND THE REASON IS A MEASURED TEST FAILURE RATHER THAN TASTE.
             *
             * The composer first shipped gated on `Manage Marketing` on the argument that a new
             * seeded name would be granted to the `admin` role anyway and would only add lockout
             * risk. The first half of that was right -- this very loop is what grants it, on every
             * successful login, so an existing merchant holds it by the time they could look for
             * the screen. The second half was wrong in a way nothing in the composer's own tests
             * could see: `Manage Marketing` is the permission that gates the marketing OVERVIEW
             * itself, so a tile asking for it is visible to everyone who can reach the page, and
             * `MarketingOverviewScreenTest::test_a_principal_entitled_to_the_section_and_nothing_
             * in_it_is_told_so` went red -- the overview's honest empty state had become
             * unreachable, which would have meant deleting a case rather than fixing a cause.
             *
             * It is also the better product answer independently: mailing every consenting customer
             * at once is the highest-consequence action in this section, and a merchant should be
             * able to delegate coupons or the newsletter list without delegating that.
             */
            "Manage Campaigns",
            /*
             * `MKT-005` -- THE REFERRAL PROGRAMME REPORT'S OWN NAME, and the reason is the same
             * structural one the note above records, measured a second time rather than assumed:
             * the marketing overview filters its tiles by permission, and a tile asking for
             * `Manage Marketing` -- the permission that gates the overview ITSELF -- is never
             * filtered out, so the screen's honest empty state becomes unreachable and
             * `MarketingOverviewScreenTest` goes red. It did, for this tile, on the first attempt
             * at this slice: the comment beside that tile had reasoned that one such tile was
             * harmless because the campaign tile would still be filtered, and that was wrong --
             * the empty state needs EVERY tile to be filterable, not just one.
             *
             * It is also defensible on the merits, if less obviously than mass mail: this report
             * shows what individual customers have earned, which a merchant may reasonably withhold
             * from staff who manage coupons.
             */
            "Manage Referrals",
            /*
             * `MKT-005`. THE LOYALTY RULES, AND A SEPARATE NAME FOR THE SAME REASON ONE STEP
             * STRONGER: these rules decide what every shopper earns and what a point is worth when
             * they spend it, so the screen is a money control. A merchant may reasonably let staff
             * run coupons without letting them change the earn rate.
             */
            "Manage Loyalty",
            /*
             * `MKT-003`. THE BUY-X-GET-Y PROMOTION, and the strongest case yet for a name of its
             * own: this rule changes what a shopper is CHARGED at the till, on every basket, with
             * no code to type and no expiry. A merchant may reasonably let staff run coupons and
             * flash sales without letting them give stock away.
             */
            "Manage Promotions",
            'Manage Flash Sale',
            'Create Flash Sale',
            'Delete Flash Sale',
            'Edit Flash Sale',
            "Manage Menu",
            "Create Menu",
            "Edit Menu",
            "Delete Menu",
            "Manage Page",
            "Create Page",
            "Edit Page",
            "Delete Page",
            "Manage Coupon",
            "Create Coupon",
            "Edit Coupon",
            "Delete Coupon",
            "Show Coupon",
            "Manage Newsletter",
            "Delete Newsletter",
            "Manage Product Category",
            "Create Product Category",
            "Edit Product Category",
            "Delete Product Category",
            "Manage Product Sub Category",
            "Edit Product Sub Category",
            "Delete Product Sub Category",
            "Create Product Sub Category",
            "Manage Testimonial",
            "Create Testimonial",
            "Edit Testimonial",
            "Delete Testimonial",
            "Manage Products",
            "Create Product",
            "Edit Products",
            "Delete Products",
            "Manage Attributes",
            "Create Attributes",
            "Edit Attributes",
            "Delete Attributes",
            "Manage Attributes Option",
            "Create Attributes Option",
            "Edit Attributes Option",
            "Delete Attributes Option",
            "Manage Coupon",
            "Create Coupon",
            "Edit Coupon",
            "Delete Coupon",
            "Manage Setting",
            "Manage Shipping",
            "Manage Shipping Class",
            "Create Shipping Class",
            "Edit Shipping Class",
            "Delete Shipping Class",
            "Manage Shipping Zone",
            "Create Shipping Zone",
            "Show Shipping Zone",
            "Edit Shipping Zone",
            "Delete Shipping Zone",
            "Edit Shipping Method",
            "Manage Faqs",
            "Create Faqs",
            "Edit Faqs",
            "Delete Faqs",
            "Manage Blog",
            "Create Blog",
            "Edit Blog",
            "Delete Blog",
            "Manage Blog Category",
            "Create Blog Category",
            "Edit Blog Category",
            "Delete Blog Category",
            "Replay Support Ticket",
            "Delete Support Ticket",
            "Manage Tag",
            "Create Tag",
            "Edit Tag",
            "Delete Tag",
            "Manage Tax-option",
            "Manage Tax",
            "Create Tax",
            "Show Tax",
            "Edit Tax",
            "Delete Tax",
            "Create Tax Method",
            "Edit Tax Method",
            "Delete Tax Method",
            'Manage Product Brand',
            'Create Product Brand',
            'Edit Product Brand',
            'Delete Product Brand',
            'Manage Product Brand Status',
            'Manage Product Label',
            'Create Product Label',
            'Edit Product Label',
            'Delete Product Label',
            'Manage Product Label Status',
            'Manage Customer',
            'Show Customer',
            'Manage Pos',
            'Create Pos',
            'Manage Product Question',
            'Replay Product Question',
            'Delete Product Question',
            'Manage CMS',
            'Manage Order Refund Request',
            'Manage Support Ticket',
            'Manage Wishlist',
            'Manage Themes',
            'Show Wishlist',
            'Delete Wishlist',
            'Status Customer',
            'Edit Store Setting'
        ];

        foreach ($companyNewPermission as $op) {
            // check if permission is not assign to owner then assign.
            /*
             * `P05-09` -- `findByName()` DOES NOT EXIST ON THIS PROJECT'S `Permission` MODEL AND
             * THIS BRANCH RAISED `BadMethodCallException` THE FIRST TIME IT WAS EVER REACHED.
             *
             * Measured: adding the first `$companyNewPermission` name that is not also in
             * `$arrPermissions` turned two passing tests into
             * *"Call to undefined method App\Models\Permission::findByName()"* -- raised from
             * `addNewData()`, which runs from `AuthenticatedSessionController::store()` and from
             * registration, i.e. on LOGIN. It had never fired because every name in these two
             * lists was also in `$arrPermissions`, so the guard above always skipped it. That is
             * spatie's API; CLAUDE.md's first architectural fact is that this project is Laratrust,
             * and the working spelling is already in this method -- the `$arrPermissions` loop
             * above uses `where('name', 'LIKE', $ap)->first()`, which is what this now does.
             *
             * This is a latent-defect fix and not a behaviour change: the branch could not
             * previously complete, so there is no prior behaviour to preserve. It stays rather
             * than being deleted because it is the only thing that creates a row for a name
             * granted here and not listed above, and a future name will land in exactly that case.
             */
            if (!in_array($op, $arrPermissions)) {
                $permission = (clone $permissionQuery)->where('name', 'LIKE', $op)->first();
                if (empty($permission)) {
                    (clone $permissionQuery)->create(['name' => $op, 'guard_name' => 'web']);
                    $ssSeedChanges++;
                }
            }

            // NULL GUARD -- NEW-add-new-data-500-on-missing-role.
            //
            // `$companyRole = Role::where('name', 'LIKE', 'admin')->first()` (:2899) returns
            // null on any database that has no role literally named `admin`, and this line
            // then raised "Call to a member function hasPermission() on null". addNewData()
            // runs from AuthenticatedSessionController::store():83 and from the registration
            // controller, so the 500 lands on LOGIN and on REGISTRATION -- the two endpoints
            // a deployment can least afford to lose. Measured: failures 2 and 8 of the 13 on
            // p1b/integration @ 17cb2f91 were this line.
            //
            // The permission ROWS are still created by the block above, so the only behaviour
            // that changes is that permissions are not granted to a role that does not exist
            // -- which is the only thing that can be done with it. Byte-identical whenever the
            // role is present.
            if ($companyRole && !$companyRole->hasPermission($op)) {
                $companyRole->givePermission($op);
                $ssSeedChanges++;
            }
        }

        $superadminRole = Role::where('name', 'LIKE', 'super admin')->first();
        $superadminNewPermission = [
            "Manage Dashboard",
            "Manage Store Setting",
            "Manage User",
            "Create User",
            "Edit User",
            "Delete User",
            "Reset Password",
            "Manage Coupon",
            "Create Coupon",
            "Edit Coupon",
            "Delete Coupon",
            "Show Coupon",
            "Manage Plan",
            "Create Plan",
            "Edit Plan",
            "Manage Plan Request",
            "Manage Email Template",
            'Manage CMS',
            'Manage Country',
            'Manage Setting',
            'Manage Language',
            'Create Language',
            'Manage Module',
            'Module Add',
            'Module remove',
            'Manage currency',
            'Create currency',
            'Edit currency',
            'Delete Language'
        ];
        //$superadminPermissions   = $superadminRole->getPermissionNames()->toArray();
        foreach ($superadminNewPermission as $op) {
            // check if permission is not assign to owner then assign.
            /*
             * `P05-09` -- `findByName()` DOES NOT EXIST ON THIS PROJECT'S `Permission` MODEL AND
             * THIS BRANCH RAISED `BadMethodCallException` THE FIRST TIME IT WAS EVER REACHED.
             *
             * Measured: adding the first `$companyNewPermission` name that is not also in
             * `$arrPermissions` turned two passing tests into
             * *"Call to undefined method App\Models\Permission::findByName()"* -- raised from
             * `addNewData()`, which runs from `AuthenticatedSessionController::store()` and from
             * registration, i.e. on LOGIN. It had never fired because every name in these two
             * lists was also in `$arrPermissions`, so the guard above always skipped it. That is
             * spatie's API; CLAUDE.md's first architectural fact is that this project is Laratrust,
             * and the working spelling is already in this method -- the `$arrPermissions` loop
             * above uses `where('name', 'LIKE', $ap)->first()`, which is what this now does.
             *
             * This is a latent-defect fix and not a behaviour change: the branch could not
             * previously complete, so there is no prior behaviour to preserve. It stays rather
             * than being deleted because it is the only thing that creates a row for a name
             * granted here and not listed above, and a future name will land in exactly that case.
             */
            if (!in_array($op, $arrPermissions)) {
                $permission = (clone $permissionQuery)->where('name', 'LIKE', $op)->first();
                if (empty($permission)) {
                    (clone $permissionQuery)->create(['name' => $op, 'guard_name' => 'web']);
                    $ssSeedChanges++;
                }
            }
            // NULL GUARD -- the sibling of the `$companyRole` defect above. `$superadminRole`
            // (:3103) is `Role::where('name', 'LIKE', 'super admin')->first()` and is null on
            // a database with no super-admin role, with the same 500 on login/registration.
            if ($superadminRole && !$superadminRole->hasPermission($op)) {
                $superadminRole->givePermission($op);
                $ssSeedChanges++;
            }
        }

        /*
         * F197. THE INVALIDATION, AND ONLY WHEN SOMETHING WAS SEEDED.
         *
         * Identical to what ran unconditionally at the top of this method before -- same two
         * commands, same order -- so when a permission row or a role grant is actually created the
         * behaviour is exactly as it was. What changed is that a login which creates nothing now
         * invalidates nothing, and that is every login after the first on a given deploy.
         *
         * `cache:forget spatie.permission.cache` is kept rather than deleted. It is a no-op here --
         * this application uses Laratrust, not spatie/laravel-permission -- but it costs one
         * forget of a key nothing writes, and removing a line whose only effect is to document a
         * previous author's intent is not worth the risk of being wrong about who writes that key.
         */
        if ($ssSeedChanges > 0) {
            \Artisan::call('cache:forget spatie.permission.cache');
            \Artisan::call('cache:clear');
        }

        return true;
    }

    public static function city_insert()
    {
        \Schema::disableForeignKeyConstraints();  // MySQL grammar emits this verbatim; SQLite has no SET.
        City::truncate();
        \Schema::enableForeignKeyConstraints();

        $csvData = fopen(base_path('country/cities.csv'), 'r');
        $ca = [];
        while (($data = fgetcsv($csvData, 555, ',')) !== false) {
            City::create([
                'id' => $data[0],
                'name' => $data[1],
                'state_id' => $data[2],
                'country_id' => $data[3]
            ]);

            if (empty($ca[$data[2]])) {
                $ca[$data[2]] = 1;
            } else {
                $ca[$data[2]] = $ca[$data[2]] + 1;
            }
        }
        fclose($csvData);
    }

    public static function state_insert()
    {
        \Schema::disableForeignKeyConstraints();  // MySQL grammar emits this verbatim; SQLite has no SET.
        State::truncate();
        \Schema::enableForeignKeyConstraints();
        $csvData = fopen(base_path('country/states.csv'), 'r');
        while (($data = fgetcsv($csvData, 555, ',')) !== false) {
            State::create([
                'id' => $data[0],
                'name' => $data[1],
                'country_id' => $data[2]
            ]);
        }
        fclose($csvData);
    }

    public static function country_insert()
    {
        \Schema::disableForeignKeyConstraints();  // MySQL grammar emits this verbatim; SQLite has no SET.
        Country::truncate();
        \Schema::enableForeignKeyConstraints();
        $csvData = fopen(base_path('country/countries.csv'), 'r');
        while (($data = fgetcsv($csvData, 555, ',')) !== false) {
            Country::create([
                'id' => $data[0],
                'name' => $data[1],
            ]);
        }
        fclose($csvData);
    }

    public static function send_twilio_msg($to, $msg, $settings)
    {
        try {
            $account_sid = $settings['twilio_sid'];

            $auth_token = $settings['twilio_token'];

            $twilio_number = $settings['twilio_from'];
            $client = new Client($account_sid, $auth_token);

            $client->messages->create($to, [
                'from' => $twilio_number,
                'body' => $msg
            ]);
        } catch (\Exception $e) {
            /* OPS-001 (`GAP-368`'s SMS rail, 2026-12-05). The single answer to a failed Twilio
               send -- four call sites in `app/`, all of them this function -- and like the mail
               catch above it logged nothing, so "is this platform sending SMS" was a
               configuration reading only. The exception is still returned to the caller
               unchanged, which is what its four call sites read. */
            \App\Services\PlatformIntegrationFailureLog::record(
                \App\Services\PlatformIntegrationFailureLog::TWILIO_LABEL,
                $e,
                \App\Services\PlatformIntegrationFailureLog::KIND_SMS
            );

            return $e;
        }
    }

    public static function low_stock_threshold($product, $settings)
    {
        $products = Product::find($product->product_id);
        $product = !empty($product) ? $product : $products;
        try {
            $msg = __("Hello,") . "\n\n" .
                __("Dear") . ",\n" .
                __("Low Stock Alert: The stock of ") . $product->name . __(" is below the specified threshold. Current Stock: ") . $product->product_stock . __(', Low Stock Threshold: ') . $product->low_stock_threshold . ".\n\n" .
                __("Thanks,");
            Utility::send_twilio_msg($settings['twilio_notification_number'], $msg, $settings);
        } catch (\Exception $e) {
            return $e;
        }
    }

    public static function out_of_stock($product, $settings)
    {
        $products = Product::find($product->product_id);
        $product = !empty($product) ? $product : $products;
        try {
            $msg = __("Hello,") . "\n\n" .
                __("Dear") . ",\n" .
                __("Out of Stock Alert: The stock of ") . $product->name . __(" is below the specified stock. Current Stock: ") . $product->product_stock . ".\n\n" .
                __("Thanks,");

            Utility::send_twilio_msg($settings['twilio_notification_number'], $msg, $settings);
        } catch (\Exception $e) {
            return $e;
        }
    }

    public static function variant_out_of_stock($product, $ProductStock, $settings)
    {
        $products = Product::find($product->product_id);
        $product = !empty($product) ? $product : $products;
        try {
            $msg = __("Hello,") . "\n\n" .
                __("Dear") . ",\n" .
                __("Out of Stock Alert: The stock of ") . $product->name . "(" . $ProductStock->variant . ")" . __(" is below the specified stock. Current Stock: ") . $ProductStock->stock . ".\n\n" .
                __("Thanks,");

            Utility::send_twilio_msg($settings['twilio_notification_number'], $msg, $settings);
        } catch (\Exception $e) {
            return $e;
        }
    }

    /**
     * A NUMERIC ONE-TIME CODE, FROM A CRYPTOGRAPHIC SOURCE.
     *
     * This drew each digit with `rand() % 10`. PHP aliases rand() to mt_rand(), a Mersenne
     * Twister seeded once per process: its state is recoverable from a short run of outputs, so
     * an attacker who could observe a few codes -- by asking for codes on accounts they own at
     * the same store, served by the same php-fpm worker -- could predict the next one and reset
     * a stranger's password without ever reaching their mailbox. Password recovery is the only
     * caller (Api\AuthController::forgot_password_send_otp), which is exactly the case where
     * predictability is account takeover.
     *
     * random_int() draws from the system CSPRNG and throws rather than falling back to a weak
     * source, so a failure cannot silently degrade into a guessable code. The return shape is
     * unchanged -- a string of exactly $n digits, leading zeros preserved, which the old
     * alphabet ("1357902468", all ten digits in an odd order) also produced.
     *
     * tests/Feature/Security/CustomerPasswordResetAdversarialTest pins the shape, the full
     * ten-digit alphabet, and the fact that a seeded generator no longer reproduces the sequence.
     */
    public static function generateNumericOTP($n)
    {
        $result = "";

        for ($i = 1; $i <= $n; $i++) {
            $result .= (string) random_int(0, 9);
        }

        return $result;
    }

    public static function loyality_program_json($store_id = '')
    {
        $loyality_program_json = [];
        $loyality_program_json_path = base_path('theme_json/loyality_program.json');
        if (file_exists($loyality_program_json_path)) {
            $loyality_program_json = json_decode(file_get_contents($loyality_program_json_path), true);
        }

        $loyality_program_complete_json = AppSetting::select('theme_json')
            
            ->where('page_name', 'loyality_program')
            ->where('store_id', $store_id)
            ->first();
        if (!empty($loyality_program_complete_json)) {
            $loyality_program_json = json_decode($loyality_program_complete_json->theme_json, true);
        }

        return $loyality_program_json;
    }

    public static function sendFCM($device_id = '', $fcm_Key = '', $message = '')
    {
        if (empty($device_id) || empty($fcm_Key)) {
            return false;
        }

        // FCM API Url
        $url = 'https://fcm.googleapis.com/fcm/send';

        // Put your Server Key here
        $apiKey = $fcm_Key;

        // Compile headers in one variable
        $headers = array(
            'Authorization:key=' . $apiKey,
            'Content-Type:application/json'
        );

        // Add notification content to a variable for easy reference
        $title = "Fashion App";
        $notifData = [
            'title' => $title,
            'body' => $message,
            //  "image": "url-to-image",//Optional
            'click_action' => "activities.NotifHandlerActivity" //Action/Activity - Optional
        ];

        $dataPayload = [
            'to' => 'My Name',
            'points' => 80,
            'other_data' => 'This is extra payload'
        ];

        $to = $device_id;

        // Create the api body
        $apiBody = [
            'notification' => $notifData,
            'data' => $dataPayload, //Optional
            'time_to_live' => 600, // optional - In Seconds
            //'to' => '/topics/mytargettopic'
            //'registration_ids' = ID ARRAY
            'to' => $to
        ];

        // Initialize curl with the prepared headers and body
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($apiBody));

        // Execute call and save result
        $result = curl_exec($ch);
        print($result);
        // Close curl after call
        curl_close($ch);

        return $result;
    }

    public static function ios_send_push_notification($device_token, $message, $badge)
    {
        if ($device_token == null || $device_token == "no_token_get" || $device_token == "") {
            return true; //run if device token is not get but run below code//
        }
        $ch = curl_init("https://fcm.googleapis.com/fcm/send");
        //The device token.
        $token = $device_token; //token here

        //Title of the Notification.
        $title = "Fashion App";

        //Body of the Notification.
        $body = $message;

        $total_badge = intval(@$badge);
        $sound = 'default';

        //Creating the notification array.
        $notification = array(
            'title' => $title,
            'body' => $body,
            'message' => array('message' => $message),
            'alert' => array('title' => 'Seek Into Bible App', 'body' => $message),
            'badge' => $total_badge,
            'sound' => $sound,
            'content-available' => 1
        );

        //This array contains, the token and the notification. The 'to' attribute stores the token.
        $arrayToSend = array('to' => $token, 'notification' => $notification, 'priority' => 'high');

        //Generating JSON encoded string form the above array.
        $json = json_encode($arrayToSend);

        // $FCM_KEY = "AAAAMSxdxQY:APA91bEaydaMRlXvpw9AwlhTDRYyk2Bmn9imZeYHeQoTLccavIMhonCctDYXBznzNOlFJR1JSlJybGN4VxLVY7iUl43P_3ixfO7_xfRNY0AmWsQ4Csy9J5LYWZSBfwrrqzMBL8bTKZuq";
        $FCM_KEY = "AAAAiD5hpRA:APA91bHauBWNwWXgKBdMIE2ulp_3lvoClGzVzpk7BMn_t2pfyS_TZyNHWylam9JuThNSDrrg2YdGu6BrUDkSQUTOPlpbop3paP7pjXlwZDaOw9kh4eo-snra32COS4Mj5Xl5N0cqIxEl";

        //Setup headers:
        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: key=' . $FCM_KEY; // key here

        //Setup curl, add headers and post parameters.
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        //Send the request
        $response = curl_exec($ch);
        //Close request
        curl_close($ch);
        if (!$response) {
            //return 'Message not delivered' . PHP_EOL;
            return false;
        } else {
            return true;
        }
    }

    public static function variant_low_stock_threshold($product, $ProductStock, $settings)
    {
        $products = Product::find($product->product_id);
        $product = !empty($product) ? $product : $products;
        try {
            $msg = __("Hello,") . "\n\n" .
                __("Dear") . ",\n" .
                __("Low Stock Alert: The stock of ") . $product->name . "(" . $ProductStock->variant . ")" . __(" is below the specified threshold. Current Stock: ") . $ProductStock->stock . __(', Low Stock Threshold: ') . $ProductStock->low_stock_threshold . ".\n\n" .
                __("Thanks,");

            Utility::send_twilio_msg($settings['twilio_notification_number'], $msg, $settings);
        } catch (\Exception $e) {
            return $e;
        }
    }

    /**
     * `MKT-005` / `J37` — ONE DELEGATION. The reward logic lives in `ReferralRewards` now.
     *
     * SEVEN CALL SITES REACH THIS METHOD and the signature is unchanged, which is why the fix is a
     * delegation rather than a rewrite at each of them. What used to be here was wrong in four
     * measured ways, all on a money path and none of them visible until `J37` authorised the
     * development and test migrations that made the referral substrate present at all:
     *
     *   1. the referrer was matched with NO store predicate -- and `Customer` being in
     *      `scoped_models` is why that looked safe: on a storefront request the default guard is
     *      `web` with nobody in it, so no tenant resolves and `null_tenant => open` adds nothing.
     *      Another merchant's shopper holding the same six-digit code was credited;
     *   2. "has this buyer already earned" was asked of a table that is in no scope at all, and
     *      asked per BUYER rather than per ORDER, so a shopper's second referred order paid nothing;
     *   3. the balance was a read-modify-write, which loses an increment -- a person's money -- when
     *      two orders are confirmed close together;
     *   4. a shopper arriving with their OWN code was paid a percentage of their own order.
     *
     * The full reasoning, the recovered reward rules it implements, and what is deliberately NOT
     * fixed are in {@see \App\Support\Referrals\ReferralRewards}.
     *
     * `$customer` KEEPS ITS PLACE AND IS PASSED BY NOBODY — MEASURED, AND THIS DOCBLOCK FIRST SAID
     * THE OPPOSITE. It claimed three of the seven callers pass the shopper explicitly; a grep for
     * `affiliateTransaction(` across `app/` and all 70 vendored modules returns **seven calls, every
     * one with a single argument**, and the only two-argument match is this declaration. So the
     * buyer is always `auth('customers')->user()` and there is no path by which a request value
     * becomes the principal. The parameter is kept because the signature is a vendored module's to
     * call after an update, not because anything calls it that way today.
     *
     * The correction is recorded rather than quietly made, because it is the shape the project skill
     * warns about: *"before writing a claim about what a change does, list EVERY call site and read
     * how each uses the result."* I wrote the claim from the signature instead, and it was wrong.
     *
     * EITHER WAY IT IS A PRINCIPAL AND NEVER A REQUEST VALUE, and the service does not trust it on
     * its own: it compares the buyer's store with the order's and rewards nobody when they disagree.
     */
    public static function affiliateTransaction($order, $customer = '')
    {
        $buyer = ($customer != '') ? $customer : auth()->guard('customers')->user();

        if ($buyer === null) {
            return;
        }

        \App\Support\Referrals\ReferralRewards::grantFor($order, $buyer);
    }

    public static function jsonUpload_file($request, $key_name, $image, $name, $path, $custom_validation = [])
    {
        try {
            $settings = Setting::where('created_by', 1)->pluck('value', 'name')->toArray();
            if (!isset($settings['storage_setting'])) {
                $settings = Utility::Setting();
            }

            if (!empty($settings['storage_setting'])) {
                if ($settings['storage_setting'] == 'wasabi') {
                    config(
                        [
                            'filesystems.disks.wasabi.key' => $settings['wasabi_key'],
                            'filesystems.disks.wasabi.secret' => $settings['wasabi_secret'],
                            'filesystems.disks.wasabi.region' => $settings['wasabi_region'],
                            'filesystems.disks.wasabi.bucket' => $settings['wasabi_bucket'],
                            'filesystems.disks.wasabi.endpoint' => 'https://s3.' . $settings['wasabi_region'] . '.wasabisys.com'
                        ]
                    );

                    $max_size = !empty($settings['wasabi_max_upload_size']) ? $settings['wasabi_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['wasabi_storage_validation']) ? $settings['wasabi_storage_validation'] : '';
                } else if ($settings['storage_setting'] == 's3') {
                    config(
                        [
                            'filesystems.disks.s3.key' => $settings['s3_key'],
                            'filesystems.disks.s3.secret' => $settings['s3_secret'],
                            'filesystems.disks.s3.region' => $settings['s3_region'],
                            'filesystems.disks.s3.bucket' => $settings['s3_bucket'],
                            'filesystems.disks.s3.use_path_style_endpoint' => false,
                        ]
                    );
                    $max_size = !empty($settings['s3_max_upload_size']) ? $settings['s3_max_upload_size'] : '2048';
                    $mimes =  !empty($settings['s3_storage_validation']) ? $settings['s3_storage_validation'] : '';
                } else {
                    $max_size = !empty($settings['local_storage_max_upload_size']) ? $settings['local_storage_max_upload_size'] : '2048';

                    $mimes =  !empty($settings['local_storage_validation']) ? $settings['local_storage_validation'] : '';
                }


                $file = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->$key_name);

                // P1-SEC-73 (jsonUpload_file): ONE decision for every caller -- see App\Services\PlatformUploadPolicy. This was `mimes:<list>` and `max:` alone, built only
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
                    // P1-SEC-71 (jsonUpload_file): a stranger's upload never replaces a file that is already there -- see PlatformUploadPolicy::nonReplacingName().
                    $name = \App\Services\PlatformUploadPolicy::nonReplacingName($settings['storage_setting'] == 'local' ? 'theme' : (string) $settings['storage_setting'], (string) $path, $name);

                    if ($settings['storage_setting'] == 'local') {
                        $path = Str::finish($path, '/');
                        createAndSetPermissionsRecursively($path, 'theme');
                       
                        $image = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->file($key_name));
                        $written = \Storage::disk('theme')->putFileAs(
                            $path,
                            $image,
                            $name
                        );
                        // P1-SEC-73 (jsonUpload_file): `putFileAs()` answers false when the write fails, and this reported success with a URL for a file that was never written.
                        if (! is_string($written) || $written === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                        $path = $path . $name;
                    } else if ($settings['storage_setting'] == 'wasabi') {
                        $image = !empty($image) ? $image : (is_array($request) ? $request[$key_name] : $request->file($key_name));
                        $path = \Storage::disk('wasabi')->putFileAs($path, $image, $name);
                        // P1-SEC-73 (jsonUpload_file, wasabi): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                    } else if ($settings['storage_setting'] == 's3') {
                        $path = \Storage::disk('s3')->putFileAs(
                            $path,
                            $file,
                            $name
                        );
                        // P1-SEC-73 (jsonUpload_file, s3): the remote branches check the write as the local one does.
                        if (! is_string($path) || $path === '') {
                            return ['flag' => 0, 'msg' => __('The file could not be saved.')];
                        }
                    }

                    $image_url = '';
                    if ($settings['storage_setting'] == 'local') {
                        $image_url = url($path);
                    } else if ($settings['storage_setting'] == 'wasabi') {
                        $image_url = \Storage::disk('wasabi')->url($path);
                    } else if ($settings['storage_setting'] == 's3') {
                        $image_url = \Storage::disk('s3')->url($path);
                    }

                    $res = [
                        'flag' => 1,
                        'msg'  => 'success',
                        'url'  => $path,
                        'image_path'  => $path,
                        'full_url'  => $image_url
                    ];
                    return $res;
                }
            } else {
                $res = [
                    'flag' => 0,
                    'msg' => __('Please set proper configuration for storage.'),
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
