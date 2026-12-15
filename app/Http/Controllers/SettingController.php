<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\Setting;
use App\Models\Theme;
use App\Models\User;
use App\Models\Utility;
use App\Payments\RetiredGateways;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use \WhichBrowser\Parser;
use App\Mail\TestMail;
use App\Models\Customer;
use App\Models\PixelFields;
use Illuminate\Support\Facades\Cookie;
use App\Models\{Webhook, WhatsappMessage, Plan, Country, State, City};
use App\Models\Tax;
use App\Models\TaxOption;
use App\Models\EmailTemplate;
use App\Models\ApikeySetiings;
use App\Models\ShippingZone;
use App\Models\ShippingMethod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use App\Models\CurrencyRate;
use App\Services\StoreCurrencyConversionService;

use App\Models\OtpIntegration;

class SettingController extends Controller
{


public function saveDeliverySyria(Request $request)
{
    $currentStoreId = getCurrentStore();
    $post = $request->all();

    /* The route carries only `auth` — no permission at all — so any logged-in member of the
       store could post it and rewrite the store's shipping zones, its per-zone costs and the
       owner's Delivery Syria token. `StoreSettingsAccess::permits()` is the decision point the
       other integration handlers already use: operator first (Laratrust refuses the operator on
       its own), then the tenant owner, then `Manage Setting`. */
    $u = auth()->user();

    if (! \App\Services\StoreSettingsAccess::permits($u)) {
        return redirect()->back()->with('error', __('Permission denied.'));
    }

    /* F117. The token box is masked, so a merchant who is only re-syncing the zones posts it
       empty. Resolve the effective token BEFORE the verification call: sending the empty string
       would fail verification against a token that is perfectly valid and still stored. It lives
       on the USER row (`users.deliverysyria_secret`), not in `settings`, so the fallback reads the
       model rather than `Setting` — the same rule, a different store. */
    $token = \App\Support\SecretSetting::resolve($request->delivery_syria_token, $u->deliverysyria_secret);

    // 2. إرسال الطلب إلى الـ API الخارجي
    try {
        $response = Http::post('https://deliverysyria.com/api/secret/cheack', [
            'secret' => $token // القيمة الفعّالة: المُدخلة الآن أو المحفوظة سابقاً
        ]);

     if ($response->successful()) {
    $storeId = getCurrentStore();
    $data = $response->json('data'); // استخراج البيانات من الاستجابة

    foreach ($data as $t) {
    // 1. البحث عن المنطقة بنفس الـ state_id
    $shippingZone = ShippingZone::where('state_id', $t['code'])
        ->where('store_id', $storeId)
        ->first();

    if ($shippingZone) {
        // إذا موجودة: تأكد أن "Delivery Syria" مضافة للعمود دون تكرار
        $methods = explode(',', $shippingZone->shipping_method);
        if (!in_array('Delivery Syria', $methods)) {
            $methods[] = 'Delivery Syria';
            $shippingZone->update(['shipping_method' => implode(',', $methods)]);
        }
    } else {
        // إذا غير موجودة: أنشئ واحدة جديدة
        $shippingZone = ShippingZone::create([
            'zone_name'       => $t['governorate'],
            'country_id'      => '215',
            'state_id'        => $t['code'],
            'shipping_method' => 'Delivery Syria',
            'store_id'        => $storeId,
        ]);
    }

    // 2. تحديث التكلفة (سواء كانت موجودة أو تم إنشاؤها للتو)
    // نستخدم updateOrCreate للتأكد من تعديل السعر فقط إذا وجدت الطريقة
    /*
     * `GAP-262` — THE PLATFORM RECORDS THE KIND OF THE METHOD IT CREATES.
     *
     * This is the one place the application itself writes a `shipping_methods` row, and it has
     * always written the English literal `'Delivery Syria'` as the name. The storefront used to
     * price by comparing that name, which is why a merchant who renamed it — or whose own methods
     * were named in Arabic — lost the weight-based arm (`GAP-262`).
     *
     * `identityFor()` returns `[]` when the identity column is absent, so this `updateOrCreate()`
     * is unchanged against a database that has not run the migration. The LOOKUP keys are
     * deliberately untouched: keying on the identity instead would match a differently-named row
     * and start overwriting its cost, which is a write to a merchant's live configuration.
     */
    ShippingMethod::updateOrCreate(
        [
            'zone_id'     => $shippingZone->id,
            'store_id'    => $storeId,
            'method_name' => 'Delivery Syria'
        ],
        array_merge(
            [
                'cost' => $t['base_cost'], // دائماً يتم تحديث السعر بناءً على الريكويست
            ],
            \App\Support\Shipping\ShippingMethodKind::identityFor(
                \App\Support\Shipping\ShippingMethodKind::DELIVERY_SYRIA
            )
        )
    );
}


$u->deliverysyria_secret = $token;
$u->save();
    
    return redirect()->back()->with('success', __('Delivery Syria data updated successfully.'));
} else {
            // السيرفر رد بخطأ (مثل 404 أو 403)

            return redirect()->back()->with('error', __('Token updated but verification failed.'));
        }
    } catch (\Exception $e) {
        // في حال تعطل سيرفر الـ Ngrok أو مشكلة في الاتصال
        return redirect()->back()->with('error', __('Could not connect to verification server.'));
    }
}

/** Unrouted (no `Route::` declaration names it). Kept in step with saveDeliverySyria so that
 *  routing it later cannot reintroduce either the missing permission check or the F117 erase. */
public function saveDeliverySyria1(Request $request)
{

$u=auth()->user();

if (! \App\Services\StoreSettingsAccess::permits($u)) {
    return redirect()->back()->with('error', __('Permission denied.'));
}

/* F117. The stored token is kept when the masked box posts empty. It lives on the USER row here
   (`users.deliverysyria_secret`), not in `settings`, so the fallback reads the model rather than
   `Setting` — the same rule, a different store. */
$u->deliverysyria_secret = \App\Support\SecretSetting::resolve($request->delivery_syria_token, $u->deliverysyria_secret);
$u->save();
    
    return redirect()->back()->with('success', __('Delivery Syria token updated successfully.'));
}








    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        return view('setting.index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function StorageSettings(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        if (($refusal = \App\Services\PlatformManagedSettings::refusalBack(auth()->user())) !== null) { return $refusal; } // J182: storage is the platform's -- see App\Services\PlatformManagedSettings

        session()->put(['setting_tab' => 'storage_setting']);
        $theme_id = APP_THEME();
        if (isset($request->storage_setting) && $request->storage_setting == 'local') {

            $request->validate(
                [

                    'local_storage_validation' => 'required',
                    'local_storage_max_upload_size' => 'required',
                ]
            );

            $post['storage_setting'] = $request->storage_setting;
            $local_storage_validation = implode(',', $request->local_storage_validation);
            $post['local_storage_validation'] = $local_storage_validation;
            $post['local_storage_max_upload_size'] = $request->local_storage_max_upload_size;
        }

        if (isset($request->storage_setting) && $request->storage_setting == 's3') {
            $request->validate(
                [
                    's3_key' => 'required',
                    /* F117: conditional. The box is masked, so an ordinary save of this panel posts
                       it empty; a flat `required` makes the panel impossible to save without
                       retyping the secret. `required` only while nothing is stored, so first-time
                       setup still demands it. */
                    's3_secret' => $this->secretRule('s3_secret'),
                    's3_region' => 'required',
                    's3_bucket' => 'required',
                    's3_url' => 'required',
                    's3_endpoint' => 'required',
                    's3_max_upload_size' => 'required',
                    's3_storage_validation' => 'required',
                ]
            );

            $post['storage_setting'] = $request->storage_setting;
            $post['s3_key'] = $request->s3_key;
            /* F117: keep the stored key when the masked box posts empty. */
            $post['s3_secret'] = $this->keepStoredSecret('s3_secret', $request->s3_secret);
            $post['s3_region'] = $request->s3_region;
            $post['s3_bucket'] = $request->s3_bucket;
            $post['s3_url'] = $request->s3_url;
            $post['s3_endpoint'] = $request->s3_endpoint;
            $post['s3_max_upload_size'] = $request->s3_max_upload_size;
            $s3_storage_validation = implode(',', $request->s3_storage_validation);
            $post['s3_storage_validation'] = $s3_storage_validation;
        }

        if (isset($request->storage_setting) && $request->storage_setting == 'wasabi') {
            $request->validate(
                [
                    'wasabi_key' => 'required',
                    'wasabi_secret' => $this->secretRule('wasabi_secret'),
                    'wasabi_region' => 'required',
                    'wasabi_bucket' => 'required',
                    'wasabi_url' => 'required',
                    'wasabi_root' => 'required',
                    'wasabi_max_upload_size' => 'required',
                    'wasabi_storage_validation' => 'required',
                ]
            );
            $post['storage_setting'] = $request->storage_setting;
            $post['wasabi_key'] = $request->wasabi_key;
            /* F117: keep the stored key when the masked box posts empty. */
            $post['wasabi_secret'] = $this->keepStoredSecret('wasabi_secret', $request->wasabi_secret);
            $post['wasabi_region'] = $request->wasabi_region;
            $post['wasabi_bucket'] = $request->wasabi_bucket;
            $post['wasabi_url'] = $request->wasabi_url;
            $post['wasabi_root'] = $request->wasabi_root;
            $post['wasabi_max_upload_size'] = $request->wasabi_max_upload_size;
            $wasabi_storage_validation = implode(',', $request->wasabi_storage_validation);
            $post['wasabi_storage_validation'] = $wasabi_storage_validation;
        }

        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        return redirect()->back()->with('success', 'Storage setting successfully updated.');
    }

    public function BusinessSettings(Request $request)
    {

        // P1-SEC-27. This handler writes EVERY posted name into `settings` for the caller's store, and its form is on the Settings
        // screen, which settingForm() already refuses to anyone without `Manage Setting`; the route itself was open to every logged-in
        // user of the store, so the write asks for it too (App\Services\StoreSettingsAccess).
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (($colourRefusal = \App\Support\Branding\StoreColour::refusalFor($request)) !== null) { return $colourRefusal; } session()->put(['setting_tab' => 'brand_setting']); // P1-SEC-80 round 3 (C-1): see StoreColour; ONE line so the line-keyed inventories below do not move
        // Get the authenticated user
        $user = auth()->user();

        $dir = 'uploads/' .getCurrentStore();

        // Get data from the request
        $post = $request->all();

        $SITE_RTL = !isset($request->SITE_RTL) ? 'off' : 'on';
        // Check user type
        if (auth()->user()->type == 'super admin') {
            $dir =  Storage::url('uploads/logo');
            if ($request->logo_dark) {
                $theme_image = $request->logo_dark;
                $fileName = $defaultName = 'logo-dark.png';
                // $fileName = rand(10, 100) . '_' . time() . "_" . $request->logo_dark->getClientOriginalName();
                $path = Utility::upload_file($request, 'logo_dark', $fileName, $dir, []);
                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'logo_dark'];
                    $Setting = Setting::where($where)->first();
                    if (!empty($Setting) && $defaultName != 'logo-dark.png') {
                        $image_path = 'uploads/logo/' . $fileName;
                        if (File::exists($image_path)) {
                            File::delete($image_path);
                        }
                    }
                    $post['logo_dark'] = $path['url'];
                }
            }
            if ($request->logo_light) {
                $theme_image = $request->logo_light;
                $fileName = $defaultName = 'logo-light.png';
                // $fileName = rand(10, 100) . '_' . time() . "_" . $request->logo_light->getClientOriginalName();
                $path = Utility::upload_file($request, 'logo_light', $fileName, $dir, []);

                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'logo_light'];
                    $Setting = Setting::where($where)->first();

