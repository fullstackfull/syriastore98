<?php

namespace App\Http\Controllers;

use App\Models\Coupon;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use App\Models\WoocommerceConection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Codexshaper\WooCommerce\Facades\Product;
use Codexshaper\WooCommerce\Facades\Variation;
use Codexshaper\WooCommerce\Facades\Category;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;
use Yajra\DataTables\Facades\DataTables;

class WoocomProductController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if(auth()->user() && auth()->user()->isAbleTo('Manage Woocommerce Product'))
        {
        $setting = getAdminAllsetting();
        if(isset($setting['woocommerce_setting_enabled']) && $setting['woocommerce_setting_enabled'] == 'on')
        {
            try{               
                $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',getCurrentStore()));
                $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret',getCurrentStore());
                $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key',getCurrentStore());

                config(['woocommerce.store_url' => $woocommerce_store_url]);
                config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
                config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);
                // Fetch all products using pagination
                $jsonData = collect(); // Initialize an empty collection
                $page = 1;
                $perPage = 100;
                do {
                    // Fetch products from WooCommerce API, with pagination
                    $products = Product::all(['per_page' => $perPage, 'page' => $page]);
                    $jsonData = $jsonData->merge($products); // Append the new page data to the collection
                    $page++;
                } while (count($products) > 0); // Continue fetching until no products are returned

                // Check if the request is for datatable
                if (request()->ajax()) {
                    $upddata = WoocommerceConection::where('store_id',getCurrentStore())->where('module','=','product')->get()->pluck('woocomerce_id')->toArray();
                    return DataTables::of($jsonData)
                        ->addColumn('cover_image', function ($data) {
                            $imgSrc = !empty($data->images) ? get_file($data->images['0']->src) : asset(Storage::url('uploads/woocommerce.png'));
                            return '<img src="' . e($imgSrc) . '" alt="" width="100" class="cover_img">';
                        })   
                        // P1-SEC-80. WordPress returns names entity-encoded (`Hats &amp; Caps`): decode to text here, and yajra escapes once.
                        ->editColumn('name', fn ($data) => html_entity_decode((string) ($data->name ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                        ->editColumn('category_name', function ($data) {
                            return html_entity_decode((string) ($data->categories['0']->name ?? '-'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        })      
                        ->addColumn('action', function ($customer) use ($upddata) {
                            return view('woocommerce.product_action', compact('customer','upddata'));
                        })
                        // P1-SEC-80. The name, the category name and the price come from the merchant's WooCommerce shop: plain text, escaped by yajra.
                        ->rawColumns(['cover_image','action'])
                        ->make(true);
                }
                return view('woocommerce.product');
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
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(Request $request, $id)
    {
        
        if(auth()->user() && auth()->user()->isAbleTo('Create Woocommerce Product'))
        {
            $user = auth()->user();
            // P1-SEC-64b (f): the merchant's own plan, never the operator's (`QuotaOwner::forActor()`).
            $entitlements = \App\Support\Saas\PlanEntitlements::forActor($user);
            if (! $entitlements->allowsOneMore($entitlements::PRODUCTS, (float) $user->countProducts())) {
                return redirect()->back()->with('error', __('Your Product limit is over, Please upgrade plan'));
            }
            
            $woocommerce_store_url =\App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url', getCurrentStore()));
            $woocommerce_consumer_secret =Utility::GetValueByName('woocommerce_consumer_secret', getCurrentStore());
            $woocommerce_consumer_key =Utility::GetValueByName('woocommerce_consumer_key', getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);
            $jsonData = Product::find($id);
            
            $variations = [];
            if (isset($jsonData['variations']) && count($jsonData['variations']) > 0) {
                
                foreach ($jsonData['variations'] as $variationId) {
                   $variations[] = Variation::find($jsonData['id'],$variationId);
                }
            }
           
            $woocommerceConectionQuery = WoocommerceConection::query();
            if (isset($jsonData['categories']) && count($jsonData['categories']) > 0) {
                $parent = $child= false;
                $categoryId = $subCatgoryId = 0;
                foreach ($jsonData['categories'] as $category) {
                   $category = Category::find($category->id);
                    if ($category['parent'] == 0) {
                        $exitsCategory = (clone $woocommerceConectionQuery)->where('store_id',getCurrentStore())->where('module','=','category')->where('woocomerce_id' , $category['id'])->first();
                        /*
                         * P1-INV-13 / DATA-001. The mapping query above IS scoped to this store and
                         * null-guarded, so this was the weakest member of the family -- but
                         * `woocommerce_conections.original_id` is a bare integer with NO foreign key
                         * (this controller's own `edit()` says so), and `Category` adds no predicate
                         * for any principal, so a mapping row this store owns can still name another
                         * store's category. Taking `original_id` on trust put that foreign
                         * `category_id` on a product being created in THIS store: a cross-tenant
                         * foreign key rather than a cross-tenant rewrite, which is why it survived
                         * the round of fixes that corrected `edit()` twenty lines below.
                         *
                         * `owned()` returns null for a foreign or deleted category, `$parent` stays
                         * false, and the handler takes its existing "Add Woocommerce Product Category."
                         * refusal -- the correct answer to "import this product into a category you do
                         * not own", and no new branch.
                         */
                        $ownedCategory = \App\Services\ImportMappingOwnership::owned($exitsCategory, \App\Models\Category::class, getCurrentStore());
                        if($ownedCategory) {
                            $parent = true;
                            $categoryId = $ownedCategory->id;
                        }                     
                    } 
                }
                if(!$parent) {
                    return redirect()->back()->with('error', __('Add Woocommerce Product Category.'));
                }
            } else {
                return redirect()->back()->with('error', __('Add Woocommerce Product Category.'));
            }

            // Create Product Attribute
            $attribute = $this->createProductAttribute($jsonData['attributes'], $jsonData['default_attributes']);
            
            if(!empty($jsonData['regular_price']) && !empty($jsonData['sale_price']) ){
                $discount_amount =$jsonData['regular_price'] - $jsonData['sale_price'];
            }
            else{
                $discount_amount = 0;
            }

            if(!empty($jsonData['images'][0]->src)) {
                $url = $jsonData['images'][0]->src;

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
                $uplaod = Utility::upload_woo_file($url,$file2,$path);
            }
            else{

                $url    = asset(Storage::url('uploads/woocommerce.png'));
                $name   = 'woocommerce.png';
                $file2  = rand(10,100).'_'.time() . "_" . $name;
                $path   = 'uploads/' . getCurrentStore();
                $uplaod = Utility::upload_woo_file($url,$file2,$path);

            }

            if (!empty($jsonData)) {
                $product                        = new \App\Models\Product();
                $product->name                  = $jsonData['name'];
                $product->slug                  = $jsonData['slug'];
                $product->description           = strip_tags($jsonData['description']);
                $product->specification           = $jsonData['short_description'];
                
                $product->cover_image_path      = $uplaod['url'];
                $product->cover_image_url       = $uplaod['full_url'];
                $product->category_id       = $categoryId;
                $product->variant_product       = (count($variations) > 0) ? 1 : 0;
                $product->product_stock         = !empty($jsonData['stock_quantity']) ? $jsonData['stock_quantity'] : 0;
                $product->slug                  = str_replace(' ','_', strtolower($jsonData['name']));
                $product->price                 = $jsonData['price'];
                $product->attribute_id          = $attribute['id'] ?? null;
                $product->store_id              = getCurrentStore();
                $product->created_by            = auth()->user()->id;

                if (! $entitlements->saveOneMore($entitlements::PRODUCTS, $product)) {
                    \App\Services\StoredUpload::discard($user->creatorId(), (float) ($file_size ?? 0), $uplaod['url'] ?? null);

                    return redirect()->back()->with('error', __('Your Product limit is over, Please upgrade plan'));
                }

                /*
                 * `INV-003` -- AND THIS DOOR IS THE REASON THE RECORD EXISTS AT ALL.
                 *
                 * Measured 2026-12-06: this file called NOTHING. Not `StockMovement::record()`
                 * (`grep -c` answered 0), not `CatalogueAudit` (the IAM-004 seam has call sites on
                 * the two panel doors and none here). So an import that overwrote a merchant's
                 * carefully counted shelf with a figure from a WooCommerce store left no trace
                 * anywhere in this application, and the merchant's only way to find out was to
                 * remember the old number.
                 *
                 * The external id goes in the note, because *"an import did it"* and *"THIS
                 * WooCommerce product did it"* are different amounts of help when a merchant is
                 * deciding whether to reconnect the channel.
                 */
                \App\Services\StockCorrections::noteProductFigure(
                    $product,
                    \App\Services\StockCorrections::SOURCE_WOOCOMMERCE_IMPORT,
                    \App\Services\StockCorrections::EVENT_PRODUCT_CREATE,
                    null,
                    isset($jsonData['id']) && is_scalar($jsonData['id'])
                        ? 'woocommerce:' . $jsonData['id']
                        : null
                );

                $products                    = new WoocommerceConection();
                $products->store_id          = getCurrentStore();
                $products->module            = 'product';
                $products->woocomerce_id     = $jsonData['id'];
                $products->original_id       = $product->id;
                $products->save();

                if(empty($jsonData['images'][1])){
                    $url  = asset(Storage::url('uploads/woocommerce.png'));
                    $name = 'woocommerce.png';
                    $file2 = rand(10,100).'_'.time() . "_" . $name;
                    $path = 'uploads/' . getCurrentStore();
                    $ulpaod =Utility::upload_woo_file($url,$file2,$path);

                    $ProductImage = new ProductImage();
                    $ProductImage->product_id = $product->id;
                   
                    $ProductImage->image_path = $ulpaod['url'];
                    $ProductImage->image_url  = $ulpaod['full_url'];
                    $ProductImage->store_id   = getCurrentStore();
                    $ProductImage->save();
                }else{
                    for ($i = 1; $i < count($jsonData['images']); $i++) {
                        $image = $jsonData['images'][$i];
                        $id = $image->id;
                        $dateCreated = $image->date_created;
                        $src = $image->src;

                        $url = $src;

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
                        $subimg =Utility::upload_woo_file($url,$file2,$path);

                        $ProductImage = new ProductImage();
                        $ProductImage->product_id = $product->id;
                       
                        $ProductImage->image_path = $subimg['url'];
                        $ProductImage->image_url  = $subimg['full_url'];
                        $ProductImage->store_id   = getCurrentStore();
                        $ProductImage->save();
                    }

                }

                if (isset($attribute['variant']) && !empty($attribute['variant'])) {
                    // Create Product Variations
                    $this->createProductVariant($product, $variations, $attribute['variant'] ?? null);

                }
                return redirect()->back()->with('success', __('Product successfully Add.'));

            } else {
                return redirect()->back()->with('error', __('Product Not Found.'));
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
        
        if(auth()->user() && auth()->user()->isAbleTo('Edit Woocommerce Product'))
        {
            $woocommerce_store_url = \App\Services\ImportStoreUrl::woocommerceBase(Utility::GetValueByName('woocommerce_store_url',getCurrentStore()));
            $woocommerce_consumer_secret = Utility::GetValueByName('woocommerce_consumer_secret',getCurrentStore());
            $woocommerce_consumer_key = Utility::GetValueByName('woocommerce_consumer_key',getCurrentStore());

            config(['woocommerce.store_url' => $woocommerce_store_url]);
            config(['woocommerce.consumer_key' => $woocommerce_consumer_key]);
            config(['woocommerce.consumer_secret' => $woocommerce_consumer_secret]);
            $jsonData = Product::find($id);
            
            $variations = [];
            if (isset($jsonData['variations']) && count($jsonData['variations']) > 0) {
                
                foreach ($jsonData['variations'] as $variationId) {
                   $variations[] = Variation::find($jsonData['id'],$variationId);
                }
            }

            $woocommerceConectionQuery = WoocommerceConection::query();
            if (isset($jsonData['categories']) && count($jsonData['categories']) > 0) {
                $parent = $child= false;
                $categoryId = $subCatgoryId = 0;
                foreach ($jsonData['categories'] as $category) {
                   $category = Category::find($category->id);
                    if ($category['parent'] == 0) {
                        $exitsCategory = (clone $woocommerceConectionQuery)->where('store_id',getCurrentStore())->where('module','=','category')->where('woocomerce_id' , $category['id'])->first();
                        /*
                         * P1-INV-13 / DATA-001. The mapping query above IS scoped to this store and
                         * null-guarded, so this was the weakest member of the family -- but
                         * `woocommerce_conections.original_id` is a bare integer with NO foreign key
                         * (this controller's own `edit()` says so), and `Category` adds no predicate
                         * for any principal, so a mapping row this store owns can still name another
                         * store's category. Taking `original_id` on trust put that foreign
                         * `category_id` on a product being created in THIS store: a cross-tenant
                         * foreign key rather than a cross-tenant rewrite, which is why it survived
                         * the round of fixes that corrected `edit()` twenty lines below.
                         *
                         * `owned()` returns null for a foreign or deleted category, `$parent` stays
                         * false, and the handler takes its existing "Add Woocommerce Product Category."
                         * refusal -- the correct answer to "import this product into a category you do
                         * not own", and no new branch.
                         */
                        $ownedCategory = \App\Services\ImportMappingOwnership::owned($exitsCategory, \App\Models\Category::class, getCurrentStore());
                        if($ownedCategory) {
                            $parent = true;
                            $categoryId = $ownedCategory->id;
                        }                     
                    }
                }
                if(!$parent) {
                    return redirect()->back()->with('error', __('Add Woocommerce Product Category.'));
                }
            } else {
                return redirect()->back()->with('error', __('Add Woocommerce Product Category.'));
            }

            // Create Product Attribute
            $attribute = $this->createProductAttribute($jsonData['attributes'], $jsonData['default_attributes']);
            
            if(!empty($jsonData['images'][0]->src)) {
                $url = $jsonData['images'][0]->src;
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
            /*
             * THE MAPPING LOOKUP CARRIES THE STORE PREDICATE ITS SIBLINGS ALREADY HAD. P1-INV-04.
             *
             * This resolved the LOCAL product from a REMOTE WooCommerce id with no tenant
             * predicate, while the category lookup eleven lines above (:325) has
             * `->where('store_id', getCurrentStore())` and the Shopify twin
             * (ShopifyProductController:533) has it too -- an omission, not a design.
             *
             * WooCommerce product ids are per-store and sequential, so two merchants using the
             * integration collide as a matter of course: both have a product 42. `->first()` has
             * no ordering, so which tenant's row won was arbitrary.
             *
             * REPRODUCED BY EXECUTION (S37-4 was previously code-verified only):
             * tests/Feature/Security/WoocomProductOwnershipTest.php measured store B's product
             * moving store_id 2 -> 1, renamed, restocked and re-attributed to merchant A.
             */
            $woocommerceProduct = (clone $woocommerceConectionQuery)
                ->where('store_id', getCurrentStore())
                ->where('module', 'product')
                ->where('woocomerce_id', $jsonData['id'])
                ->first();

            /*
             * NULL GUARD, newly load-bearing. `->first()` could already return null for an
             * unmapped remote id and `$woocommerceProduct->original_id` then raised "Attempt to
             * read property on null" -- a 500 on bad input. Adding the store predicate makes a
             * FOREIGN id resolve to null too, so the refusal has to be here or a denial would
             * surface as a crash. Same message as this controller's other not-found branch
             * (:281), so a foreign id is indistinguishable from an absent one.
             */
            if (empty($woocommerceProduct)) {
                return redirect()->back()->with('error', __('Product Not Found.'));
            }

            $original_id = $woocommerceProduct->original_id;
            $product = \App\Models\Product::find($original_id);

            /*
             * AND THE RESOLVED PRODUCT IS CHECKED TOO, because the mapping row and the product
             * are separate facts: `woocommerce_conections.original_id` is a bare integer with no
             * foreign key (2024_01_30_050713_create_woocommerce_conections_table.php:20), so a
             * row scoped to this store can still point at a product that was deleted, or at
             * another tenant's product if a mapping row was ever written with the wrong id. The
             * ownership of the PRODUCT is what the write needs to be authorised against.
             */
            if (empty($product) || (int) $product->store_id !== (int) getCurrentStore()) {
                \Illuminate\Support\Facades\Log::warning(
                    'woocommerce product edit refused: the mapped product is not in this store',
                    [
                        'woocomerce_id' => $jsonData['id'],
                        'original_id' => $original_id,
                        'product_store_id' => $product->store_id ?? null,
                        'current_store' => getCurrentStore(),
                        'user_id' => optional(auth()->user())->id,
                    ]
                );

                return redirect()->back()->with('error', __('Product Not Found.'));
            }
            $discount_amount = (!empty($jsonData['regular_price']) ? $jsonData['regular_price'] : 0) - (!empty($jsonData['sale_price']) ? $jsonData['sale_price'] : 0);

           
            if (!empty($jsonData)) {
                $product->name                  = $jsonData['name'];
                $product->slug                  = $jsonData['slug'];
                $product->description           = strip_tags($jsonData['description']);
                $product->specification           = $jsonData['short_description'];
                
                $product->cover_image_path      = $uplaod['url'];
                $product->cover_image_url       = $uplaod['full_url'];
                $product->category_id       = $categoryId;
                $product->variant_product       = (count($variations) > 0) ? 1 : 0;
                $product->slug                  = str_replace(' ','_', strtolower($jsonData['name']));
                $product->attribute_id          = $attribute['id'] ?? null;

                /*
                 * `CHAN-001`..`CHAN-004` OBLIGATION 2 -- «مزامنة ثنائية محكومة مع ملكية واضحة
                 * للبيانات.» / GOVERNED two-way sync with CLEAR data ownership.
                 *
                 * The same change as `ShopifyProductController::edit()`, for the same reason and
                 * with the same two columns: this is the RESYNC path, so `product_stock` and
                 * `price` were being assigned straight from the WooCommerce payload over the
                 * merchant's own figures, with no rule deciding that they may be.
                 *
                 * **TODAY'S BEHAVIOUR IS UNCHANGED.** `UNREGISTERED_AUTHORITY` is `channel` and no
                 * channel is registered in production, so both columns are still written; a channel
                 * registered through the registry defaults the other way. The default itself is the
                 * owner's decision (`J290`), not this lane's.
                 *
                 * `show()`'s create path still assigns them directly: ownership governs an
                 * OVERWRITE, and a first import has no platform value to protect.
                 */
                (new \App\Support\Channels\ChannelDataOwnership(\Illuminate\Support\Facades\DB::connection()))
                    ->applyInbound($product, (int) $product->store_id, 'woocommerce', 'products', [
                        'product_stock' => !empty($jsonData['stock_quantity']) ? $jsonData['stock_quantity'] : 0,
                        'price' => $jsonData['price'],
                    ]);

                /*
                 * store_id AND created_by ARE NO LONGER WRITTEN HERE. P1-INV-04 acceptance:
                 * "no code path reassigns an existing product's store_id".
                 *
                 * This is an UPDATE path -- the product already exists and already belongs to a
                 * store. Re-stamping ownership on every edit was how a cross-tenant resolution
                 * became a transfer rather than merely an overwrite, and even for the legitimate
                 * owner it is a no-op at best: the guard above has already established that
                 * `$product->store_id` IS `getCurrentStore()`. Removing the two lines therefore
                 * changes nothing an owner can observe and removes the transfer primitive
                 * outright, rather than leaving it one bypassed predicate away.
                 *
                 * `created_by` is left alone for the same reason: re-attributing a product to
                 * whoever last ran an import loses the original author for no stated benefit.
                 * The create path (`store()`) still sets both, which is where they belong.
                 */
                /*
                 * `INV-003`: THE PRIOR FIGURE, READ BEFORE THE SAVE AND AFTER `applyInbound()`.
                 *
                 * That ordering is safe and worth stating: `getOriginal()` answers with the value
                 * as LOADED FROM THE DATABASE, so `applyInbound()` setting an attribute above does
                 * not move it -- only `save()`'s `syncOriginal()` does, which is why this line is
                 * above the save and not below it.
                 *
                 * **AND THIS IS THE RESYNC OVERWRITE, WHICH IS THE SINGLE MOST CONFUSING EVENT A
                 * MERCHANT CAN MEET IN THIS PRODUCT:** their own counted figure replaced by a
                 * channel's, with `ChannelDataOwnership` deciding whether it may. If the ownership
                 * rule declines the write the figure does not move and the `!==` below records
                 * nothing, so this row appears only when the shelf really changed.
                 */
                $ssWooStockBefore = $product->getOriginal('product_stock');

                $product->save();

                if (is_numeric($ssWooStockBefore)
                    && (int) $ssWooStockBefore !== (int) ($product->product_stock ?? 0)) {
                    \App\Services\StockCorrections::noteProductFigure(
                        $product,
                        \App\Services\StockCorrections::SOURCE_WOOCOMMERCE_IMPORT,
                        \App\Services\StockCorrections::EVENT_PRODUCT_UPDATE,
                        (int) $ssWooStockBefore,
                        isset($jsonData['id']) && is_scalar($jsonData['id'])
                            ? 'woocommerce:' . $jsonData['id']
                            : null
                    );
                }

                if (isset($attribute['variant']) && !empty($attribute['variant'])) {
                    // Create Product Variations
                    $this->createProductVariant($product, $variations, $attribute['variant'] ?? null);
                }
                return redirect()->back()->with('success', __('Product successfully Updated.'));
            }
            else{
                return redirect()->back()->with('error', __('Product Not Found.'));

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

    private function createProductVariant($product, $variants, $variant_name) {
        $default_variant_id = 0;
        $is_in_stock = false;
        $variantQuery = ProductVariant::query();
        foreach ($variants as $item) {
            $product_stock = [];
                /*
                 * STORE PREDICATE, matching this method's own convention. P1-INV-04, raised by
                 * adversarial review as hardening rather than a hole.
                 *
                 * `ProductVariant` carries neither `BelongsToStore` nor an entry in
                 * `config/tenancy.php`'s `scoped_models`, so this lookup had NO scope at all,
                 * and the update branch below re-stamps `store_id` unconditionally. Post-fix
                 * `$product->id` is provably the caller's, so the matched row is a variant of
                 * their own product unless a mis-keyed row exists -- but the four attribute
                 * lookups in `createProductAttribute()` (:556, :576, :592, :594) all carry this
                 * predicate, and this was the one place in the file that did not.
                 */
                $existVariant = (clone $variantQuery)
                    ->where('store_id', getCurrentStore())
                    ->where('product_id', $product->id)
                    ->where('variant', $variant_name)
                    ->first();
                
                $product_stock['product_id'] = $product->id;
               
                $product_stock['variant'] = $variant_name;
                $product_stock['sku'] = $item['sku'];
                $product_stock['downloadable_product'] = $item['downloadable'] ?? null;
                $product_stock['variation_price'] = $item['regular_price'] ?? null;
                $product_stock['weight'] = $item['weight'] ?? null;
                if ($item['stock_status'] == 'instock' && $item['stock_status'] == 'in_stock') {
                    $status  = 'in_stock';
                }
                if ($item['stock_status'] == 'outofstock' || $item['stock_status'] == 'out_of_stock') {
                    $status  = 'out_of_stock';
                }
                $product_stock['stock_status'] = $status ?? null;
                $product_stock['price'] = $item['price'] ?? 0;
                $product_stock['low_stock_threshold'] = $item['low_stock_amount'] ?? null;
                $product_stock['description'] = $item['description'] ?? null;
                $product_stock['stock'] = $item['stock_quantity'] ?? 0;
                
                $product_stock['store_id'] = getCurrentStore();
               
                /*
                 * `INV-003`: THE PRIOR FIGURE, CAPTURED BEFORE EITHER BRANCH WRITES.
                 *
                 * This writer is MASS ASSIGNMENT rather than attribute-by-attribute -- the sixth
                 * stock-mutation shape in `app/`, which is why `Inv005ReservationPointTest`'s
                 * census carries a `mass_assignment` pattern and why this file is in its declared
                 * set. `update()` syncs the model's original just as `save()` does, so a figure
                 * read afterwards is the new one.
                 */
                $ssWooVariantWasThere = $existVariant !== null;
                $ssWooVariantStockBefore = $ssWooVariantWasThere ? $existVariant->stock : null;

                if (!$existVariant) {
                    $existVariant = (clone $variantQuery)->create($product_stock);
                } else {
                    $existVariant->update($product_stock);
                }

                /* `INV-003`: this variant row's figure. The store comes from the parent product,
                   not from the variant's own nullable column. */
                \App\Services\StockCorrections::noteVariantFigure(
                    $existVariant,
                    $product,
                    \App\Services\StockCorrections::SOURCE_WOOCOMMERCE_IMPORT,
                    $ssWooVariantWasThere ? \App\Services\StockCorrections::EVENT_VARIANT_UPDATE : \App\Services\StockCorrections::EVENT_VARIANT_CREATE,
                    is_numeric($ssWooVariantStockBefore) ? (int) $ssWooVariantStockBefore : null,
                    is_scalar($variant_name) ? (string) $variant_name : null
                );
             
               
                if ($existVariant->stock_status == 'in_stock' || $existVariant->stock_status == 'instock') {
                    $is_in_stock = true;
                }
        }
        if (!$is_in_stock) {
            $product->stock_status = 'out_of_stock';
        } else {
            $product->stock_status = 'in_stock';
        }
        $product->save();
    }

    private function createProductAttribute($attributes, $defaultAttribute) {
        $attributeQuery  = ProductAttribute::query();
        $optionQuery = ProductAttributeOption::query();
        foreach ($attributes as $attribute) {
            $existAttribute = (clone $attributeQuery)->where('name', $attribute->name)->where('store_id', getCurrentStore())->first();
            if (!$existAttribute) {
                $newAttribute = (clone $attributeQuery)->create([
                    'name' => $attribute->name,
                    'store_id' => getCurrentStore(),
                ]);
                if (count($attribute->options) > 0) {
                    foreach ($attribute->options as $option) {
                        (clone $optionQuery)->create([
                            'attribute_id' => $newAttribute->id,
                            'terms' => $option,
                            'order' => 0,
                            'store_id' => getCurrentStore(),
                        ]);
                        
                    }
                }
            } else {
                if (count($attribute->options) > 0) {
                    foreach ($attribute->options as $key => $option) {
                        $existOption= (clone $optionQuery)->where('attribute_id', $existAttribute->id)->where('terms', $option)->where('store_id', getCurrentStore())->first();
                        if (!$existOption) {
                            (clone $optionQuery)->create([
                                'attribute_id' => $existAttribute->id,
                                'terms' => $option,
                                'order' => 0,
                                'store_id' => getCurrentStore(),
                            ]);
                        }                        
                    }
                }
            }
        }

        $return = [];
        foreach ($defaultAttribute as $default) {
            $existAttribute = (clone $attributeQuery)->where('name', $default->name)->where('store_id', getCurrentStore())->first();
            if ($existAttribute) {
                $existOption= (clone $optionQuery)->where('attribute_id', $existAttribute->id)->where('terms', $default->option)->where('store_id', getCurrentStore())->first();
                $return['id'] = $existAttribute->id;
                $return['variant'] = $default->option;
            }
        }
        return $return;
    }
}
