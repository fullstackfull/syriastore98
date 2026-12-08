<?php

namespace App\Http\Controllers;

use App\Models\ShopifyConection;
use App\Models\User;
use App\Models\Customer;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class ShopifyCustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Shopify Customer')) {
            $setting = getAdminAllsetting();
            if(isset($setting['shopify_setting_enabled']) && $setting['shopify_setting_enabled'] == 'on')
            {
                try {
                    $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
                    $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url', $theme_name, getCurrentStore()));
                    $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token', $theme_name, getCurrentStore());

                    $response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/customers.json", $shopify_access_token);
                    if ($response == false) {
                        return redirect()->back()->with('error', 'Something went wrong.');
                    } else {
                        $customers = json_decode($response, true);

                        if (isset($customers['errors'])) {

                            $errorMessage = $customers['errors'];
                            return redirect()->back()->with('error', $errorMessage);
                        } else {
                            $upddata = Customer::get()->pluck('email')->toArray();
                        }
                    }

                    return  view('shopify.customer', compact('customers', 'upddata'));
                } catch (\Exception $e) {
                    return redirect()->back()->with('error', 'Something went wrong.');
                }
            } else {
                return redirect()->back()->with('error', __('Permission denied.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        
        if (auth()->user() && auth()->user()->isAbleTo('Create Shopify Customer')) {
            try {
                $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
                $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url', $theme_name, getCurrentStore()));
                $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token', $theme_name, getCurrentStore());

                $response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/customers.json?ids=$id", $shopify_access_token);
                if ($response == false) {
                    return redirect()->back()->with('error', 'Something went wrong.');
                } else {
                    $customer = json_decode($response, true);

                    if (isset($customer['errors'])) {

                        $errorMessage = $customer['errors'];
                        return redirect()->back()->with('error', $errorMessage);
                    } else {
                        if (isset($customer) && !empty($customer)) {

                            if (!empty($customer['customers'][0]['image']['src'])) {

                                $ImageUrl = $customer['customers'][0]['image']['src'];
                                $file_type = config('files_types');
                                $url = strtok($ImageUrl, '?');

                                foreach ($file_type as $f) {

                                    $name = basename($url, "." . $f);
                                }
                                $file_size = 0;
                                try{
                                    $file_url = str_replace("\0", '', $url);
                                    $get_file = \App\Services\SafeRemoteFetch::head($file_url);
                                    $file_size = $get_file->header('Content-Length');
                                } catch(\Exception $e)
                                {
                                    return redirect()->back()->with('error', $e->getMessage());
                                }
                                $result = Utility::updateStorageLimit(\Auth::user()->creatorId(), $file_size);
                                if ($result != 1) {
                                    return redirect()->back()->with('error', $result);
                                }
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);


                            } else {
                                $url  = asset(Storage::url('uploads/woocommerce.png'));
                                $name = 'woocommerce.png';
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);
                            }
                            if (!empty($customer)) {
                                $cutomer                = new Customer();
                                $cutomer->first_name    = $customer['customers'][0]['first_name'];
                                $cutomer->last_name     = $customer['customers'][0]['last_name'];
                                $cutomer->profile_image = $uplaod['url'];
                                $cutomer->email         = $customer['customers'][0]['email'];
                                $cutomer->type          = 'customer';
                                // A FIXED, PUBLIC PASSWORD IS NOT A PASSWORD -- see PaymentController::createCustomer.
                                // An imported customer never chose one, so a long random value leaves the
                                // account recoverable but not signable-into with a value from this repository.
                                $cutomer->password      = Hash::make(\Illuminate\Support\Str::random(64));
                                $cutomer->register_type = 'email';
                                $cutomer->mobile        = $customer['customers'][0]['phone'];
                                $cutomer->store_id      = getCurrentStore();
                                $cutomer->created_by    = auth()->user()->id;
                                $cutomer->save();

                                $Customer                   = new ShopifyConection();
                                $Customer->store_id         = getCurrentStore();
                                $Customer->module           = 'customer';
                                $Customer->shopify_id       = $customer['customers'][0]['id'];
                                $Customer->original_id      = $cutomer->id;

                                $Customer->save();

                                // P1-INV-13. The message said "We set customer password 1234." while the line
                                // above sets Hash::make(Str::random(64)). A merchant reading it would tell their
                                // customer a password that does not work, and it advertises a trivially guessable
                                // one. The Woocom twin already says only "Customer added successfully."
                                return redirect()->back()->with('success', __('Customer added successfully. The customer must use password reset to set a password.'));
                            } else {
                                return redirect()->back()->with('error', __('Customer Not Found.'));
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                // P1-INV-13. This reported EVERY failure as "This email already used." -- and that cause is
                // never the real one: `customers.email` carries NO unique index (no migration declares one),
                // so a duplicate e-mail does not throw, it inserts a second row. What actually reaches here
                // is a QueryException from save() (a NOT NULL column, an over-long value) or a null payload
                // field, reported to the merchant as a duplicate they do not have. Logged rather than guessed.
                \Log::error('Shopify customer import failed', [
                    'store_id' => getCurrentStore(),
                    'error' => $e->getMessage(),
                ]);

                return redirect()->back()->with('error', __('The customer could not be imported. The failure has been logged.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        
        if (auth()->user() && auth()->user()->isAbleTo('Edit Shopify Customer')) {
            try {
                $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
                $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url', $theme_name, getCurrentStore()));
                $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token', $theme_name, getCurrentStore());
                
                $response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/customers.json?ids=$id", $shopify_access_token);
                if ($response == false) {
                    return redirect()->back()->with('error', 'Something went wrong.');
                } else {
                    $customer = json_decode($response, true);

                    if (isset($customer['errors'])) {

                        $errorMessage = $customer['errors'];
                        return redirect()->back()->with('error', $errorMessage);
                    } else {
                        if (isset($customer) && !empty($customer)) {

                            if (!empty($customer['customers'][0]['image']['src'])) {

                                $ImageUrl = $customer['customers'][0]['image']['src'];
                                $file_type = config('files_types');
                                $url = strtok($ImageUrl, '?');

                                foreach ($file_type as $f) {

                                    $name = basename($url, "." . $f);
                                }
                                $file_size = 0;
                                try{
                                    $file_url = str_replace("\0", '', $url);
                                    $get_file = \App\Services\SafeRemoteFetch::head($file_url);
                                    $file_size = $get_file->header('Content-Length');
                                } catch(\Exception $e)
                                {
                                    return redirect()->back()->with('error', $e->getMessage());
                                }
                                $result = Utility::updateStorageLimit(\Auth::user()->creatorId(), $file_size);
                                if ($result != 1) {
                                    return redirect()->back()->with('error', $result);
                                }
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);
                            } else {
                                $url  = asset(Storage::url('uploads/woocommerce.png'));
                                $name = 'woocommerce.png';
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);
                            }
                            if (!empty($customer)) {
                                $upddata = ShopifyConection::where('store_id', getCurrentStore())->where('module', '=', 'customer')->where('shopify_id', $customer['customers'][0]['id'])->first();

                                /*
                                 * P1-INV-13 / DATA-001. This plucked `original_id` and called
                                 * `Customer::find($upddata)` with no check of either half.
                                 *
                                 * `Customer` IS in `config/tenancy.php`'s `scoped_models`, so unlike
                                 * the category and coupon handlers the global scope really does add a
                                 * predicate here -- and that is precisely why this was still a defect
                                 * rather than a safe accident. CLAUDE.md: `null_tenant => 'open'`
                                 * means the scope adds NOTHING when no tenant resolves, and "never
                                 * let the scope be your only tenant check". The handler's own
                                 * authorization was the scope and nothing else.
                                 *
                                 * The unconditional half was the null dereference: `pluck()->first()`
                                 * returns null for an unmapped Shopify id, `Customer::find(null)`
                                 * returns null, and `$cutomer->first_name = ...` threw -- reaching
                                 * the catch below, which until P1-INV-13 blamed a duplicate e-mail.
                                 *
                                 * `->first()` replaces `->pluck('original_id')->first()` because the
                                 * service takes the MAPPING ROW, as its three sibling handlers pass
                                 * it, and performs both checks in one place.
                                 */
                                $cutomer = \App\Services\ImportMappingOwnership::owned($upddata, Customer::class, getCurrentStore());

                                if (!$cutomer) {
                                    return redirect()->back()->with('error', __('Customer Not Found.'));
                                }

                                $cutomer->first_name    = $customer['customers'][0]['first_name'];
                                $cutomer->last_name     = $customer['customers'][0]['last_name'];
                                $cutomer->profile_image = $uplaod['url'];
                                $cutomer->email         = $customer['customers'][0]['email'];
                                $cutomer->type          = 'customer';
                                // A FIXED, PUBLIC PASSWORD IS NOT A PASSWORD -- see PaymentController::createCustomer.
                                // An imported customer never chose one, so a long random value leaves the
                                // account recoverable but not signable-into with a value from this repository.
                                $cutomer->password      = Hash::make(\Illuminate\Support\Str::random(64));
                                $cutomer->register_type = 'email';
                                $cutomer->mobile        = $customer['customers'][0]['default_address']['phone'];
                                $cutomer->save();

                                return redirect()->back()->with('success', __('Customer successfully update.'));
                            } else {
                                return redirect()->back()->with('error', __('Customer Not Found.'));
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                // P1-INV-13. This reported EVERY failure as "This email already used." -- and that cause is
                // never the real one: `customers.email` carries NO unique index (no migration declares one),
                // so a duplicate e-mail does not throw, it inserts a second row. What actually reaches here
                // is a QueryException from save() (a NOT NULL column, an over-long value) or a null payload
                // field, reported to the merchant as a duplicate they do not have. Logged rather than guessed.
                \Log::error('Shopify customer import failed', [
                    'store_id' => getCurrentStore(),
                    'error' => $e->getMessage(),
                ]);

                return redirect()->back()->with('error', __('The customer could not be imported. The failure has been logged.'));
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }
}