                    if (!empty($Setting) && $defaultName != 'logo-light.png') {
                        $image_path = 'uploads/logo/' . $fileName;
                        if (File::exists($image_path)) {
                            File::delete($image_path);
                        }
                    }
                    $post['logo_light'] = $path['url'];
                }
            }

            if ($request->favicon) {
                $theme_image = $request->favicon;
                $fileName = $defaultName = 'favicon.png';
                // $fileName = rand(10, 100) . '_' . time() . "_" . $request->favicon->getClientOriginalName();
                $path = Utility::upload_file($request, 'favicon', $fileName, $dir, []);

                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'favicon'];
                    $Setting = Setting::where($where)->first();

                    if (!empty($Setting) && $defaultName != 'favicon.png') {
                        $image_path = 'uploads/logo/' . $fileName;
                        if (File::exists($image_path)) {
                            File::delete($image_path);
                        }
                    }
                    $post['favicon'] = $path['url'];
                }
            }
        } else {
            $totalImageSize = 0;
            if ($request->hasFile('logo_dark')) {
                $totalImageSize += $request->file('logo_dark')->getSize();
            }
            if ($request->hasFile('logo_light')) {
                $totalImageSize += $request->file('logo_light')->getSize();
            }
            if ($request->hasFile('favicon')) {
                $totalImageSize += $request->file('favicon')->getSize();
            }
            $result = Utility::updateStorageLimit(\Auth::user()->creatorId(), $totalImageSize);
            if ($result != 1) {
                return redirect()->back()->with('error', $result);
            }
            if ($request->logo_dark) {
                $theme_image = $request->logo_dark;
                $defaultName = 'logo-dark.png';
                $fileName = rand(10, 100) . '_' . time() . "_" . $request->logo_dark->getClientOriginalName();
                $path = Utility::upload_file($request, 'logo_dark', $fileName, $dir, []);

                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'logo_dark', 'store_id' => getCurrentStore()];
                    $Setting = Setting::where($where)->first();

                    if (!empty($Setting) && $Setting->value != 'storage/uploads/logo/logo-dark.png') {
                        Utility::changeStorageLimit(\Auth::user()->creatorId(), $Setting->value);
                        // $removePath = Utility::remove_file($Setting->value);
                        // if ($removePath['flag'] == '0') {
                        //     return redirect()->back()->with('error', $removePath['msg']);
                        // }
                    }
                    $post['logo_dark'] = $path['url'];
                }
            }
            if ($request->logo_light) {
                $theme_image = $request->logo_light;
                $defaultName = 'logo-light.png';
                $fileName = rand(10, 100) . '_' . time() . "_" . $request->logo_light->getClientOriginalName();
                $path = Utility::upload_file($request, 'logo_light', $fileName, $dir, []);

                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'logo_light', 'store_id' => getCurrentStore()];
                    $Setting = Setting::where($where)->first();

                    if (!empty($Setting) && $Setting->value != 'storage/uploads/logo/logo-light.png') {
                        Utility::changeStorageLimit(\Auth::user()->creatorId(), $Setting->value);
                        // $removePath = Utility::remove_file($Setting->value);
                        // if ($removePath['flag'] == '0') {
                        //     return redirect()->back()->with('error', $removePath['msg']);
                        // }
                    }
                    $post['logo_light'] = $path['url'];
                }
            }
            if ($request->favicon) {
                $theme_image = $request->favicon;
                $defaultName = 'favicon.png';
                $fileName = rand(10, 100) . '_' . time() . "_" . $request->favicon->getClientOriginalName();
                $path = Utility::upload_file($request, 'favicon', $fileName, $dir, []);

                if ($path['flag'] == '0') {
                    return redirect()->back()->with('error', $path['msg']);
                } else {
                    $where = ['name' => 'favicon', 'store_id' => getCurrentStore()];
                    $Setting = Setting::where($where)->first();

                    if (!empty($Setting) && $Setting->value != 'storage/uploads/logo/favicon.png') {
                        Utility::changeStorageLimit(\Auth::user()->creatorId(), $Setting->value);
                        // $removePath = Utility::remove_file($Setting->value);
                        // if ($removePath['flag'] == '0') {
                        //     return redirect()->back()->with('error', $removePath['msg']);
                        // }
                    }
                    $post['favicon'] = $path['url'];
                }
            }
        }

        $default_language = $request->has('default_language') ? $request->default_language : 'en';
        if (auth()->user()->type == 'super admin') {
            $user = auth()->user();
            $user->default_language = $default_language;
            $user->save();

            $store = getStoreById($user->current_store);
            $store->default_language = $default_language;
            $store->save();
        } else {
            $user = auth()->user();
            $user->default_language = $default_language;
            $user->save();

            $store = getStoreById($user->current_store);
            $store->default_language = $default_language;
            $store->save();
        }

        /*
         * GAP-289 — EVERY SWITCH OF THIS PANEL IS NOW RESOLVED FROM THE SET THE PRINCIPAL WAS
         * ACTUALLY SHOWN, and the eight per-name defaults that stood here -- six `$request->has()`
         * ternaries and two `isset()` blocks -- are the one table in
         * App\Support\Settings\PanelSwitchAuthority.
         *
         * P03-C-02's reasoning for writing a default AT ALL is unchanged and is kept in that
         * class: an unchecked `<x-ss.switch>` posts NOTHING, so a handler that writes only what it
         * receives can never turn a flag back off -- the row keeps its last value and the
         * principal's second decision is silently discarded.
         *
         * WHAT WAS WRONG WAS THE SET, NOT THE DEFAULT. `brand_setting.blade.php` draws Enable
         * Taxes only for the tenant owner and the four platform flags only for the operator, while
         * this handler defaulted all eight for EVERY saver, five of them controls that saver may
         * never have been shown -- so a staff member holding
         * `Manage Setting` who opened Brand to change the footer text switched TAXES OFF for the
         * whole store. withheld() also drops a declared name the principal was not shown, so the
         * same flag cannot be reached by posting it by hand either.
         */
        /*
         * Six other handlers in this file drop these two and this one did not, so every save of the
         * Brand panel wrote a `_token` row into `settings` for the store. Nothing reads it;
         * `StoreSettingsAccess` keeps its own list of the request keys that are not settings for
         * exactly this reason. Found while censusing this handler for GAP-289.
         */
        unset($post['_token'], $post['_method']);

        $post = \App\Support\Settings\PanelSwitchAuthority::withheld(
            \App\Support\Settings\PanelSwitchAuthority::BRAND,
            $post,
            $user
        );
        $post = array_merge($post, \App\Support\Settings\PanelSwitchAuthority::resolve(
            \App\Support\Settings\PanelSwitchAuthority::BRAND,
            $request,
            $user
        ));

        if (isset($request->color) && $request->color_flag == 'false') {
            $post['color'] = $request->color;
        } elseif (isset($request->custom_color) && $request->color_flag == 'true') {
            $post['custom_color'] = $request->custom_color;
            $post['color'] = $request->custom_color;
        }
        // else
        // {
        //     $post['color'] = $request->custom_color;
        // }
        unset($post['default_language']);
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }
        // }
        return redirect()->back()->with('success', __('Brand setting successfully updated.'));
    }

    public function saveEmailSettings(Request $request)
    {
        session()->put(['setting_tab' => 'email_setting']);
        // P1-SEC-18 F5. Overwrites the SMTP credentials; see settingForm().
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        // Validate the incoming request data
        $validator = \Validator::make(
            $request->all(),
            [
                'mail_driver' => 'required|string|max:50',
                'mail_host' => 'required|string|max:50',
                'mail_port' => 'required|string|max:50',
                'mail_username' => 'required|string|max:50',
                /* F117: conditional. The box is masked, so an ordinary save of this panel posts
                   it empty; a flat `required` makes the panel impossible to save without
                   retyping the secret. `required` only while nothing is stored, so first-time
                   setup still demands it. */
                'mail_password' => $this->secretRule('MAIL_PASSWORD', 'string|max:50'),
                'mail_encryption' => 'required|string|max:50',
                'mail_from_address' => 'required|string|max:50',
                'mail_from_name' => 'required|string|max:50',
            ]
        );

        // If validation fails, redirect back with the first error message
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }

        // Prepare data for database insertion/update
        $post['email_setting'] = $request->email_setting ?? 'SMTP';
        $post['MAIL_DRIVER'] = $request->mail_driver ?? "";
        $post['MAIL_HOST'] = $request->mail_host ?? "";
        $post['MAIL_PORT'] = $request->mail_port?? "";
        $post['MAIL_USERNAME'] = $request->mail_username ?? "";
        /* F117: the field posts as `mail_password` and is STORED as `MAIL_PASSWORD`, so the
           stored value is looked up under the storage name. Keying it on the field name would
           read nothing, resolve to '', and silently restore the erase this fix prevents. */
        $post['MAIL_PASSWORD'] = $this->keepStoredSecret('MAIL_PASSWORD', $request->mail_password);
        $post['MAIL_ENCRYPTION'] = $request->mail_encryption ?? "";
        $post['MAIL_FROM_NAME'] = $request->mail_from_name?? "";
        $post['MAIL_FROM_ADDRESS'] = $request->mail_from_address ?? "";

        $settingQuery = Setting::query();
        // Iterate over the data and insert/update in the 'settings' table
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        // Redirect back with success message
        return redirect()->back()->with('success', __('Setting successfully updated.'));
    }

    public function TestMail(Request $request)
    {
        /* The modal is the door to the send handlers gated below; refusing here too keeps an
           unprivileged user from being handed the store's settings array at all. */
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            abort(403);
        }

        $email_setting = $request->all();
        $settings = Setting::where('store_id', getCurrentStore())->pluck('value', 'name')->toArray();
        $user = auth()->user();

        $data = [];
        $data['mail_driver'] = $request->mail_driver;
        $data['mail_host'] = $request->mail_host;
        $data['mail_port'] = $request->mail_port;
        $data['mail_username'] = $request->mail_username;
        /*
         * F117. NO `mail_password` HERE. The test-mail modal put it in a HIDDEN INPUT, so the
         * stored SMTP password sat in the DOM of anyone who opened "send a test mail" — a hidden
         * field is hidden from the layout, not from the reader. The send handler resolves it
         * instead: what the merchant typed if they typed one, otherwise the stored value, which
         * keeps "test the password I just entered" working without ever publishing the saved one.
         */
        $data['mail_encryption'] = $request->mail_encryption;
        $data['mail_from_address'] = $request->mail_from_address;
        $data['mail_from_name'] = $request->mail_from_name;

        return view('setting.test_mail', compact('email_setting', 'settings', 'data'));
    }

    public function testSendMail(Request $request)
    {
        session()->put(['setting_tab' => 'email_setting']);

        /* P1-SEC-18 F5, re-closed. This handler now substitutes the STORED credential when the
           masked box posts blank, which turns an ungated test-send into a way to make the server
           authenticate to a caller-chosen host with the merchant's saved secret. The read side
           (settingForm) has always refused anyone failing permits(); the send side has to as
           well, or the masking hands the credential to exactly the principal the tab refuses.
           JSON with is_success:false, not a 403 — that is this handler's existing failure shape
           and the only one its caller understands. */
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return response()->json(['is_success' => false, 'message' => __('Permission denied.')]);
        }

        $validator = \Validator::make(
            $request->all(),
            [
                'mail_driver' => 'required',
                'mail_host' => 'required',
                'mail_port' => 'required',
                'mail_username' => 'required',
                /* F117: conditional. The modal no longer carries the stored password, so an
                   ordinary test-send posts this box empty and a flat `required` would make the
                   test button unusable for everyone who has a password saved. */
                'mail_password' => $this->secretRule('MAIL_PASSWORD', 'string'),
                'mail_from_address' => 'required',
                'mail_from_name' => 'required',
                'email' => 'required|email',
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();

            return response()->json(
                [
                    'is_success' => false,
                    'message' => implode(' ', $messages->all()),
                ]
            );
        }

        /*
         * Resolve the password before anything reads it off the request: `SetConfigEmail()` and
         * `TestMail` both take the whole request, so merging is what keeps them untouched.
         * Typed wins, stored is the fallback, and the stored one never went to the browser.
         */
        $request->merge([
            'mail_password' => \App\Support\SecretSetting::resolve(
                $request->mail_password,
                Setting::where('store_id', getCurrentStore())->where('name', 'MAIL_PASSWORD')->value('value')
            ),
        ]);

        try {
            SetConfigEmail($request);

            Mail::to($request->email)->send(new TestMail($request));

            return response()->json(
                [
                    'is_success' => true,
                    'message' => __('Email send Successfully'),
                ]
            );
        } catch (\Exception $e) {
            return response()->json(
                [
                    'is_success' => false,
                    'message' => $e->getMessage(),
                ]
            );
        }
    }

    public function CookieSettings(Request $request)
    {

        // P1-SEC-27. This handler writes EVERY posted name into `settings` for the caller's store, and its form is on the Settings
        // screen, which settingForm() already refuses to anyone without `Manage Setting`; the route itself was open to every logged-in
        // user of the store, so the write asks for it too (App\Services\StoreSettingsAccess).
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'cookie_setting']);
        $validator = \Validator::make(
            $request->all(),
            [
                'cookie_title'                  => 'required',
                'cookie_description'            => 'required',
                'strictly_cookie_title'         => 'required',
                'strictly_cookie_description'   => 'required',
                'more_information_title'        => 'required',
                'contactus_url'                 => 'required',
            ]
        );
        $post = $request->all();
        unset($post['_token']);

        $post['enable_cookie'] = isset($request->enable_cookie) ? 'on' : 'off';
        $post['cookie_logging'] = isset($request->cookie_logging) ? 'on' : 'off';

        if ($post['enable_cookie'] == 'on') {
            $post['cookie_title']                   = $request->cookie_title;
            $post['cookie_description']             = $request->cookie_description;
            $post['strictly_cookie_title']          = $request->strictly_cookie_title;
            $post['strictly_cookie_description']    = $request->strictly_cookie_description;
            $post['more_information_title']         = $request->more_information_title;
            $post['contactus_url']                  = $request->contactus_url;
        }
        $settings = Utility::cookies();
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        return redirect()->back()->with('success', 'Cookie setting successfully saved.');
    }

    public function CookieConsent(Request $request)
    {
        $settings = Utility::Setting();
        if (isset($settings['enable_cookie']) && isset($settings['cookie_logging']) && $settings['enable_cookie'] == "on" && $settings['cookie_logging'] == "on") {
            $whichbrowser = new \WhichBrowser\Parser($_SERVER['HTTP_USER_AGENT']);
            // Generate new CSV line
            $browser_name = $whichbrowser->browser->name ?? null;
            $os_name = $whichbrowser->os->name ?? null;
            $browser_language = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? mb_substr($_SERVER['HTTP_ACCEPT_LANGUAGE'], 0, 2) : null;
            $device_type = Utility::get_device_type($_SERVER['HTTP_USER_AGENT']);

            $ip = $_SERVER['REMOTE_ADDR'];
            $query = @unserialize(file_get_contents('http://ip-api.com/php/'.$ip), ['allowed_classes' => false]);
            $date = (new \DateTime())->format('Y-m-d');
            $time = (new \DateTime())->format('H:i:s') . ' UTC';

            $new_line = implode(',', [
                $ip,
                $date,
                $time,
                json_encode($request['cookie']),
                $device_type,
                $browser_language,
                $browser_name,
                $os_name,
                isset($query['country']) ? $query['country'] : '-',
                isset($query['region']) ? $query['region'] : '-',
                isset($query['regionName']) ? $query['regionName'] : '-',
                isset($query['city']) ? $query['city'] : '-',
                isset($query['zip']) ? $query['zip'] : '-',
                isset($query['lat']) ? $query['lat'] : '-',
                isset($query['lon']) ? $query['lon'] : '-'
            ]);

            if (!file_exists(storage_path() . '/uploads/sample/cookie_data.csv')) {
                $first_line = 'IP,Date,Time,Accepted cookies,Device type,Browser language,Browser name,OS Name,Country,Region,RegionName,City,Zipcode,Lat,Lon';
                file_put_contents(storage_path() . '/uploads/sample/cookie_data.csv', $first_line . PHP_EOL, FILE_APPEND | LOCK_EX);
            }
            file_put_contents(storage_path() . '/uploads/sample/cookie_data.csv', $new_line . PHP_EOL, FILE_APPEND | LOCK_EX);

            return response()->json('success');
        } else {
            return response()->json('error');
        }
    }

    public function RecaptchaSetting(Request $request)
    {
        session()->put(['setting_tab' => 'recaptcha_setting']);
        if (\Auth::user()->type == 'super admin') {
            $user = Auth::user();
            /*
             * F117. THE SECRET'S RULE IS CONDITIONAL and the secret itself is kept when the box
             * posts empty. Once the input stops carrying the value, an ordinary save of the site
             * key — or of the module toggle — posts the secret box EMPTY, so a flat `required`
             * would make this panel impossible to save and the unconditional assignment below
             * would overwrite a live secret with ''.
             *
             * Note the NAME CHANGE across the boundary: the field posts as
             * `google_recaptcha_secret` and is stored as `NOCAPTCHA_SECRET`, so the stored value
             * must be looked up under the STORAGE name, not the field name. Getting that wrong
             * would read nothing, resolve to '', and silently restore the erase.
             */
            $storedRecaptchaSecret = Setting::where('store_id', getCurrentStore())
                ->where('name', 'NOCAPTCHA_SECRET')
                ->value('value');

            $rules = [];
            $rules['google_recaptcha_key']      = 'required|string|max:50';
            $rules['google_recaptcha_secret']   = \App\Support\SecretSetting::isSet($storedRecaptchaSecret)
                ? 'nullable|string|max:50'
                : 'required|string|max:50';
            $validator = \Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return redirect()->back()->with('error', $validator->getMessageBag()->first());
            }
            $data_recaptcha = [
                'RECAPTCHA_MODULE'  => (isset($request->recaptcha_module)  ? 'yes' : 'no') ?? 'no',
                'NOCAPTCHA_SITEKEY' => $request->google_recaptcha_key,
                'NOCAPTCHA_SECRET'  => \App\Support\SecretSetting::resolve($request->google_recaptcha_secret, $storedRecaptchaSecret),
                'NOCAPTCHA_VERSON'  => $request->google_recaptcha_version ?? 'v2',
            ];

            $settingQuery = Setting::query();
            foreach ($data_recaptcha as $key => $data) {
                $status = (clone $settingQuery)->updateOrCreate(
                    [
                        'name' => $key,

                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => $data,
                        'name'          => $key,
                        
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
            }

            if (isset($status)) {
                return redirect()->back()->with('success', __('Recaptcha Settings updated successfully'));
            } else {
                return redirect()->back()->with('error', __('Something is wrong'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function ChatgptSettings(Request $request)
    {
        session()->put(['setting_tab' => 'chatgpt_setting']);
        if (auth()->user()->type == 'super admin') {
            /* F117. The key boxes no longer carry their stored value, so the posted VALUE can no
               longer be the row's identity. Each saved row posts under `api_key[e<id>]`; a row the
               add-button JS cloned posts under the bare `api_key[]` and arrives with an integer
               key. A blank existing row means KEEP, not delete.

               WHY THE OLD SYNC COULD NOT CARRY A MASKED BOX, measured rather than assumed. It was
               `updateOrCreate(['key' => $posted])` then `whereNotIn('key', $posted)->delete()`,
               so a box that posts nothing identifies nothing. `ConvertEmptyStringsToNull` turns a
               blank box into NULL before the handler sees it, and `whereNotIn('key', [null])` is
               SQL three-valued logic: it matches no row, so the list silently stops reconciling
               the moment ANY box is blank — the removed rows just stay. Fill every box and the
               opposite happens: the delete had no `created_by` predicate, so it removed every
               OTHER operator's keys. (Both executed against the legacy code: the delete returns
               2 of 2 rows for a filled post, 0 for a blank one.)

               So the delete is now scoped to this operator's own rows. That is forced by the
               masking, not a separate widening: the form lists only the caller's rows, so an
               unscoped delete would wipe everyone else's on the first save. `created_by` is
               already the identity AITemplateController reads these by. */
            $owner = auth()->user()->id;
            $submitted = $request->input('api_key', []);
            $submitted = is_array($submitted) ? $submitted : [];
            $keptIds = [];

            foreach ($submitted as $formKey => $data) {
                $data = is_string($data) ? trim($data) : '';

                if (is_string($formKey) && preg_match('/^e(\d+)$/', $formKey, $m)) {
                    /* An existing row. Never resolve it from the request: load it by id AND owner,
                       so a forged `api_key[e<someone-elses-id>]` reaches nothing. */
                    $row = ApikeySetiings::where('created_by', $owner)->find((int) $m[1]);
                    if (! $row) {
                        continue;
                    }
                    if ($data !== '') {
                        $row->key = $data;
                        $row->save();
                    }
                    $keptIds[] = $row->id;
                    continue;
                }

                if ($data !== '') {
                    $row = ApikeySetiings::firstOrCreate(['key' => $data, 'created_by' => $owner]);
                    $keptIds[] = $row->id;
                }
            }

            ApikeySetiings::where('created_by', $owner)
                ->when($keptIds !== [], fn ($q) => $q->whereNotIn('id', $keptIds))
                ->delete();

            if (!empty($request->chat_gpt_model)) {
                $post = [];
                $post['chat_gpt_model'] = $request->chat_gpt_model;
                unset($post['_token']);
                $settingQuery = Setting::query();
                foreach ($post as $key => $data) {
                    (clone $settingQuery)->updateOrCreate(
                        [
                            'name' => $key,
    
                            'store_id' => getCurrentStore()
                        ],
                        [
                            'value'         => $data,
                            'name'          => $key,
                            
                            'store_id'      => getCurrentStore(),
                            'created_by'    => auth()->user()->id,
                        ]
                    );
                }
            }
            return redirect()->back()->with('success', __('Chatgpykey successfully saved.'));
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function CustomizeSetting(Request $request)
    {

        // P1-SEC-27. This handler writes EVERY posted name into `settings` for the caller's store, and its form is on the Settings
        // screen, which settingForm() already refuses to anyone without `Manage Setting`; the route itself was open to every logged-in
        // user of the store, so the write asks for it too (App\Services\StoreSettingsAccess).
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'style_setting']);
        $post = $request->all();
        unset($post['_token']);
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        return redirect()->back()->with('success', 'Customize Css successfully updated.');
    }

    public function LoyalityProgramSettings(Request $request)
    {
        // P1-SEC-27. The web twin of Api\DashboardController::LoyalitySetting, which asks the same question; the reward point decides
        // what a shopper's points are worth.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        session()->put(['setting_tab' => 'loyality_pro_setting']);
        $theme_id = !empty(APP_THEME()) ? APP_THEME() : APP_THEME();

        $loyality_program_enabled = !empty($request->loyality_program_enabled) ? $request->loyality_program_enabled : 'off';
        $reward_point = !empty($request->reward_point) ? $request->reward_point : 0;

        $post['loyality_program_enabled'] = $loyality_program_enabled;
        $post['reward_point'] = $reward_point;
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            $status = (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        if (isset($status)) {
            return redirect()->back()->with('success', __('Settings updated successfully'));
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    public function WoocommerceSettings(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'woocom_setting']);
        $theme_id = !empty(APP_THEME()) ? APP_THEME() : '';

        $post['woocommerce_setting_enabled'] = $request->woocommerce_setting_enabled;
        if (isset($request->woocommerce_setting_enabled) && $request->woocommerce_setting_enabled == 'on') {
            $validator = \Validator::make(
                $request->all(),
                [
                    // P1-SEC-06. `required|string` accepted anything, and the value is interpolated into
                    // the importers' outbound base address, so it had to be judged somewhere. It IS judged
                    // at the read (ImportStoreUrl::woocommerceBase, which fails closed), and this is the
                    // layer that gives the merchant a readable reason instead of a failed import.
                    'woocommerce_store_url' => ['required', 'string', 'max:255', function ($attribute, $value, $fail) {
                        // SYNTAX ONLY, no DNS -- see ImportStoreUrl::isWellFormedWoocommerceBase for why
                        // a write-time resolution is both an availability regression and a TOCTOU check
                        // that buys nothing. The address itself is judged immediately before each fetch.
                        if (! \App\Services\ImportStoreUrl::isWellFormedWoocommerceBase($value)) {
                            $fail(__('The WooCommerce store URL must be an http or https address with no credentials in it.'));
                        }
                    }],
                    'woocommerce_consumer_key' => 'required|string',
                    /* F117: conditional, because a masked box posts empty on every ordinary save — a flat
                       `required` would make the panel impossible to save once the input stops
                       carrying the value. Required only when nothing is stored yet. */
                    'woocommerce_consumer_secret' => $this->secretRule('woocommerce_consumer_secret'),
                ]
            );
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
        }


        $post['woocommerce_store_url'] = $request->woocommerce_store_url;
        $post['woocommerce_consumer_key'] = $request->woocommerce_consumer_key;
        /* F117: keep the stored credential when the masked box posts empty. */
        $post['woocommerce_consumer_secret'] = $this->keepStoredSecret('woocommerce_consumer_secret', $request->woocommerce_consumer_secret);
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            $status = (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        if (isset($status)) {
            return redirect()->back()->with('success', __('Woocommerce setting successfully updated.'));
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    public function shopifySettings(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'shopify_setting']);
        $theme_id = !empty(APP_THEME()) ? APP_THEME() : '';

        $post['shopify_setting_enabled'] = $request->shopify_setting_enabled;
        if (isset($request->shopify_setting_enabled) && $request->shopify_setting_enabled == 'on') {
            $validator = \Validator::make(
                $request->all(),
                [
                    // P1-SEC-06. This field is a shop NAME -- one DNS label -- and `required|string` let a
                    // value like `169.254.169.254#` be stored, which ends the host and comments the
                    // `.myshopify.com` suffix out of the thirteen URLs built from it. Judged at the read
                    // too (ImportStoreUrl::shopifyLabel, which fails closed); this layer is the readable
                    // refusal.
                    'shopify_store_url' => ['required', 'string', 'max:63', function ($attribute, $value, $fail) {
                        if (! \App\Services\ImportStoreUrl::isValidShopifyLabel($value)) {
                            $fail(__('The Shopify store name must be the shop name only -- letters, digits and hyphens, with no dots, scheme or slashes.'));
                        }
                    }],
                    /* F117: conditional, because a masked box posts empty on every ordinary save — a flat
                       `required` would make the panel impossible to save once the input stops
                       carrying the value. Required only when nothing is stored yet. */
                    'shopify_access_token' => $this->secretRule('shopify_access_token'),
                ]
            );
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
        }


        $post['shopify_store_url'] = $request->shopify_store_url;
        /* F117: keep the stored credential when the masked box posts empty. */
        $post['shopify_access_token'] = $this->keepStoredSecret('shopify_access_token', $request->shopify_access_token);
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            $status = (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }

        if (isset($status)) {
            return redirect()->back()->with('success', __('Shopify setting successfully updated.'));
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    public function SystemSettings(Request $request)
    {

        // P1-SEC-27. This handler writes EVERY posted name into `settings` for the caller's store, and its form is on the Settings
        // screen, which settingForm() already refuses to anyone without `Manage Setting`; the route itself was open to every logged-in
        // user of the store, so the write asks for it too (App\Services\StoreSettingsAccess).
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'system_setting']);
        // Get the authenticated user
        $user = auth()->user();

        // Get the theme ID and directory
        $theme_id = APP_THEME();
        $default_language = $request->has('default_language') ? $request->default_language : 'en';
        if (auth()->user()->type == 'super admin') {
            $user = auth()->user();
            $user->default_language = $default_language;
            $user->save();

            $store = getStoreById($user->current_store);
            $store->default_language = $default_language;
            $store->save();
        } else {
            $user = auth()->user();
            $user->default_language = $default_language;
            $user->save();

            $store = getStoreById($user->current_store);
            $store->default_language = $default_language;
            $store->save();
        }
        if (!empty($request->currency_format) || !empty($request->defult_currancy) || !empty($request->default_language) || !empty($request->site_currency_symbol_position) || !empty($request->site_date_format) || !empty($request->site_time_format)) {
            $post = $request->all();
            unset($post['_token']);
            $settingQuery = Setting::query();
            foreach ($post as $key => $data) {
                $status = (clone $settingQuery)->updateOrCreate(
                    [
                        'name' => $key,

                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => $data,
                        'name'          => $key,
                        
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
            }

            if (isset($status)) {
                return redirect()->back()->with('success', __('System setting successfully updated.'));
            } else {
                return redirect()->back()->with('error', __('Something is wrong'));
            }
        }
    }

    public function customMassage(Request $request, $slug = null)
    {
        // P1-SEC-27 (fourth pass). The tenth writer on the Settings screen, and the one that had NO check at all: its only live
        // route is the storefront declaration at routes/customer.php:188, inside a group carrying just [ActiveTheme, themelanguage].
        // Not an anonymous write only because `Auth::user()->id` below read a property on null first; the exposure was that ANY
        // authenticated web user -- staff holding no Settings permission included -- could overwrite their own store's template.
        // Same decision point and same refusal as the nine siblings, and `permits(null)` is false, so this one expression refuses
        // the anonymous caller too. See CustomMassageAuthorizationTest for why the gate is here rather than on the route.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        session()->put(['setting_tab' => 'whatsapp_msg_setting']);
        $validator = \Validator::make(
            $request->all(),
            [
                'whatsapp_content' => 'required',
                'whatsapp_item_variable' => 'required',
            ]
        );

        if ($validator->fails()) {
            $messages = $validator->getMessageBag();

            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }
        $post['whatsapp_item_variable'] = $request->whatsapp_item_variable;
        $post['whatsapp_content'] = $request->whatsapp_content;

        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {

            $status = (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => Auth::user()->id,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]
            );
        }
        if (isset($status)) {
            return redirect()->back()->with('success', __('Whatsapp setting successfully updated.'));
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    public function StockSettings(Request $request)
    {
        // P1-SEC-27 (third review). A tab of the Settings screen, which settingForm() refuses to a user without `Manage Setting`;
        // its POST target had no check at all.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
        session()->put(['setting_tab' => 'stock_setting']);
        $theme_id = !empty(APP_THEME()) ? APP_THEME() : '';

        /*
         * GAP-289 — THIS PANEL COULD NOT BE SAVED AT ALL BY A STAFF MEMBER THE ROUTE ADMITS, and
         * the two halves of the reason were in different files. `stock_setting.blade.php` wraps
         * BOTH the Enable Stock Management switch AND the two `notification[]` checkboxes in a
         * block drawn only for the tenant owner, while the rule below asked `notification` of
         * everyone -- and unchecked checkboxes post nothing. So a staff member holding
         * `Manage Setting` saw the two threshold fields and a Save button that answered "The
         * notification field is required." every time, and the thresholds were not stored either,
         * because the refusal returns before the write.
         *
         * The owner's own panel is unchanged: GAP-060 WS5 put that rule there deliberately (an
         * empty set is a request to turn the alerts off and is NOT the same decision as the stored
         * set, so the panel says so rather than guessing), and the hint on the fieldset promises
         * exactly this behaviour. It is now asked of the principal who is shown the boxes.
         */
        $authority = \App\Support\Settings\PanelSwitchAuthority::class;
        $showsNotification = $authority::shows($authority::STOCK, 'notification', auth()->user());

        $rules = [
            'low_stock_threshold' => 'required',
            'out_of_stock_threshold' => 'required',
        ];
        /*
         * GAP-387 -- THE SHAPE, NOT MERELY THE PRESENCE.
         *
         * This rule was a bare `required`, which answers "did they send something" and nothing
         * about WHAT. `json_encode($request->input('notification'))` below then stored whatever
         * arrived: `notification=abc` became the string `'"abc"'`, a row that IS present, so
         * `GAP-380`'s `?? '[]'` guard at the ten readers never fired. Each reader then ran
         * `in_array('enable_low_stock', json_decode('"abc"'))` -- `json_decode` hands back the
         * string `'abc'`, `in_array()` raises a **TypeError**, and a TypeError is an `Error`,
         * not an `Exception`, so no `catch (\Exception)` on the order path catches it. Measured
         * through this endpoint and a real COD sale: **HTTP 500, 0 `orders` rows, the unit gone
         * from `product_stock`, the basket still in the browser** -- a merchant 500ing their own
         * checkout and losing the stock, exactly `GAP-380`'s end state, inside `GAP-386`'s
         * uncompensated window. `'{}'` and `'5'` did it too.
         *
         * `required|array` ALONE IS NOT ENOUGH, and that is measured rather than reasoned:
         * `notification[a]=x` IS an array, and `json_encode(['a' => 'x'])` is `'{"a":"x"}'`,
         * which decodes to a `stdClass` -- `!empty($object)` is true and the TypeError is back.
         * So the predicate asks for a LIST OF STRINGS, which is the only thing the two
         * `notification[]` checkboxes of `setting/stock_setting.blade.php` can post.
         *
         * IT IS A SHAPE RULE AND DELIBERATELY NOT A VOCABULARY RULE. No `in:enable_low_stock,
         * enable_out_of_stock`: the readers are correct for any list of strings, `GAP-387`'s own
         * remedy says the writer is what needs fixing, and narrowing which tokens a merchant may
         * store would be a new policy rather than this defect's repair.
         *
         * THE PREDICATE LIVES WITH THE READERS, NOT HERE. `StockNotificationSettings` is the one
         * accessor the order writers now decode this key through, so the shape this panel
         * accepts and the shape they can use are the same statement rather than two that have to
         * be kept in step -- `CLAUDE.md` §3 on what a second copy of a defensive read costs, and
         * `GAP-388` is that cost already paid on the neighbouring key.
         *
         * Stores that already hold a bad shape are NOT rewritten: this rule cannot reach them,
         * and the accessor reads an unusable shape as the platform's own declared `[]` instead.
         */
        /* The authority gate below is GAP-289's and is mutated by
           tests/Support/bin/mutate-gap289-panel-switch-authority.py, whose anchor is this
           line plus the one after it -- which is why the note above sits OUTSIDE the `if`
           rather than inside it. A 40-line docblock between them took that anchor to zero
           matches, and the harness SKIPS an anchor it cannot find rather than failing, so
           the mutation would have gone on reporting nothing. CLAUDE.md 3 records four
           harnesses that were on a roster and asserting nothing for exactly this reason. */
        if ($showsNotification) {
            $rules['notification'] = [
                'required',
                'array',
                function ($attribute, $value, $fail) {
                    if (! \App\Support\Settings\StockNotificationSettings::isStorableNotificationShape($value)) {
                        $fail(__('The notification field must be a list of notification names.'));
                    }
                },
            ];
        }

        $validator = \Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }

        $post['low_stock_threshold'] = $request->low_stock_threshold;
        $post['out_of_stock_threshold'] = $request->out_of_stock_threshold;
        $post = array_merge($post, $authority::resolve($authority::STOCK, $request, auth()->user()));
        if ($showsNotification) {
            $post['notification'] = json_encode($request->input('notification'));
        }
        foreach ($post as $key => $data) {
            // P1-PLT-07: addressed by (name, store), not by the saving user -- with `created_by` in the match key a staff save
            // inserted a second row for the same name in the same store instead of updating the owner's. Ownership is settled by
            // App\Services\SettingOwnership, and putForStore() lands on the row the readers serve rather than on the oldest one
            // updateOrCreate would find; its docblock carries the measurement.
            $status = Setting::putForStore($key, $data, getCurrentStore(), auth()->user()->id);
        }
        if (isset($status)) {
            return redirect()->back()->with('success', __('Stock setting successfully updated.'));
        } else {
            return redirect()->back()->with('error', __('Something is wrong'));
        }
    }

    /**
     * `CUST-005` / owner question `J19` — WHO MAY REVIEW A PRODUCT IN THIS STORE.
     *
     * One switch, written exactly as `StockSettings()` writes `stock_management`, and for the same
     * reasons at each step:
     *
     *   - **The permission check is first and it is `StoreSettingsAccess::permits()`.** `P1-SEC-27`
     *     records what this family cost without it: `settingForm()` refused a user without
     *     `Manage Setting` while the POST target it renders had no check at all, so a merchant's
     *     staff reached every tab by URL. There is no super-admin bypass in this codebase
     *     (`CLAUDE.md` §1) and that helper is where the operator-first ordering lives, so this must
     *     not be rewritten as an `isAbleTo()` call.
     *   - **A refusal is a redirect with an error, never a 401**, because the shipped Flutter app
     *     forces a logout on any 401 — the rule the sibling handlers all state.
     *   - **`Setting::putForStore()`, not `updateOrCreate()`.** `P1-PLT-07`: with `created_by` in
     *     the match key a staff save inserted a SECOND row for the same name in the same store
     *     instead of updating the owner's, and the readers then served whichever row came first.
     *     `ReviewEligibility::requiresPurchase()` reads the (name, store) pair, so it has to be
     *     written as the same pair.
     *   - **An unchecked switch posts nothing**, so the absent key is written as the explicit
     *     string `off` rather than left alone. Without that the merchant could turn the gate on and
     *     never turn it off again: `off` and "no row" mean the same thing to the reader, but only a
     *     write can change a row that already says `on`. This is the one clause of
     *     `StockSettings()`'s shape that is load-bearing here rather than copied.
     *
     * NO VALIDATOR, DELIBERATELY. `StockSettings()` validates three fields and `GAP-060` records
     * what that cost when one of them was an unchecked checkbox: the whole panel refused to save
     * and took two unrelated figures down with it. This panel's only input is a switch whose two
     * states are both meaningful, so there is nothing a browser can post that needs refusing, and
     * the value stored is this handler's own literal rather than the request's.
     */
    public function ReviewSettings(Request $request)
    {
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'review_setting']);

        $value = $request->has(\App\Support\Commerce\ReviewEligibility::SETTING)
            ? \App\Support\Commerce\ReviewEligibility::ON
            : \App\Support\Commerce\ReviewEligibility::OFF;

        $status = Setting::putForStore(
            \App\Support\Commerce\ReviewEligibility::SETTING,
            $value,
            getCurrentStore(),
            auth()->user()->id
        );

        if (isset($status)) {
            return redirect()->back()->with('success', __('Review setting successfully updated.'));
        }

        return redirect()->back()->with('error', __('Something is wrong'));
    }

    public function WhatsappSettings(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'whatsapp_setting']);
        $theme_id = !empty(APP_THEME()) ? APP_THEME() : '';

        $post['whatsapp_setting_enabled'] = $request->whatsapp_setting_enabled;
        if (isset($request->whatsapp_setting_enabled) && $request->whatsapp_setting_enabled == 'on') {
            $validator = \Validator::make(
                $request->all(),
                [
                    'whatsapp_contact_number' => ['required', 'regex:/^\+[1-9]\d{1,14}$/'],
                ]
            );
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
        }


        $post['whatsapp_contact_number'] = $request->whatsapp_contact_number;

        if ($request->whatsapp_setting_enabled == 'off') {
            $post['whatsapp_contact_number'] = '';
        }

        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            $status = (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }
        return redirect()->back()->with('success', 'Whatsapp setting successfully updated.');
    }

    /**
     * Turn one WhatsApp notification on or off. GAP-526.
     *
     * THIS ANSWERED HTTP 500 FOR EVERY TOGGLE A MERCHANT MADE, and the cause was a client sending
     * something the server could not read -- the same shape as GAP-524 and GAP-525.
     * `whatsapp_notify_setting.blade.php` renders `id="whatsapp-notify-{id}"` (prefixed, because a
     * bare numeric id is not a usable `for` target and would not be unique on that panel) and
     * `setting/index.blade.php` sent `$(this).attr('id')`. So `->first()` was null on every request
     * and the next line assigned to it. The client now sends `data-notification-id`, which is the
     * row id and says so; this handler is hardened independently, because fixing only the client
     * would leave the crash reachable by anyone who can call what is a GET route.
     *
     * THREE THINGS IT NOW DOES THAT IT DID NOT:
     *
     *   - **THE ID IS VALIDATED, NOT COERCED.** `where('id', 'whatsapp-notify-5')` is a string
     *     compared with an integer column: SQLite returns nothing, and **MySQL casts the string**,
     *     so `'5abc'` is read as 5 and matches a row the caller did not name. `CLAUDE.md` records
     *     that SQLite's affinity hides exactly this class of defect, and `CategoryController::
     *     resolveParentId()` refuses a non-digit id for the same reason. So does this.
     *   - **THE STORE IS NAMED.** `WhatsappMessage` uses `HasFactory, Cachable` and nothing else --
     *     no `BelongsToStore` -- and it is absent from `config/tenancy.php`'s `scoped_models`, so it
     *     adds NO predicate for any principal. `user_id` was the only narrowing, and MEASURED: a
     *     merchant could flip a notification belonging to ANOTHER OF THEIR OWN STORES from this
     *     store's panel. An unresolved tenant is treated as outside, because `StoreScope` fails
     *     open on a null tenant and this predicate must not inherit that.
     *   - **A MISS IS A REFUSAL, NOT A CRASH**, and it carries a message, because the page's own
     *     `$.ajax` has no `error` callback at all: a non-2xx answered nothing on screen.
     *
     * The authorization test is left exactly as it was. Who may change a store's messaging is not
     * this change's question, and `WhatsappNotificationToggleTest` pins that a staff user and a
     * guest are still refused.
     */
    public function whatsapp_notification(Request $request)
    {
        session()->put(['setting_tab' => 'whatsapp_notify_setting']);
        $usr = auth()->user();

        if ($usr->type == 'super admin' || $usr->type == 'admin') {
            $notificationId = $request->notification_id;

            if (is_int($notificationId)) {
                $notificationId = (string) $notificationId;
            }

            // A plain positive integer or nothing. See the docblock: MySQL would cast '5abc' to 5.
            if (! is_string($notificationId) || ! ctype_digit($notificationId) || strlen($notificationId) > 18) {
                return response()->json([
                    'error' => __('That notification could not be found.'),
                ]);
            }

            $currentStore = getCurrentStore();

            if (empty($currentStore)) {
                return response()->json([
                    'error' => __('That notification could not be found.'),
                ]);
            }

            $WhatsappMessage = WhatsappMessage::where('user_id', $usr->id)
                ->where('store_id', $currentStore)
                ->where('id', (int) $notificationId)
                ->first();

            if ($WhatsappMessage === null) {
                return response()->json([
                    'error' => __('That notification could not be found.'),
                ]);
            }

            // `is_active` is a flag and `status` is the caller's: normalised rather than written through.
            $WhatsappMessage->is_active = $request->status == 1 ? 1 : 0;
            $WhatsappMessage->save();

            return response()->json(['success' => __('WhatsappNotification change successfully.')]);
        } else {
            return redirect()->back()->with('error', __('Permission Denied.'));
        }
    }

    public function whatsapp_notification_setting(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'whatsapp_notify_setting']);
        $theme_id = !empty(APP_THEME()) ?  APP_THEME() : '';

        $validator = \Validator::make(
            $request->all(),
            [
                'whatsapp_phone_number_id' => 'required|string',
                /* F117: conditional, because a masked box posts empty on every ordinary save — a flat
                       `required` would make the panel impossible to save once the input stops
                       carrying the value. Required only when nothing is stored yet. */
                'whatsapp_access_token' => $this->secretRule('whatsapp_access_token'),
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }

        $post['whatsapp_phone_number_id'] = $request->whatsapp_phone_number_id;
        /* F117: keep the stored credential when the masked box posts empty. */
        $post['whatsapp_access_token'] = $this->keepStoredSecret('whatsapp_access_token', $request->whatsapp_access_token);
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }
        return redirect()->back()->with('success', 'Whatsapp Business API setting successfully updated.');
    }

    public function Testwhatsappmassage(Request $request)
    {
        /* The modal is the door to the send handlers gated below; refusing here too keeps an
           unprivileged user from being handed the store's settings array at all. */
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            abort(403);
        }

        $email_setting = $request->all();
        $settings = Setting::where('store_id', getCurrentStore())->pluck('value', 'name')->toArray();

        $user = auth()->user();

        /*
         * F117. THE ACCESS TOKEN NO LONGER TRAVELS TO THE PAGE. The test-send modal used to
         * receive it and put it in a HIDDEN INPUT, so the stored WhatsApp token sat in the DOM of
         * anyone who opened "send a test message" — readable in page source, by any extension,
         * and in any screenshot of it. A hidden field is not hidden from the reader; it is hidden
         * from the LAYOUT.
         *
         * Nothing is lost by withholding it: the send handler now reads the token from the
         * store's own settings, which is where it was going to end up anyway. The round trip
         * through the browser only ever added exposure.
         */
        $data = [];
        $data['whatsapp_phone_number_id'] = $request->whatsapp_phone_number_id;

        return view('setting.test_whatsappmessage', compact('email_setting', 'settings', 'data'));
    }

    public function testSendwhatsappmassage(Request $request)
    {
        session()->put(['setting_tab' => 'whatsapp_notify_setting']);

        /* P1-SEC-18 F5, re-closed. This handler now substitutes the STORED credential when the
           masked box posts blank, which turns an ungated test-send into a way to make the server
           send on the merchant's WhatsApp account to a caller-chosen number. The read side
           (settingForm) has always refused anyone failing permits(); the send side has to as
           well, or the masking hands the merchant's account to exactly the principal the tab refuses.
           JSON with is_success:false, not a 403 — that is this handler's existing failure shape
           and the only one its caller understands. */
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return response()->json(['is_success' => false, 'message' => __('Permission denied.')]);
        }

        $validator = \Validator::make(
            $request->all(),
            [
                'mobile' => 'required',
                'whatsapp_phone_number_id' => 'required',
            ]
        );
        if ($validator->fails()) {
            $messages = $validator->getMessageBag();
            return redirect()->back()->with('error', implode(' ', $messages->all()));
        }

        /*
         * F117. THE TOKEN COMES FROM STORAGE, NOT FROM THE REQUEST.
         *
         * It used to be validated as `required` and taken from `$request->whatsapp_access_token`,
         * which the modal supplied from a hidden input — so the stored token was published into
         * the DOM on every "send a test message", and the route would equally send with ANY token
         * a caller chose to post.
         *
         * Reading the store's own value removes both. A caller can still trigger a test send,
         * which is the point of the screen; they can no longer read the credential out of the
         * page, nor substitute one.
         */
        $whatsappAccessToken = (string) Setting::where('store_id', getCurrentStore())
            ->where('name', 'whatsapp_access_token')
            ->value('value');

        if (! \App\Support\SecretSetting::isSet($whatsappAccessToken)) {
            return redirect()->back()->with('error', __('Save a WhatsApp access token before sending a test message.'));
        }
        try {

            $url = 'https://graph.facebook.com/v17.0/' . $request->whatsapp_phone_number_id . '/messages';

            $data = array(
                'messaging_product' => 'whatsapp',
                'to' => $request->mobile,
                'type' => 'template',
                'template' => array(
                    'name' => 'hello_world',
                    'language' => array(
                        'code' => 'en_US'
                    )
                )
            );

            $headers = array(
                'Authorization: Bearer ' . $whatsappAccessToken,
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

            if (isset($responseData->error)) {

                return redirect()->back()->with('error', $responseData->error->message);
            } else {
                return redirect()->back()->with('successs', 'Massage send Successfully');
            }
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * The stored value of one credential, from the SAME store row a save would write.
     * =============================================================================================
     *
     * F117. Every settings panel here writes EVERY field on EVERY save, so once a credential's
     * input stops carrying its value (which is the point of `<x-ss.secret-field>`), an ordinary
     * save of an unrelated field on the same panel posts that box EMPTY and the unconditional
     * `$post[$k] = $request->$k` writes an empty string over a live credential.
     *
     * This reads through `getCurrentStore()` deliberately — the same expression the
     * `updateOrCreate` below uses — so the value read and the row written are the same row even
     * when no tenant resolves. Reading `$setting[...]` instead would be an undefined variable in
     * these POST handlers: `$setting` is built only in the GET ones.
     */
    /**
     * `required` for a credential only while none is stored.
     *
     * F117: once a secret's input stops carrying its value, every ordinary save of the panel
     * posts that box EMPTY — so a flat `required` rule turns the whole panel into something that
     * cannot be saved at all. Relaxing it is therefore part of the masking change, not a
     * weakening of validation: a FIRST-TIME setup still has to supply the value.
     */
    private function secretRule(string $name, string $extra = 'string'): string
    {
        $stored = Setting::where('store_id', getCurrentStore())
            ->where('name', $name)
            ->value('value');

        return (\App\Support\SecretSetting::isSet($stored) ? 'nullable' : 'required') . '|' . $extra;
    }

    private function keepStoredSecret(string $name, $submitted): string
    {
        $stored = Setting::where('store_id', getCurrentStore())
            ->where('name', $name)
            ->value('value');

        return \App\Support\SecretSetting::resolve($submitted, $stored);
    }

    public function TwilioSettings(Request $request)
    {
        // P1-SEC-30: a fixed-name credential writer. The menu hides this tab from a user without the Settings permission; the route did not,
        // so any logged-in user of the store reached it by URL. Operator first, the store owner, then `Manage Setting`
        // (App\Services\StoreSettingsAccess::permits), and a refusal is a redirect with an error, never a 401.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'twilio_setting']);
        $theme_id = !empty(App_THEME()) ? APP_THEME() : '';
        $post['twilio_setting_enabled'] = $request->twilio_setting_enabled;

        /*
         * F117. THE STORED SECRETS ARE LOADED BEFORE THE VALIDATOR, because both the rules and
         * the write below depend on whether one already exists.
         *
         * `$setting` is NOT in scope in this method -- it is built in the GET handlers (`:1621`,
         * `:1624`, `:1648`), not this POST one -- so reading `$setting['twilio_sid']` here would
         * have been an undefined variable resolving to `''`, which would have made the whole fix
         * a SILENT NO-OP that still erased the token. Checked before relying on it.
         *
         * The same `getCurrentStore()` the `updateOrCreate` below uses, so the value read and the
         * row written are the same row even when no tenant resolves.
         */
        $storedSecrets = Setting::where('store_id', getCurrentStore())
            ->whereIn('name', ['twilio_sid', 'twilio_token'])
            ->pluck('value', 'name')
            ->all();

        if (isset($request->twilio_setting_enabled) && $request->twilio_setting_enabled == 'on') {
            /*
             * `required` ONLY WHEN NOTHING IS STORED. Once the inputs stop carrying the value
             * (F117), an enabled panel posts both secret boxes EMPTY on every ordinary save --
             * so a flat `required` would make the panel IMPOSSIBLE TO SAVE while enabled. That
             * is a regression the masking introduces and this is where it is paid for; it was
             * caught by driving the real save path, not by reading the diff.
             */
            $validator = \Validator::make(
                $request->all(),
                [
                    'twilio_sid' => \App\Support\SecretSetting::isSet($storedSecrets['twilio_sid'] ?? null) ? 'nullable|string' : 'required|string',
                    'twilio_token' => \App\Support\SecretSetting::isSet($storedSecrets['twilio_token'] ?? null) ? 'nullable|string' : 'required|string',
                    'twilio_from' => 'required|numeric',
                    'twilio_notification_number' => 'required|numeric',
                ]
            );
            if ($validator->fails()) {
                $messages = $validator->getMessageBag();
                return redirect()->back()->with('error', implode(' ', $messages->all()));
            }
        }


        /*
         * F117. THE SECRETS KEEP THEIR STORED VALUE WHEN THE BOX POSTS EMPTY, and that is not
         * optional once the inputs stop carrying the value: this panel writes EVERY field on
         * EVERY save, so `$request->twilio_token` being empty used to write an empty string over
         * a live auth token the moment a merchant changed the sender number.
         *
         * Clearing is still possible and still deliberate: the `twilio_setting_enabled == 'off'`
         * branch below blanks all four, which is a named action rather than a side effect of an
         * empty box.
         */
        $post['twilio_sid'] = \App\Support\SecretSetting::resolve($request->twilio_sid, $storedSecrets['twilio_sid'] ?? '');
        $post['twilio_token'] = \App\Support\SecretSetting::resolve($request->twilio_token, $storedSecrets['twilio_token'] ?? '');
        $post['twilio_from'] = $request->twilio_from;
        $post['twilio_notification_number'] = $request->twilio_notification_number;

        if ($request->twilio_setting_enabled == 'off') {
            $post['twilio_sid'] = '';
            $post['twilio_token'] = '';
            $post['twilio_from'] = '';
            $post['twilio_notification_number'] = '';
        }

        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            (clone $settingQuery)->updateOrCreate(
                [
                    'name' => $key,
                    'store_id' => getCurrentStore()
                ],
                [
                    'value'         => $data,
                    'name'          => $key,
                    
                    'store_id'      => getCurrentStore(),
                    'created_by'    => auth()->user()->id,
                ]
            );
        }
        return redirect()->back()->with('success', 'Twilio setting successfully updated.');
    }

   public function currencySettings(Request $request)
{
        // P1-SEC-27. The currency tab of the Settings screen. Changing the store currency REWRITES product, variant and wallet
        // amounts and pending COD orders (convertStoreCurrentValues), so this is not "a setting": it needs the permission the screen
        // needs, like its admin-API twins (updateCurrencyApi, updateCurrencyRateApi, toggleCurrencyStatusApi). That also covers the
        // restricted names this handler would write by name: whoever passes this check may write them.
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /*
         * F206 [2026-10-30] -- AND THE PLATFORM OPERATOR DOES NOT REWRITE A MERCHANT'S PRICE LIST.
         *
         * This handler reaches `StoreCurrencyConversionService::convertStoreCurrentValues()`,
         * which rewrites EVERY product's `price`, `sale_price` and `cost_price` and EVERY
         * variant's `price` and `variation_price` for the store — so one operator POST to
         * `/currency-settings` is a whole-catalogue price change. The owner's decision names
         * prices explicitly, so it is in scope even though it arrives through a settings screen.
         *
         * The limb is HERE and not inside `StoreSettingsAccess`, because that service also guards
         * SMTP and payment-gateway credentials, which are platform administration the owner
         * excluded from this narrowing. Blocking at the service would have taken those with it.
         *
         * The store is `getCurrentStore()`, which for an operator who has not switched returns the
         * hardcoded literal **1** — so before this, an operator saving the currency tab rewrote
         * store 1's prices whether or not they meant to look at store 1.
         */
        if (\App\Services\OperatorCatalogueWrite::refuses(auth()->user())) {
            return redirect()->back()->with('error', \App\Services\OperatorCatalogueWrite::message());
        }

    session()->put(['setting_tab' => 'currency_setting']);

    $storeId = getCurrentStore();

    /*
     * العملة الحالية قبل الحفظ
     */
    $oldCurrency = Setting::where('store_id', $storeId)
        ->where('name', 'defult_currancy')
        ->value('value') ?? 'USD';

    $post = $request->all();

    unset($post['_token']);
    unset($post['_method']);
    // GAP-290: this handler writes EVERY posted key by name with no validation, so the web door
    // stored '' or a 400-character string into the value three formatters hand to number_format().
    // Dropping an unusable one leaves the stored setting untouched rather than inventing a format.
    if (array_key_exists('currency_format', $post)
        && ! \App\Support\Money\CurrencyDecimals::isAllowed($post['currency_format'])) {
        unset($post['currency_format']);
    }

    /*
     * العملة الجديدة المختارة
     */
    if (isset($post['defult_currancy'])) {

        $data = explode('-', $post['defult_currancy']);

        $post['defult_currancy_symbol'] = $data[0];
        $post['CURRENCY'] = $data[0];

        $post['defult_currancy'] = $data[1];
        $post['CURRENCY_NAME'] = $data[1];
        $ssCurrencyNamed = true; // GAP-291

    } else {

        /*
         * GAP-291 -- A REQUEST THAT NAMES NO CURRENCY MUST NOT CHANGE THE CURRENCY.
         *
         * This limb used to set `'USD'` and fall through into `StoreCurrencyChange::apply()`, so a
         * POST carrying only the separator fields CONVERTED THE WHOLE CATALOGUE to USD. MEASURED
         * on a store on SYP with one product at 100.00: a save naming no currency rewrote
         * `products.price` to 10.00. This panel is ONE form holding the currency select beside the
         * decimal format and both separators, so "a save intended for the separator" is the
         * ordinary way to arrive here.
         *
         * Skipping the currency machinery entirely -- rather than substituting the STORED currency
         * -- is deliberate: `prepare()` requires an ACTIVE rate row for its target, so feeding it
         * the stored code would REFUSE the save for any store whose rate row has been deactivated,
         * and the merchant came to change a separator. Nothing is converted, nothing is refused,
         * and the keys they did send are saved.
         */
        $ssCurrencyNamed = false;
    }

    $newCurrency = $post['defult_currancy'] ?? null;

    if ($ssCurrencyNamed ?? true) {
/*
 * FIN-CUR: the rate lookup, the "is it available" refusal, the P1-SEC-80 round 4 rate check and
 * the P1-SEC-80 round 4 symbol now live in `StoreCurrencyChange::prepare()`, so that the admin
 * API writer asks the same four questions instead of none of them. The messages and the redirect
 * are unchanged -- the service returns those same translated strings -- and this screen's own
 * operator refusal above is kept where it is.
 */
$decision = \App\Services\StoreCurrencyChange::prepare(auth()->user(), (int) $storeId, $newCurrency);

if (! $decision['ok']) {
    return redirect()->back()->with('error', $decision['message']);
}

/*
 * THE DECISION'S CODE, NOT THE REQUEST'S. `prepare()` normalises the requested code --
 * `strtoupper(trim(...))` -- and `apply()`/`convertStoreCurrentValues()` write THAT value onto
 * `store_wallets.currency_code` and onto every converted order. Taking only the symbol back and
 * saving `explode('-', ...)[1]` verbatim left a lower-case or space-padded selection stored as
 * `settings.defult_currancy = 'syp'` beside a wallet reading `'SYP'`: the very divergence this
 * slice exists to close. `$newCurrency` is reassigned too, so the `apply()` call below is given
 * the same spelling the row will carry.
 */
$post['defult_currancy'] = $post['CURRENCY_NAME'] = $newCurrency = $decision['currency'];
$post['defult_currancy_symbol'] = $post['CURRENCY'] = $decision['symbol'];
    /*
     * إذا العملة تغيرت فعلاً
     * نحول القيم الحالية قبل حفظ العملة الجديدة.
     */
    // FIN-CUR: the same one-line call the admin API makes; `apply()` holds the
    // "only when it really changes" test both writers need.
    \App\Services\StoreCurrencyChange::apply((int) $storeId, $oldCurrency, $newCurrency);
    } // GAP-291: end of "only when the request actually named a currency"

    if (isset($post['site_currency_symbol_position'])) {

        $post['site_currency_symbol_position'] =
            !empty($request->site_currency_symbol_position)
                ? $request->site_currency_symbol_position
                : 'pre';
    }

    /*
     * حفظ إعدادات العملة الجديدة للمتجر
     */
    $settingQuery = Setting::query();

    foreach ($post as $key => $data) {

        (clone $settingQuery)->updateOrCreate(
            [
                'name' => $key,
                'store_id' => $storeId,
            ],
            [
                'value' => $data,
                'name' => $key,
                'store_id' => $storeId,
                'created_by' => auth()->user()->id,
            ]
        );
    }

    return redirect()->back()->with(
        'success',
        __('Currency Setting save successfully.')
    );
}

    public function updateNoteValue(Request $request)
    {
        $symbol_position = 'pre';
        $symbol = '$';
        $format = '1';
        $price  = '10000';
        $number = explode('.', $price);
        $length = strlen(trim($number[0]));
        $currency_symbol = explode('-', $request->defult_currancy);

        /* D-42.3. THE LIVE PREVIEW ON THE CURRENCY SCREEN MUST SHOW WHAT THE STORE WILL ACTUALLY
           DO, so it resolves through the same one default as the four formatters -- see
           App\Support\Money\CurrencySeparators. It read from `$request` rather than from the
           stored settings, which is right (it previews the unsaved selection), but it carried its
           own copy of the defaulting, so before a merchant had ever saved it previewed
           `$10,000,00` -- the same character for both roles. Both limbs computed the identical
           pair, so the branch is gone with the duplication. */
        [$decimal_separator, $thousand_separator] = \App\Support\Money\CurrencySeparators::chars(
            $request->decimal_separator,
            $request->thousand_separator
        );

        if (isset($request->site_currency_symbol_position) && $request->site_currency_symbol_position == "post") {
            $symbol_position = 'post';
        }

        if (isset($request->defult_currancy)) {
            $symbol = $request->defult_currancy;
        }

        // GAP-290: the preview defaulted to '1' while the three formatters default to 2, so a
        // store with no row was shown 1.0 and printed 1.00. One basis now, as for the separators.
        $format = \App\Support\Money\CurrencyDecimals::of($request->currency_format);
        if (isset($request->currency_space)) {
            $currency_space = isset($request->currency_space) ? $request->currency_space : '';
        }
        if (isset($request->site_currency_symbol_name)) {
            $symbol = $request->site_currency_symbol_name == 'symbol' ? $currency_symbol[0] : $currency_symbol[1];
        }
        $formatted_price = (
            ($symbol_position == "pre")  ?  $symbol : '') . (isset($currency_space) && $currency_space == 'withspace' ? ' ' : '')
            . number_format($price, $format, $decimal_separator, $thousand_separator) . (isset($currency_space) && $currency_space == 'withspace' ? ' ' : '') .
            (($symbol_position == "post") ?  $symbol : '');
        return response()->json(['success' => true, 'formatted_price' => $formatted_price]);
    }

    public function getEmailSettingFields(Request $request)
    {
        // P1-SEC-18 F5. Renders MAIL_PASSWORD into the form for whoever is logged in; see settingForm().
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return response()->json(['is_success' => false, 'message' => __('Permission denied.'), 'html' => ''], 403);
        }

        if (auth()->user()->type == 'super admin') {
            $setting = getSuperAdminAllSetting();
            $folder = 'SuperAdmin';
        } else {
            $setting = getAdminAllSetting();
        }
        $email_setting = $request->emailsetting;
        $returnHTML = view('setting.email_fields', compact('email_setting', 'setting'))->render();
        $response = [
            'is_success' => true,
            'message' => '',
            'html' => $returnHTML,
        ];
        return response()->json($response);
    }

  public function settingForm(Request $request)
    {
        try {
            $user = auth()->user();
            // P1-SEC-18 F5. This renders EVERY settings tab, the payment tab with every gateway key in it. The Settings menu entry
            // is hidden unless the user holds `Manage Setting`, but the route was open to anyone logged in -- including the
            // merchant's staff, whose getAdminAllSetting() resolves to their employer's settings. 403, never 401 (the shipped
            // app forces a logout on 401); the shape is the one the chat_gpt_setting refusal below already uses.
            if (! \App\Services\StoreSettingsAccess::permits($user)) {
                return response()->json(['is_success' => false, 'msg' => __('Permission denied.'), 'data' => ['content' => null]], 403);
            }
            $timezones = config('timezones');
            $setting = ($user->type == 'super admin') ? getSuperAdminAllSetting() : getAdminAllSetting();

            // Define the mapping of tab types to view names
            $views = [
                'email_setting' => 'setting.email_setting',
                'brand_setting' => 'setting.brand_setting',
                'system_setting' => 'setting.system_setting',
                'storage_setting' => 'setting.storage_setting',
                'payment_setting' => 'setting.payment_setting',
                'cookie_setting' => 'setting.cookie_setting',
                'recaptcha_setting' => 'setting.recaptcha_setting',
                'cache_setting' => 'setting.cache_setting',
                'style_setting' => 'setting.style_setting',
                'chat_gpt_setting' => 'setting.chatgpt_setting',
                'currency_setting' => 'setting.currency_setting',
                'email_notify_setting' => 'setting.email_notify_setting',
                'loyality_pro_setting' => 'setting.loyality_pro_setting',
                'shopify_setting' => 'setting.shopify_setting',
                'stock_setting' => 'setting.stock_setting',
                /* `CUST-005` / `J19`. A TAB OF THIS SCREEN AND NOT A NEW ROUTE: the pane is fetched
                   by `data-url="{{ route('setting.form') }}"` with `data-tab`, like every sibling,
                   so the merchant reaches it through the Settings screen they already know and no
                   second settings surface exists to drift from this one. */
                'review_setting' => 'setting.review_setting',
                'twilio_setting' => 'setting.twilio_setting',
                'whatsapp_notify_setting' => 'setting.whatsapp_notify_setting',
                'whatsapp_setting' => 'setting.whatsapp_setting',
'otp_setting' => 'setting.otp_setting',
                'woocom_setting' => 'setting.woocom_setting',
                'webhook_setting' => 'setting.webhook_setting',
                'pwa_setting' => 'setting.pwa_setting',
                'pixel_field_setting' => 'setting.pixel_field_setting',
                'tax_opt_setting' => 'setting.tax_opt_setting',
                'whatsapp_msg_setting' => 'setting.whatsapp_msg_setting',
                'tax_opt_setting' => 'setting.tax_opt_setting',
                'refund_setting' => 'setting.refund_setting',
                'discount_setting' => 'setting.discount_setting',
                'seo_setting' => 'setting.seo_setting'
            ];

            // Default tab type to 'email_setting' if not provided
            $tabType = $request->tab_type ?? 'email_setting';

            $plan = Plan::find($user->plan_id);
            $store_settings = getStoreById(getCurrentStore());

$storeId = getCurrentStore();

/*
 * THE SEED BELOW MUST NOT BE ABLE TO TAKE DOWN EVERY SETTINGS TAB, and before GATE F closed it
 * could not be seen doing so. Found 2026-11-02 by the Known-Outcome Feature Gate.
 *
 * WHAT GOES WRONG WITHOUT THIS GUARD. `getCurrentStore()` returns the HARDCODED literal 1 for a
 * `super admin` whose `current_store` is empty (app/Helper/helper.php:773). The seed then inserts
 * fourteen default currency rows for store 1 -- and `currency_rates.store_id` carries a FOREIGN KEY
 * to `stores(id)` ON DELETE CASCADE, which production has and which
 * 2026_11_02_000700_create_currency_rates_table.php reproduces. If store 1 does not exist, every
 * insert violates that key, the exception reaches this method's own `catch (\Exception $e)` at the
 * bottom, and `settingForm` answers `{"is_success": false, "msg": "Something went wrong!"}` -- for
 * EVERY TAB, because this block runs before the tab is dispatched. An operator who has never used
 * the store switcher could not open the email, storage, PWA or ChatGPT settings either.
 *
 * It was invisible until now because `currency_rates` was declared by no migration, so this block
 * never reached a real table in any environment built from this repository. The table arriving is
 * what made a latent defect live, which is precisely the class of change GATE F's own documentation
 * warns about: code guarded by the absence of a table changes behaviour when the table appears.
 *
 * THE FIX IS DELIBERATELY NARROW. It does not change which rows are seeded, their values, or the
 * variable the view receives when a store does resolve. It only declines to seed against a store
 * that does not exist -- which is the one case where the insert cannot succeed anyway -- and leaves
 * `$currencyRates` an empty collection, exactly what the view already handles for a store with no
 * rates yet.
 */
$storeExists = $storeId !== null
    && \App\Models\Store::withoutGlobalScopes()->whereKey($storeId)->exists();

$currencyRates = $storeExists
    ? CurrencyRate::where('store_id', $storeId)->orderBy('currency_code')->get()
    : collect();

if ($storeExists && $currencyRates->isEmpty()) {

    $defaultCurrencies = [
        ['USD', 'US Dollar', '$'],
        ['EUR', 'Euro', '€'],

        ['SYP', 'Syrian Pound', 'ل.س'],
        ['LBP', 'Lebanese Pound', 'ل.ل'],
        ['IQD', 'Iraqi Dinar', 'د.ع'],
        ['EGP', 'Egyptian Pound', 'ج.م'],
        ['JOD', 'Jordanian Dinar', 'د.أ'],

        ['SAR', 'Saudi Riyal', 'ر.س'],
        ['AED', 'UAE Dirham', 'د.إ'],
        ['KWD', 'Kuwaiti Dinar', 'د.ك'],
        ['QAR', 'Qatari Riyal', 'ر.ق'],
        ['BHD', 'Bahraini Dinar', 'د.ب'],
        ['OMR', 'Omani Rial', 'ر.ع'],
    ];

    foreach ($defaultCurrencies as $currency) {

        CurrencyRate::create([
            'store_id' => $storeId,
            'currency_code' => $currency[0],
            'currency_name' => $currency[1],
            'symbol' => $currency[2],
            'rate_per_usd' => 1,
            'is_active' => 1,
            'created_by' => auth()->id(),
        ]);
    }

    $currencyRates = CurrencyRate::where('store_id', $storeId)
        ->orderBy('currency_code')
        ->get();
}

// Re-read through the same guard. This line used to call getCurrentStore() again and overwrite
// whatever the block above produced, so without the guard it reintroduced the failure the block
// had just been taught to avoid.
$currencyRates = $storeExists
    ? CurrencyRate::where('store_id', $storeId)->orderBy('currency_code')->get()
    : collect();

            if ($tabType == 'email_setting') {
                $email_setting = EmailTemplate::$email_settings;
                $get_setting = $setting['email_setting'] ?? 'smtp';
                $view = view($views[$tabType], compact('get_setting', 'email_setting', 'setting'));
            } elseif ($tabType == 'storage_setting') {
                if (($refusal = \App\Services\PlatformManagedSettings::refusalJson($user)) !== null) { return $refusal; } // J182: storage is the platform's -- see App\Services\PlatformManagedSettings
                $file_type = config('files_types');
                $view = view($views[$tabType], compact('setting', 'file_type'));
            } elseif ($tabType == 'pwa_setting') {
                try {
                    $pwa_data = \File::get(storage_path('uploads/customer_app/store_' . $store_settings->id . '/manifest.json'));
                    $pwa_data = json_decode($pwa_data);
                } catch (\Throwable $th) {
                    $pwa_data = '';
                }
                $view = view($views[$tabType], compact('setting', 'pwa_data', 'store_settings'));
            } elseif ($tabType == 'pixel_field_setting') {
                $PixelFields = PixelFields::where('store_id', getCurrentStore())->get();
                $view = view($views[$tabType], compact('setting', 'PixelFields'));
            } elseif ($tabType == 'webhook_setting') {
                $webhooks = Webhook::where('store_id', getCurrentStore())->get();
                $view = view($views[$tabType], compact('setting', 'webhooks'));
            } elseif ($tabType == 'chat_gpt_setting') {
                // P1-SEC-19. These are the PLATFORM's OpenAI keys: the model has no tenant column, and
                // AITemplateController hands one to whichever tenant asks. The tab link is shown to a
                // platform operator only and ChatgptSettings() (the save) refuses everyone else, but
                // this read had no check, so any logged-in merchant or staff member who POSTed the tab
                // name was given every key. Operator first, per CLAUDE.md: the type string is the only
                // operator marker. 403, never 401 (the shipped Flutter app logs out on 401).
                if (strtolower(trim((string) $user->type)) !== 'super admin') {
                    return response()->json([
                        'is_success' => false,
                        'msg' => __('Permission denied.'),
                        'data' => ['content' => null],
                    ], 403);
                }

                /* F117. Scoped to the caller, to match the save: the panel now renders each row's
                   id, and the save only touches rows this operator owns. Listing another
                   operator's rows would show boxes that silently do nothing. */
                $ai_key_settings = ApikeySetiings::where('created_by', auth()->user()->id)->orderBy('id')->get();
                $view = view($views[$tabType], compact('setting', 'ai_key_settings'));
            } elseif ($tabType == 'tax_opt_setting') {
                // $emailTemplates = EmailTemplate::all();
                $taxes = Tax::where('store_id', getCurrentStore())
                    ->pluck('name', 'id')
                    ->prepend('Shipping tax based on cart items', '');

                $tax_option = TaxOption::where('created_by', $user->id)
                    ->where('store_id', getCurrentStore())
                    ->pluck('value', 'name')->toArray();
                $view = view($views[$tabType], compact('setting', 'tax_option', 'taxes'));
            } 
            
            
            
            
             elseif ($tabType == 'currency_setting') {

    $view = view(
        $views[$tabType],
        compact(
            'setting',
            'currencyRates'
        )
    );}
            
            
            
            
            elseif ($tabType == 'whatsapp_notify_setting') {
                $WhatsappNotification = WhatsappMessage::where('store_id', getCurrentStore())
                    ->get();
                $view = view($views[$tabType], compact('setting', 'WhatsappNotification'));
            } elseif ($tabType == 'payment_setting') {
                // The admin payment screen. Two things happen here, both routed through the
                // one retired-gateway predicate (RetiredGateways::PROVIDERS):
                //  1. the gateway's displayed name carries the reason, so the screen explains
                //     itself instead of silently ignoring the operator;
                //  2. $setting is normalised so a retired gateway's enable TOGGLE renders off.
                //     Only the enable value is overridden -- every stored credential keeps its
                //     value and stays visible in its field, and the settings block is not
                //     deleted. The operator's data is the owner's data.
                // The toggle is still a real form control; it is made ineffective on the SAVE
                // side by PaymentSettingController::processGateway(), not by hiding it.
                $paymentGateways = $this->annotateRetiredGateways($this->paymentSettingArray());
                $setting = RetiredGateways::disableIn($setting);
                $view = view($views[$tabType], compact('setting', 'paymentGateways'));
            } elseif ($tabType == 'email_notify_setting') {
                $s_admin = User::where('type', 'super admin')->first();
                if ($s_admin) {
                    $emailTemplates = EmailTemplate::where('created_by', $s_admin->id)->get();
                } else {
                    $emailTemplates = EmailTemplate::whereNot('created_by', \Auth::user()->id)->get();
                }
                $view = view($views[$tabType], compact('emailTemplates', 'setting'));
            } 
            
elseif ($tabType == 'otp_setting') {

    $storeId = getCurrentStore();

    $otpIntegration = OtpIntegration::where(
        'store_id',
        $storeId
    )->first();

    $view = view(
        $views[$tabType],
        compact(
            'setting',
            'otpIntegration'
        )
    );
}
            
            elseif ($tabType == 'seo_setting') {
                /*
                 * `P03-MP-01` / `GAP-117` — the engineering remainder that read "no merchant-facing
                 * surface". The SEO tab offered a meta title, keywords, a description and an image;
                 * the store's sitemap, its `robots` verdict and its published language versions
                 * appeared nowhere in the product, and two of those fail silently (see
                 * `App\Support\Storefront\StorefrontVisibility`).
                 *
                 * THE STORE COMES FROM THE AUTHENTICATED PRINCIPAL, NEVER FROM THE REQUEST.
                 * `getCurrentStore()` reads `auth()->user()->current_store` on the default `web`
                 * guard, which is the right source for a panel screen and is what the twelve
                 * sibling branches above already use; this route accepts only `tab_type`, and a
                 * store id taken from the body would be the shape CLAUDE.md records as having
                 * produced four separate defects. The permission gate is
                 * `StoreSettingsAccess::permits()` at the top of this method.
                 *
                 * `$storeExists` is reused rather than re-derived: `getCurrentStore()` returns the
                 * hardcoded literal 1 for a `super admin` with no `current_store`, so the row may
                 * not exist at all, and a summary built on a missing store would be a panel of
                 * confident wrong facts. The view renders without it, exactly as the tab did
                 * before this branch.
                 */
                $ssVisibility = $storeExists
                    ? \App\Support\Storefront\StorefrontVisibility::for(
                        \App\Models\Store::withoutGlobalScopes()->findOrFail($storeId)
                    )
                    : null;

                $view = view($views[$tabType], compact('setting', 'timezones', 'plan', 'ssVisibility'));
            }
            else {
                $view = view($views[$tabType] ?? $views['email_setting'], compact('setting', 'timezones', 'plan'));
            }

            

            // Render the HTML view
            $html = $view->render();

            // Return JSON response
            return response()->json([
                'is_success' => true,
                "msg" => ucfirst(str_replace('_', ' ', $tabType)) . " form get successfully.",
                "data" => ['content' => $html]
            ]);
        } catch (\Exception $e) {
            // Return JSON response
            return response()->json([
                'is_success' => false,
                "msg" => __('Something went wrong!'),
                "data" => ['content' => null]
            ]);
        }
    }

    public function SEOSetting(Request $request)
    {

        // P1-SEC-27. This handler writes EVERY posted name into `settings` for the caller's store, and its form is on the Settings
        // screen, which settingForm() already refuses to anyone without `Manage Setting`; the route itself was open to every logged-in
        // user of the store, so the write asks for it too (App\Services\StoreSettingsAccess).
        if (! \App\Services\StoreSettingsAccess::permits(auth()->user())) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        session()->put(['setting_tab' => 'seo_setting']);
        $post = $request->all();
        unset($post['_token']);
        $dir        = 'uploads';
        if ($request->hasFile('metaimage')) {
            $fileName = rand(10, 100) . '_' . time() . "_" . $request->metaimage->getClientOriginalName();
            $path = Utility::upload_file($request, 'metaimage', $fileName, $dir, []);
            if ($path['flag'] == '0') {
                return redirect()->back()->with('error', $path['msg']);
            }
        }
        if (!empty($request->metaimage) && isset($path['url'])) {
            $image = str_replace('/storage', '', $path['url']);
        }
        $settingQuery = Setting::query();
        foreach ($post as $key => $data) {
            if ($key == 'metaimage' && isset($path['url'])) {
                (clone $settingQuery)->updateOrCreate(
                    [
                        'name' => 'metaimage',

                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => $path['url'] ?? null,
                        'name'          => 'metaimage',
                        
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
            } else {
                (clone $settingQuery)->updateOrCreate(
                    [
                        'name' => $key,

                        'store_id' => getCurrentStore()
                    ],
                    [
                        'value'         => $data,
                        'name'          => $key,
                        
                        'store_id'      => getCurrentStore(),
                        'created_by'    => auth()->user()->id,
                    ]
                );
            }
        }

        return redirect()->back()->with('success', 'SEO successfully updated.');
    }

    /**
     * Label every retired gateway with the reason it cannot be enabled.
     *
     * Done here, over the finished array, rather than by editing the two entries: the
     * retired list lives in exactly one place (RetiredGateways::PROVIDERS) and retiring a
     * third provider must not require remembering this screen.
     */
    private function annotateRetiredGateways($gateways)
    {
        if (!is_array($gateways)) {
            return $gateways;
        }
        foreach ($gateways as $index => $gateway) {
            if (!isset($gateway['id']) || !RetiredGateways::isRetired($gateway['id'])) {
                continue;
            }
            $gateways[$index]['retired'] = true;
            $gateways[$index]['name'] = $gateway['name'] . ' (' . __('retired - no longer available') . ')';
        }

        return $gateways;
    }

    /**
     * The payment gateways and their fields, as the settings screen renders them.
     *
     * EVERY FIELD CARRIES `'secret'`, AND IT IS NOT OPTIONAL. F117's last and largest exception
     * lived here: `payment_partials/payment_gateway.blade.php` rendered all 108 fields as
     * `type="text" value="{{ $setting[$field['key']] }}"`, so opening the Payment tab put every
     * configured gateway's live secret key into the DOM at once -- 52 providers' credentials on
     * one screen. The other sixteen F117 fields were named one by one in a view; these are
     * generated from this array, so the array is where the decision belongs.
     *
     * HOW EACH FLAG WAS SET, stated so it can be checked rather than trusted. A field is PUBLIC
     * when its name says so (`publishable`, `public`) or when it is an identifier the provider
     * publishes and the merchant needs to read back: `_merchant_id`, `_client_id`, `_store_id`,
     * `_profile_id`, `_shop_id`, `_site_id`, `_vendor_id`, `_app_id`, `_login_id`,
     * `_integration_id`, `_category_code`, `_country_iso`, `_region`, `_industry_type`,
     * `_chat_id`, `_number`, `_email`, `_enviroment_name`, `_production_url`, `_Service_Type`,
     * Paymera's terminal id and username, Mollie's partner id, PhonePe's client version, and
     * Cashfree's `cashfree_key` (its App ID). Everything else is secret: 58 fields.
     *
     * AMBIGUOUS NAMES ARE MASKED, deliberately and asymmetrically. `ozow_pay_Site_key` and
     * `esewa_merchant_key` are probably the provider's public code rather than a secret, and
     * they are masked anyway, because the two errors are not equal: masking a public value costs
     * a merchant the ability to read it back from this screen, while failing to mask a secret
     * discloses it to anyone who can see the page. Each is one `'secret' => false` away from
     * being readable again if the owner decides differently.
     *
     * THE FLAG ALONE WOULD BE A DEFECT. A masked box posts empty when the merchant does not
     * retype it, and `PaymentSettingController::processGateway()` wrote
     * `!empty($request->$field) ? $request->$field : ''` -- the empty string, over the stored
     * credential. Display and persistence changed together: that method now keeps the stored
     * value for a secret field that posts empty, proven on the real route by
     * `PaymentGatewaySecretPersistenceTest`. `tests/Unit/Ui/PaymentGatewayFieldContractTest.php`
     * asserts every field here carries the flag, so a new gateway cannot be added without the
     * decision being made.
     *
     * The required-field rule that goes with this was DEAD when F117 shipped and is live now
     * (F142, owner decision): it bites only when a gateway is being TURNED ON, so an already
     * enabled gateway keeps saving, and a secret that is already stored counts as supplied.
     * `PaymentGatewayRequiredFieldsTest` holds both halves.
     */
    private function paymentSettingArray()
    {
        return [
            [
                'id' => 'COD',
                'name' => __('COD'),
                'enable_key' => 'is_cod_enabled',
                'description_key' => 'cod_info',
                'description_default' => __('Cash on Delivery'),
                'image_key' => 'cod_image',
                'is_only_admin' => true,
                'image_default' => 'uploads/payment/cod.png',
            ],
            [
                'id' => 'Bank_transfer',
                'name' => __('Bank Transfer'),
                'enable_key' => 'is_bank_transfer_enabled',
                'description_key' => 'bank_transfer',
                'description_default' => __('Bank Transfer add bank details here'),
                'image_key' => 'bank_transfer_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/bank.png',
            ],
            [
                'id' => 'Stripe',
                'name' => __('Stripe'),
                'enable_key' => 'is_stripe_enabled',
                'description_key' => 'stripe_unfo',
                'image_key' => 'stripe_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/stripe.png',
                'fields' => [
                    ['key' => 'stripe_publishable_key', 'label' => __('Stripe Publishable Key'), 'secret' => false],
                    ['key' => 'stripe_secret_key', 'label' => __('Stripe Secret Key'), 'secret' => true],
                ],
            ],



    [
                'id' => 'Paymera',
                'name' => __('Paymera'),
                'enable_key' => 'is_Paymera_enabled',
                'description_key' => 'Paymera_unfo',
                'image_key' => 'Paymera_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paymera.png',
                'fields' => [
                    ['key' => 'PAYMERA_TERMINAL_ID', 'label' => __('PAYMERA_TERMINAL_ID'), 'secret' => false],
                    ['key' => 'PAYMERA_USERNAME', 'label' => __('PAYMERA_USERNAME'), 'secret' => false],
                ],
            ],



            [
                'id' => 'paystack',
                'name' => __('Paystack'),
                'enable_key' => 'is_paystack_enabled',
                'description_key' => 'paystack_unfo',
                'image_key' => 'paystack_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paystack.png',
                'fields' => [
                    ['key' => 'paystack_public_key', 'label' => __('Paystack Public Key'), 'secret' => false],
                    ['key' => 'paystack_secret_key', 'label' => __('Paystack Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'razorpay',
                'name' => __('Razorpay'),
                'enable_key' => 'is_razorpay_enabled',
                'description_key' => 'razorpay_unfo',
                'image_key' => 'razorpay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/razorpay.png',
                'fields' => [
                    ['key' => 'razorpay_public_key', 'label' => __('Razorpay Public Key'), 'secret' => false],
                    ['key' => 'razorpay_secret_key', 'label' => __('Razorpay Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'mercado',
                'name' => __('Mercado Pago'),
                'enable_key' => 'is_mercado_enabled',
                'description_key' => 'mercado_unfo',
                'image_key' => 'mercado_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/mercado.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'mercado_access_token', 'label' => __('Mercado Access Token'), 'secret' => true],
                ],
            ],
            [
                'id' => 'skrill',
                'name' => __('Skrill'),
                'enable_key' => 'is_skrill_enabled',
                'description_key' => 'skrill_unfo',
                'image_key' => 'skrill_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/skrill.png',
                'fields' => [
                    ['key' => 'skrill_email', 'label' => __('Skrill Email'), 'secret' => false],
                ],
            ],
            [
                'id' => 'paymentwall',
                'name' => __('PaymentWall'),
                'enable_key' => 'is_paymentwall_enabled',
                'description_key' => 'paymentwall_unfo',
                'image_key' => 'paymentwall_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paymentwall.png',
                'fields' => [
                    ['key' => 'paymentwall_public_key', 'label' => __('PaymentWall Public Key'), 'secret' => false],
                    ['key' => 'paymentwall_private_key', 'label' => __('PaymentWall Private Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'paypal',
                'name' => __('Paypal'),
                'enable_key' => 'is_paypal_enabled',
                'description_key' => 'paypal_unfo',
                'image_key' => 'paypal_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paypal.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'paypal_client_id', 'label' => __('Paypal Client Key'), 'secret' => false],
                    ['key' => 'paypal_secret_key', 'label' => __('Paypal Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'flutterwave',
                'name' => __('Flutterwave'),
                'enable_key' => 'is_flutterwave_enabled',
                'description_key' => 'flutterwave_unfo',
                'image_key' => 'flutterwave_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/flutterwave.png',
                'fields' => [
                    ['key' => 'flutterwave_public_key', 'label' => __('Flutterwave Public Key'), 'secret' => false],
                    ['key' => 'flutterwave_secret_key', 'label' => __('Flutterwave Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'paytm',
                'name' => __('Paytm'),
                'enable_key' => 'is_paytm_enabled',
                'description_key' => 'paytm_unfo',
                'image_key' => 'paytm_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paytm.png',
                'mode_options' => ['local' => __('Local'), 'production' => __('Production')],
                'fields' => [
                    ['key' => 'paytm_merchant_id', 'label' => __('Merchant ID'), 'secret' => false],
                    ['key' => 'paytm_merchant_key', 'label' => __('Merchant Key'), 'secret' => true],
                    ['key' => 'paytm_industry_type', 'label' => __('Industry Type'), 'secret' => false],
                ],
            ],
            [
                'id' => 'mollie',
                'name' => __('Mollie'),
                'enable_key' => 'is_mollie_enabled',
                'description_key' => 'mollie_unfo',
                'image_key' => 'mollie_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/mollie.png',
                'fields' => [
                    ['key' => 'mollie_api_key', 'label' => __('Mollie Api Key'), 'secret' => true],
                    ['key' => 'mollie_profile_id', 'label' => __('Mollie Profile ID'), 'secret' => false],
                    ['key' => 'mollie_partner_id', 'label' => __('Mollie Partner ID'), 'secret' => false],
                ],
            ],
            [
                'id' => 'coingate',
                'name' => __('Coingate'),
                'enable_key' => 'is_coingate_enabled',
                'description_key' => 'coingate_unfo',
                'image_key' => 'coingate_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/coingate.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'coingate_auth_token', 'label' => __('CoinGate Auth Token'), 'secret' => true],
                ],
            ],
            [
                'id' => 'sspay',
                'name' => __('Sspay'),
                'enable_key' => 'is_sspay_enabled',
                'description_key' => 'sspay_unfo',
                'image_key' => 'sspay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/sspay.png',
                'fields' => [
                    ['key' => 'sspay_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                    ['key' => 'sspay_category_code', 'label' => __('Category Code'), 'secret' => false],
                ],
            ],
            [
                'id' => 'toyyibpay',
                'name' => __('Toyyibpay'),
                'enable_key' => 'is_toyyibpay_enabled',
                'description_key' => 'toyyibpay_unfo',
                'image_key' => 'toyyibpay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/toyyibpay.png',
                'fields' => [
                    ['key' => 'toyyibpay_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                    ['key' => 'toyyibpay_category_code', 'label' => __('Category Code'), 'secret' => false],
                ],
            ],
            [
                'id' => 'paytabs',
                'name' => __('Paytab'),
                'enable_key' => 'is_paytabs_enabled',
                'description_key' => 'paytabs_unfo',
                'image_key' => 'paytabs_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paytabs.png',
                'fields' => [
                    ['key' => 'paytabs_profile_id', 'label' => __('Profile ID'), 'secret' => false],
                    ['key' => 'paytabs_server_key', 'label' => __('Paytab Server Key'), 'secret' => true],
                    ['key' => 'paytabs_region', 'label' => __('Paytab Region'), 'secret' => false],
                ],
            ],                        
            [
                'id' => 'iyzipay',
                'name' => __('IyziPay'),
                'enable_key' => 'is_iyzipay_enabled',
                'description_key' => 'iyzipay_unfo',
                'image_key' => 'iyzipay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/iyzipay.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'iyzipay_private_key', 'label' => __('Private Key'), 'secret' => true],
                    ['key' => 'iyzipay_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'payfast',
                'name' => __('PayFast'),
                'enable_key' => 'is_payfast_enabled',
                'description_key' => 'payfast_unfo',
                'image_key' => 'payfast_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/payfast.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'payfast_merchant_id', 'label' => __('Merchant ID'), 'secret' => false],
                    ['key' => 'payfast_merchant_key', 'label' => __('Merchant Key'), 'secret' => true],
                    ['key' => 'payfast_salt_passphrase', 'label' => __('Salt Passphrase'), 'secret' => true],
                ],
            ],
            [
                'id' => 'benefit',
                'name' => __('Benefit'),
                'enable_key' => 'is_benefit_enabled',
                'description_key' => 'benefit_unfo',
                'image_key' => 'benefit_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/benefit.png',
                'fields' => [
                    ['key' => 'benefit_private_key', 'label' => __('Benefit Key'), 'secret' => true],
                    ['key' => 'benefit_secret_key', 'label' => __('Benefit Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'cashfree',
                'name' => __('Cashfree'),
                'enable_key' => 'is_cashfree_enabled',
                'description_key' => 'cashfree_unfo',
                'image_key' => 'cashfree_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/cashfree.png',
                'fields' => [
                    ['key' => 'cashfree_key', 'label' => __('Cashfree Key'), 'secret' => false],
                    ['key' => 'cashfree_secret_key', 'label' => __('Cashfree Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'aamarpay',
                'name' => __('Aamarpay'),
                'enable_key' => 'is_aamarpay_enabled',
                'description_key' => 'aamarpay_unfo',
                'image_key' => 'aamarpay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/aamarpay.png',
                'fields' => [
                    ['key' => 'aamarpay_store_id', 'label' => __('Store ID'), 'secret' => false],
                    ['key' => 'aamarpay_signature_key', 'label' => __('Signature Key'), 'secret' => true],
                    ['key' => 'aamarpay_description', 'label' => __('Aamarpay Description'), 'secret' => false],
                ],
            ],
            [
                'id' => 'telegram',
                'name' => __('Telegram'),
                'enable_key' => 'is_telegram_enabled',
                'description_key' => 'telegram_unfo',
                'image_key' => 'telegram_image',
                'is_only_admin' => true,
                'image_default' => 'uploads/payment/telegram.png',
                'fields' => [
                    ['key' => 'telegram_access_token', 'label' => __('Telegram Access Token'), 'secret' => true],
                    ['key' => 'telegram_chat_id', 'label' => __('Telegram Chat ID'), 'secret' => false],
                ],
            ],
            [
                'id' => 'whatsapp',
                'name' => __('Whatsapp'),
                'enable_key' => 'is_whatsapp_enabled',
                'description_key' => 'whatsapp_unfo',
                'image_key' => 'whatsapp_image',
                'is_only_admin' => true,
                'image_default' => 'uploads/payment/whatsapp.png',
                'fields' => [
                    ['key' => 'whatsapp_number', 'label' => __('Whatsapp Number'), 'secret' => false],
                ],
            ],
            [
                'id' => 'paytr',
                'name' => __('Pay TR'),
                'enable_key' => 'is_paytr_enabled',
                'description_key' => 'paytr_unfo',
                'image_key' => 'paytr_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paytr.png',
                'fields' => [
                    ['key' => 'paytr_merchant_id', 'label' => __('Merchant ID'), 'secret' => false],
                    ['key' => 'paytr_merchant_key', 'label' => __('Merchant Key'), 'secret' => true],
                    ['key' => 'paytr_salt_key', 'label' => __('Salt Passphrase'), 'secret' => true],
                ],
            ],
            // RETIRED (RetiredGateways::PROVIDERS). Entry KEPT on purpose: deleting it would
            // orphan the stored credentials. annotateRetiredGateways() labels it and
            // RetiredGateways::disableIn() renders its toggle off.
            [
                'id' => 'yookassa',
                'name' => __('Yookassa'),
                'enable_key' => 'is_yookassa_enabled',
                'description_key' => 'yookassa_unfo',
                'image_key' => 'yookassa_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/yookassa.png',
                'fields' => [
                    ['key' => 'yookassa_shop_id_key', 'label' => __('Shop ID Key'), 'secret' => false],
                    ['key' => 'yookassa_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'Xendit',
                'name' => __('Xendit'),
                'enable_key' => 'is_Xendit_enabled',
                'description_key' => 'Xendit_unfo',
                'image_key' => 'Xendit_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/xendit.png',
                'fields' => [
                    ['key' => 'Xendit_api_key', 'label' => __('Xendit Api Key'), 'secret' => true],
                    ['key' => 'Xendit_token_key', 'label' => __('Xendit Token Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'midtrans',
                'name' => __('Midtrans'),
                'enable_key' => 'is_midtrans_enabled',
                'description_key' => 'midtrans_unfo',
                'image_key' => 'midtrans_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/midtrans.png',
                'fields' => [
                    ['key' => 'midtrans_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'nepalste',
                'name' => __('Nepalste'),
                'enable_key' => 'is_nepalste_enabled',
                'description_key' => 'nepalste_unfo',
                'image_key' => 'nepalste_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/nepalste.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'nepalste_public_key', 'label' => __('Public Key'), 'secret' => false],
                    ['key' => 'nepalste_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            // RETIRED (RetiredGateways::PROVIDERS). Entry KEPT -- see the note on 'yookassa'.
            [
                'id' => 'payhere',
                'name' => __('PayHere'),
                'enable_key' => 'is_payhere_enabled',
                'description_key' => 'payhere_unfo',
                'image_key' => 'payhere_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/payhere.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'payhere_merchant_id', 'label' => __('Merchant ID'), 'secret' => false],
                    ['key' => 'payhere_merchant_secret', 'label' => __('Merchant Secret'), 'secret' => true],
                    ['key' => 'payhere_app_id', 'label' => __('App ID'), 'secret' => false],
                    ['key' => 'payhere_app_secret', 'label' => __('App Secret'), 'secret' => true],
                ],
            ],
            [
                'id' => 'khalti',
                'name' => __('Khalti'),
                'enable_key' => 'is_khalti_enabled',
                'description_key' => 'khalti_unfo',
                'image_key' => 'khalti_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/khalti.png',
                'fields' => [
                    ['key' => 'khalti_public_key', 'label' => __('Public Key'), 'secret' => false],
                    ['key' => 'khalti_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'authorizenet',
                'name' => __('AuthorizeNet'),
                'enable_key' => 'is_authorizenet_enabled',
                'description_key' => 'authorizenet_unfo',
                'image_key' => 'authorizenet_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/authorizenet.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'authorizenet_login_id', 'label' => __('Merchant Login ID'), 'secret' => false],
                    ['key' => 'authorizenet_transaction_key', 'label' => __('Merchant Transaction Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'tap',
                'name' => __('Tap'),
                'enable_key' => 'is_tap_enabled',
                'description_key' => 'tap_unfo',
                'image_key' => 'tap_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/tap.png',
                'fields' => [
                    ['key' => 'tap_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'phonepe',
                'name' => __('PhonePe'),
                'enable_key' => 'is_phonepe_enabled',
                'description_key' => 'phonepe_unfo',
                'image_key' => 'phonepe_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/phonepe.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'phonepe_client_id', 'label' => __('Client ID'), 'secret' => false],
                    ['key' => 'phonepe_client_secret', 'label' => __('Client Secret'), 'secret' => true],
                    ['key' => 'phonepe_client_version', 'label' => __('Version'), 'secret' => false],
                ],
            ],
            [
                'id' => 'paddle',
                'name' => __('Paddle'),
                'enable_key' => 'is_paddle_enabled',
                'description_key' => 'paddle_unfo',
                'image_key' => 'paddle_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paddle.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'paddle_vendor_id', 'label' => __('Vendor ID'), 'secret' => false],
                    ['key' => 'paddle_vendor_auth_code', 'label' => __('Vendor Auth Code'), 'secret' => true],
                    ['key' => 'paddle_public_key', 'label' => __('Public Key'), 'secret' => false],
                ],
            ],
            [
                'id' => 'paiementpro',
                'name' => __('Paiement Pro'),
                'enable_key' => 'is_paiementpro_enabled',
                'description_key' => 'paiementpro_unfo',
                'image_key' => 'paiementpro_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paiementpro.png',
                'fields' => [
                    ['key' => 'paiementpro_merchant_id', 'label' => __('Merchant ID'), 'secret' => false],
                ],
            ],
            [
                'id' => 'fedpay',
                'name' => __('FedaPay'),
                'enable_key' => 'is_fedpay_enabled',
                'description_key' => 'fedpay_unfo',
                'image_key' => 'fedpay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/fedpay.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'fedpay_public_key', 'label' => __('Public Key'), 'secret' => false],
                    ['key' => 'fedpay_secret_key', 'label' => __('Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'cinetpay',
                'name' => __('CinetPay'),
                'enable_key' => 'is_cinetpay_enabled',
                'description_key' => 'cinet_pay_unfo',
                'image_key' => 'cinet_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/cinet.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'cinet_pay_site_id', 'label' => __('CinetPay Site ID'), 'secret' => false],
                    ['key' => 'cinet_pay_api_key', 'label' => __('CinetPay Api Key'), 'secret' => true],
                    ['key' => 'cinet_pay_secret_key', 'label' => __('CinetPay Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'Senangpay',
                'name' => __('SenangPay'),
                'enable_key' => 'is_Senangpay_enabled',
                'description_key' => 'senang_pay_unfo',
                'image_key' => 'senang_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/senang.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'senang_pay_merchant_id', 'label' => __('SenangPay Merchant ID'), 'secret' => false],
                    ['key' => 'senang_pay_secret_key', 'label' => __('SenangPay Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'cybersource',
                'name' => __('CyberSource'),
                'enable_key' => 'is_cybersource_enabled',
                'description_key' => 'cybersource_pay_unfo',
                'image_key' => 'cybersource_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/cybersource.png',
                'fields' => [
                    ['key' => 'cybersource_pay_merchant_id', 'label' => __('CyberSource Merchant ID'), 'secret' => false],
                    ['key' => 'cybersource_pay_secret_key', 'label' => __('CyberSource Secret Key'), 'secret' => true],
                    ['key' => 'cybersource_pay_api_key', 'label' => __('CyberSource Api Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'ozow',
                'name' => __('Ozow'),
                'enable_key' => 'is_ozow_enabled',
                'description_key' => 'ozow_pay_unfo',
                'image_key' => 'ozow_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/ozow.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'ozow_pay_Site_key', 'label' => __('Ozow Site Key'), 'secret' => true],
                    ['key' => 'ozow_pay_private_key', 'label' => __('Ozow Private Key'), 'secret' => true],
                    ['key' => 'ozow_pay_api_key', 'label' => __('Ozow Api Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'myfatoorah',
                'name' => __('MyFatoorah'),
                'enable_key' => 'is_myfatoorah_enabled',
                'description_key' => 'myfatoorah_pay_unfo',
                'image_key' => 'myfatoorah_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/myfatoorah.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'myfatoorah_pay_api_key', 'label' => __('MyFatoorah Api Key'), 'secret' => true],
                    ['key' => 'myfatoorah_pay_country_iso', 'label' => __('MyFatoorah Country ISO'), 'secret' => false],
                ],
            ],
            [
                'id' => 'easebuzz',
                'name' => __('Easebuzz'),
                'enable_key' => 'is_easebuzz_enabled',
                'description_key' => 'easebuzz_unfo',
                'image_key' => 'easebuzz_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/easebuzz.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'easebuzz_merchant_key', 'label' => __('Easebuzz Merchant Key'), 'secret' => true],
                    ['key' => 'easebuzz_salt_key', 'label' => __('Easebuzz Salt Key'), 'secret' => true],
                    ['key' => 'easebuzz_enviroment_name', 'label' => __('Easebuzz Enviroment Name'), 'secret' => false],
                ],
            ],
            [
                'id' => 'nmi',
                'name' => __('NMI'),
                'enable_key' => 'is_nmi_enabled',
                'description_key' => 'nmi_unfo',
                'image_key' => 'nmi_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/nmi.png',
                'fields' => [
                    ['key' => 'nmi_api_private_key', 'label' => __('NMI Api Private Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'payu',
                'name' => __('PayU'),
                'enable_key' => 'is_payu_enabled',
                'description_key' => 'payu_unfo',
                'image_key' => 'payu_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/payu.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'payu_merchant_key', 'label' => __('Merchant Key'), 'secret' => true],
                    ['key' => 'payu_salt_key', 'label' => __('Salt Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'paynow',
                'name' => __('Paynow'),
                'enable_key' => 'is_paynow_enabled',
                'description_key' => 'paynow_pay_unfo',
                'image_key' => 'paynow_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/paynow.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'paynow_pay_integration_id', 'label' => __('Paynow Integration ID'), 'secret' => false],
                    ['key' => 'paynow_pay_integration_key', 'label' => __('Paynow Integration Key'), 'secret' => true],
                    ['key' => 'paynow_pay_merchant_email', 'label' => __('Paynow Merchant Email'), 'secret' => false],
                ],
            ],
            [
                'id' => 'sofort',
                'name' => __('Sofort'),
                'enable_key' => 'is_sofort_enabled',
                'description_key' => 'sofort_unfo',
                'image_key' => 'sofort_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/sofort.png',
                'fields' => [
                    ['key' => 'sofort_publishable_key', 'label' => __('Sofort Publishable Key'), 'secret' => false],
                    ['key' => 'sofort_secret_key', 'label' => __('Sofort Secret Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'esewa',
                'name' => __('ESewa'),
                'enable_key' => 'is_esewa_enabled',
                'description_key' => 'esewa_unfo',
                'image_key' => 'esewa_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/esewa.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'esewa_merchant_key', 'label' => __('ESewa Merchant ID'), 'secret' => true],
                ],
            ],
            [
                'id' => 'dpopay',
                'name' => __('DPO Pay'),
                'enable_key' => 'is_dpopay_enabled',
                'description_key' => 'dpo_pay_unfo',
                'image_key' => 'dpo_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/dpo.png',
                'fields' => [
                    ['key' => 'dpo_pay_Company_Token', 'label' => __('Company Token'), 'secret' => true],
                    ['key' => 'dpo_pay_Service_Type', 'label' => __('Service Type'), 'secret' => false],
                ],
            ],
            [
                'id' => 'braintree',
                'name' => __('Braintree'),
                'enable_key' => 'is_braintree_enabled',
                'description_key' => 'braintree_pay_unfo',
                'image_key' => 'braintree_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/braintree.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'braintree_pay_merchant_id', 'label' => __('Braintree Merchant ID'), 'secret' => false],
                    ['key' => 'braintree_pay_public_key', 'label' => __('Braintree Public Key'), 'secret' => false],
                    ['key' => 'braintree_pay_private_key', 'label' => __('Braintree Private Key'), 'secret' => true],
                ],
            ],
            [
                'id' => 'powertranz',
                'name' => __('PowerTranz'),
                'enable_key' => 'is_powertranz_enabled',
                'description_key' => 'powertranz_pay_unfo',
                'image_key' => 'powertranz_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/powertranz.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'powertranz_pay_merchant_id', 'label' => __('PowerTranz Merchant ID'), 'secret' => false],
                    ['key' => 'powertranz_pay_processing_password', 'label' => __('PowerTranz Processing Password'), 'secret' => true],
                    ['key' => 'powertranz_pay_production_url', 'label' => __('PowerTranz Production url'), 'secret' => false],
                ],
            ],
            [
                'id' => 'sslcommerz',
                'name' => __('SSLCommerz'),
                'enable_key' => 'is_sslcommerz_enabled',
                'description_key' => 'sslcommerz_pay_unfo',
                'image_key' => 'sslcommerz_pay_image',
                'is_only_admin' => false,
                'image_default' => 'uploads/payment/sslcommerz.png',
                'mode_options' => ['sandbox' => __('Sandbox'), 'live' => __('Live')],
                'fields' => [
                    ['key' => 'sslcommerz_pay_store_id', 'label' => __('SSLCommerz Store ID'), 'secret' => false],
                    ['key' => 'sslcommerz_pay_secret_key', 'label' => __('SSLCommerz Secret Key'), 'secret' => true],
                ],
            ]
        ];
    }
}