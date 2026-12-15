<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Utility;
use App\Models\WoocommerceConection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Codexshaper\WooCommerce\Facades\Category as WooCategory;
use Yajra\DataTables\Facades\DataTables;

class WoocomCategoryController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Woocommerce Category'))
        {
            $setting = getAdminAllsetting();
            if(isset($setting['woocommerce_setting_enabled']) && $setting['woocommerce_setting_enabled'] == 'on')
            {
                try{
                    $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',  getCurrentStore()));
                    $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret', getCurrentStore());
                    $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key', getCurrentStore());

                    config(['woocommerce.store_url' => $woocommerce_store_url]);
                    config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
                    config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

                    // Fetch all products using pagination
                    $jsonData = collect(); // Initialize an empty collection
                    $page = 1;
                    $perPage = 100;
                    do {
                        // Fetch products from WooCommerce API, with pagination
                        $categories = WooCategory::all(['per_page' => $perPage, 'page' => $page]);
                        // $categories = $categories->filter(function ($category) {
                        //     return $category->parent == 0;
                        // });
                        $jsonData = $jsonData->merge($categories); // Append the new page data to the collection
                        $page++;
                    } while (count($categories) > 0); // Continue fetching until no products are returned

                    // Check if the request is for datatable
                    if (request()->ajax()) {                       
                        $upddata = WoocommerceConection::where('store_id',getCurrentStore())->where('module','=','category')->get()->pluck('woocomerce_id')->toArray();
                        return DataTables::of($jsonData)
                            ->addColumn('cover_image', function ($data) {
                                $imgSrc = !empty($data->image) ? get_file($data->image->src) : asset(Storage::url('uploads/woocommerce.png'));
                                return '<img src="' . e($imgSrc) . '" alt="" width="100" class="cover_img">';
                            })
                            // P1-SEC-80. WordPress returns a term's name entity-encoded (`Hats &amp; Caps`), so the name is DECODED to text here and then escaped once, by yajra, as every column that
                            // is not raw is. Without the decode the list would show the entity literally.
                            ->editColumn('name', fn ($data) => html_entity_decode((string) ($data->name ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                            ->addColumn('action', function ($data) use ($upddata) {
                                return view('woocommerce.category_action', compact('data','upddata'));
                            })
                            // P1-SEC-80. The category name comes from the merchant's WooCommerce shop: plain text, escaped by yajra.
                            ->rawColumns(['cover_image','action'])
                            ->make(true);
                    }
                   
                   
                    return view('woocommerce.category');

                }
                catch(\Exception $e){
                    return redirect()->back()->with('error' , __('Sometht ing wenwrong.'));
                }
            }else{
                return redirect()->back()->with('error', value: __('Permission denied.'));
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
        /*
         * P1-SEC-57 -- THE FETCH THAT WAS JUDGED AND NOT PINNED IS GONE, NOT HARDENED.
         *
         * This method used to run the stored WooCommerce base address through
         * `ImportStoreUrl::woocommerceBase()` -- which resolves the host, refuses private, loopback,
         * link-local and metadata answers, and then returns THE ORIGINAL STRING -- and hand that
         * string to `\Http::get()`. So the name was resolved a SECOND time by the client (rebinding),
         * and `\Http::get()` sets no redirect options, so Guzzle followed up to five hops and a
         * public host the caller controls could `302` the request onto any private address. That is
         * the P01-SEC-45 shape `OtpTransport` was written to end.
         *
         * IT WAS SCAFFOLDING, NOT A FEATURE, which is why it is removed rather than pinned.
         * Established before touching it: this method assigned `$jsonData` and returned NOTHING, so
         * the body reached no caller, view or table; `create()` above is an empty stub, so no form
         * posts here; no Blade names `woocom_category.store`; the three sibling importers' `store()`
         * -- coupon, customer, product -- are empty stubs too; and the category import the product
         * actually ships is `index()` and `show()`, both through the SDK and both behind their own
         * permission. This handler also carries NO permission check, so hardening the request would
         * have preserved a permission-free outbound dial that nothing consumes.
         *
         * The route is kept: `POST woocom_category` answered an empty 200 before and answers one
         * now, which is exactly what its three siblings answer.
         *
         * IF THE IMPORT IS EVER FINISHED HERE, the fetch must go through
         * `App\Services\SafeRemoteFetch::contents()` -- the house control, which judges and PINS
         * every hop and follows redirects by hand -- and never through `\Http` or `curl_init`
         * directly. `tests/Feature/Security/ImportStoreUrlPinnedFetchTest` holds this method's body
         * to that, and records what the eleven SDK read sites still carry.
         */
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request ,$id)
    {
         
        if (auth()->user() && auth()->user()->isAbleTo('Create Woocommerce Category'))
        {
            $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url', getCurrentStore()));
            $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret', getCurrentStore());
            $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key', getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

            $jsonData = WooCategory::find($id);
            
            if(!empty($jsonData['image']->src)) {

                $url = $jsonData['image']->src;
                $file_type = config('files_types');

                foreach($file_type as $f){
                    $name = basename($url, ".".$f);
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
                $file2 = rand(10,100).'_'.time() . "_" . $name;
                $path = 'uploads/' . getCurrentStore();
                $uplaod =Utility::upload_woo_file($url,$file2,$path);
            }
            else{
                $url  = asset(Storage::url('uploads/woocommerce.png'));
                $name = 'woocommerce.png';
                $file2 = rand(10,100).'_'.time() . "_" . $name;
                $path = 'uploads/' . getCurrentStore();
                $uplaod =Utility::upload_woo_file($url,$file2,$path);


            }
            if (!empty($jsonData)) {

            $data               = new Category();
            $data->name         = $jsonData['name'];
            $data->slug         = 'collections/' . strtolower(preg_replace("/[^\w]+/", "-", $jsonData['name']));
            $data->image_url    = $uplaod['full_url'];
            $data->image_path   = $uplaod['url'];
            $data->icon_path    = $uplaod['url'];
            $data->trending     = 0;
            $data->status       = 1;
            $data->store_id     = getCurrentStore();
            $data->save();

            $connection                = new WoocommerceConection();
            $connection->store_id      = getCurrentStore();
            $connection->module        = 'category';
            $connection->woocomerce_id = $jsonData['id'];
            $connection->original_id   = $data->id;
            $connection->save();

            return redirect()->back()->with('success', __('Category successfully created.'));
            } else {
                return redirect()->back()->with('error', __('Category Not Found.'));
            }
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
         
        if (auth()->user() && auth()->user()->isAbleTo('Edit Woocommerce Category'))
        {
            $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url', getCurrentStore()));
            $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret', getCurrentStore());
            $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key', getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);

            $jsonData = WooCategory::find($id);
            
            $store_id = getStoreById(getCurrentStore());
            $upddata = WoocommerceConection::where('store_id',getCurrentStore())->where('module','=','category')->where('woocomerce_id' , $id)->first();
            // P1-INV-13: a missing mapping, or a category of another store, is refused before anything is fetched or written
            $mainCategory = \App\Services\ImportMappingOwnership::owned($upddata, Category::class, getCurrentStore());
            if (!$mainCategory) {
                return redirect()->back()->with('error', __('Category Not Found.'));
            }

            if(!empty($jsonData['image']->src)) {

                $url = $jsonData['image']->src;
                $file_type = config('files_types');

                foreach($file_type as $f){
                    $name = basename($url, ".".$f);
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
                $file2 = rand(10,100).'_'.time() . "_" . $name;
                $path = 'uploads/' . getCurrentStore();
                $uplaod =Utility::upload_woo_file($url,$file2,$path);
            }
            else{
                $url  = asset(Storage::url('uploads/woocommerce.png'));
                $name = 'woocommerce.png';
                $file2 = rand(10,100).'_'.time() . "_" . $name;
                $path = 'uploads/' . getCurrentStore();
                $uplaod =Utility::upload_woo_file($url,$file2,$path);

            }

            if (!empty($jsonData)) {
                // the resolved category is UPDATED; this used to build `new Category()` and so INSERTED a duplicate on every re-sync
                $mainCategory->name         = $jsonData['name'];
                $mainCategory->slug         = 'collections/' . strtolower(preg_replace("/[^\w]+/", "-", $jsonData['name']));
                $mainCategory->image_url    = $uplaod['full_url'];
                $mainCategory->image_path   = $uplaod['url'];
                $mainCategory->icon_path    = $uplaod['url'];
                $mainCategory->trending     = 0;
                $mainCategory->status       = 1;
                $mainCategory->save();
                return redirect()->back()->with('success', __('Category update successfully.'));
            } else {
                return redirect()->back()->with('error', __('Category Not Found.'));
            }

        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
}
