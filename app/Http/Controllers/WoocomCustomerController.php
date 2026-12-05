<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Customer as NewCustomer;
use App\Models\Utility;
use App\Models\WoocommerceConection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Codexshaper\WooCommerce\Facades\Customer;
use Yajra\DataTables\Facades\DataTables;

class WoocomCustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Woocommerce Customer'))
        {
            $setting = getAdminAllsetting();
            if(isset($setting['woocommerce_setting_enabled']) && $setting['woocommerce_setting_enabled'] == 'on')
            {
                try{
                    $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
                    $woocommerce_store_url = \App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',$theme_name, getCurrentStore()));
                    $woocommerce_consumer_secret = Utility::GetValueByName('woocommerce_consumer_secret',$theme_name, getCurrentStore());
                    $woocommerce_consumer_key = Utility::GetValueByName('woocommerce_consumer_key',$theme_name, getCurrentStore());

                    config(['woocommerce.store_url' => $woocommerce_store_url]);
                    config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
                    config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

                    // Fetch all products using pagination
                    $jsonData = collect(); // Initialize an empty collection
                    $page = 1;
                    $perPage = 100;
                    do {
                        // Fetch products from WooCommerce API, with pagination
                        $customers = Customer::all(['per_page' => $perPage, 'page' => $page]);
                        $jsonData = $jsonData->merge($customers); // Append the new page data to the collection
                        $page++;
                    } while (count($customers) > 0); // Continue fetching until no products are returned

                    // Check if the request is for datatable
                    if (request()->ajax()) {
                        $upddata = WoocommerceConection::where('store_id',getCurrentStore())->where('module','=','customer')->get()->pluck('woocomerce_id')->toArray();
                        return DataTables::of($jsonData)
                            ->addColumn('customer_image', function ($customer) {
                                $imgSrc = !empty($customer->avatar_url) ? get_file($customer->avatar_url) : asset(Storage::url('uploads/woocommerce.png'));
                                return '<img src="' . e($imgSrc) . '" alt="" width="100" class="cover_img">';
                            })                            
                            ->editColumn('phone', function ($customer) {
                                return !empty($customer->billing) ? $customer->billing->phone : ($customer->shipping->phone ?? '-');
                            })
                            // P1-SEC-80. WordPress returns a user's name entity-encoded: decode to text here, and yajra escapes once.
                            ->editColumn('first_name', fn ($customer) => html_entity_decode((string) ($customer->first_name ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                            ->addColumn('action', function ($customer) use ($upddata) {
                                return view('woocommerce.customer_action', compact('customer','upddata'));
                            })
                            // P1-SEC-80. These rows come from the merchant's WooCommerce shop, where the SHOPPERS chose their names and e-mail addresses: plain text, escaped by yajra.
                            ->rawColumns(['customer_image','action'])
                            ->make(true);
                    }

                    return view('woocommerce.customer');
                }
                catch(\Exception $e){
                    return redirect()->back()->with('error' , 'Something went wrong.');
                }
            }else{
                return redirect()->back()->with('error', __('Permission denied.'));
            }
        }
        else
        {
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
    public function show(Request $request ,$id)
    {
         
        if(auth()->user() && auth()->user()->isAbleTo('Create Woocommerce Customer'))
        {
            $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
            $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',$theme_name, getCurrentStore()));
            $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret',$theme_name, getCurrentStore());
            $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key',$theme_name, getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

            $jsonData = Customer::find($id);

            if(!empty($jsonData['avatar_url'])) {

                $url = $jsonData['avatar_url'];
                $file_type = config('files_types');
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
                $name ='avtar.png';
                $file2 = rand(10,100).'_'.time() . "_" . $name;
                $path = 'uploads/' . getCurrentStore() .'/customerprofile/';
                $uplaod =Utility::upload_woo_file($url,$file2,$path);
            }
            try {

                $cutomer                = new NewCustomer();
                $cutomer->first_name    = $jsonData['first_name'];
                $cutomer->last_name     = $jsonData['last_name'];
                $cutomer->profile_image = $uplaod['url'] ?? null;   // the payload may carry no avatar (then $uplaod is never set)
                $cutomer->email         =$jsonData['email'];
                $cutomer->type          ='customer';
                // A FIXED, PUBLIC PASSWORD IS NOT A PASSWORD -- see PaymentController::createCustomer.
                                // An imported customer never chose one, so a long random value leaves the
                                // account recoverable but not signable-into with a value from this repository.
                                $cutomer->password      = Hash::make(\Illuminate\Support\Str::random(64));
                $cutomer->register_type = 'email';
                $cutomer->mobile        = !empty($jsonData['billing']) ? $jsonData['billing']->phone : $jsonData['shipping']->phone;
                $cutomer->store_id      = getCurrentStore();
                $cutomer->created_by    = auth()->user()->id;
                $cutomer->save();

                $Cutomer                    = new WoocommerceConection();
                $Cutomer->store_id          = getCurrentStore();
                $Cutomer->module            = 'customer';
                $Cutomer->woocomerce_id     = $jsonData['id'];
                $Cutomer->original_id       = $cutomer->id;
                $Cutomer->save();
                
                return redirect()->back()->with('success', __('Customer added successfully.'));
            }
            catch(\Exception $e){
                    // P1-INV-13. TWO defects in one line. (a) a FAILURE was flashed as `success`, so the
                    // merchant was told the import worked; (b) every failure was labelled "This email alredy
                    // use.", and that cause is never the real one -- `customers.email` carries NO unique index
                    // (no migration declares one), so a duplicate e-mail does not throw, it inserts a second
                    // row. What reaches here is a QueryException from save() or a null payload field. Flashed
                    // as an error and logged instead of guessed at.
                    \Log::error('WooCommerce customer import failed', [
                        'store_id' => getCurrentStore(),
                        'error' => $e->getMessage(),
                    ]);

                    return redirect()->back()->with('error', __('The customer could not be imported. The failure has been logged.'));
            }
            return redirect()->back()->with('success', __('Customer added successfully.'));

        }
        else
        {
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
         
        if(auth()->user() && auth()->user()->isAbleTo('Edit Woocommerce Customer'))
        {
            $theme_name = !empty(APP_THEME()) ? APP_THEME() : env('DATA_INSERT_APP_THEME');
            $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',$theme_name, getCurrentStore()));
            $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret',$theme_name, getCurrentStore());
            $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key',$theme_name, getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

            $jsonData = Customer::find($id);

            try{

                $store_id = getStoreById(getCurrentStore());
                $upddata = WoocommerceConection::where('store_id',getCurrentStore())->where('module','=','customer')->where('woocomerce_id' , $id)->first();
                // P1-INV-13: the handler checks, it does not lean on the Customer global scope (which adds no predicate where no tenant resolves,
                // and which is a one-line allowlist away from being removed). A missing mapping or a customer of another store is refused with its
                // own message -- not the 'email already used' this try/catch used to turn every failure into.
                $cutomer = \App\Services\ImportMappingOwnership::owned($upddata, NewCustomer::class, getCurrentStore());
                if (!$cutomer) {
                    return redirect()->back()->with('error', __('Customer Not Found.'));
                }

                if(!empty($jsonData['avatar_url'])) {
                    $url = $jsonData['avatar_url'];
                    $file_type = config('files_types');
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
                    $name ='avtar.png';
                    $file2 = rand(10,100).'_'.time() . "_" . $name;
                    $path = 'uploads/' . getCurrentStore() .'/customerprofile';
                    $uplaod =Utility::upload_woo_file($url,$file2,$path);
                }
                if (!empty($jsonData)) {
                    $cutomer->first_name    = $jsonData['first_name'];
                    $cutomer->last_name     = $jsonData['last_name'];
                    $cutomer->profile_image = $uplaod['url'] ?? $cutomer->profile_image;   // no avatar in the payload: keep the one there is
                    $cutomer->email         =$jsonData['email'];
                    $cutomer->type          ='customer';
                    $cutomer->register_type = 'email';
                    $cutomer->mobile        = !empty($jsonData['billing']) ? $jsonData['billing']->phone : $jsonData['shipping']->phone;
                    // no `store_id` / `created_by` write: an UPDATE must not re-own or re-attribute the customer
                    $cutomer->save();

                    return redirect()->back()->with('success', __('Customer successfully updated.'));

                } else {
                    return redirect()->back()->with('error', __('Customer Not Found.'));
                }
            }
            catch(\Exception $e){
                // P1-INV-13, the UPDATE path. Same mislabel as the create path: a duplicate e-mail cannot be
                // the cause, because `customers.email` carries no unique index. Found by the ratchet in
                // ImportCustomerFailureReportingTest after my own census of these arms missed this one --
                // I had keyed it on the create-path's catch shape and this one is spelled differently.
                \Log::error('WooCommerce customer update failed', [
                    'store_id' => getCurrentStore(),
                    'error' => $e->getMessage(),
                ]);

                return redirect()->back()->with('error', __('The customer could not be updated. The failure has been logged.'));
            }
        }
        else
        {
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
        //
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
