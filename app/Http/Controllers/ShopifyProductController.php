<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Category;
use App\Models\Store;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\ShopifyConection;
use App\Models\Customer;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class ShopifyProductController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (auth()->user() && auth()->user()->isAbleTo('Manage Shopify Product')) {
            $setting = getAdminAllsetting();
            if (isset($setting['shopify_setting_enabled']) && $setting['shopify_setting_enabled'] == 'on') {
                try {
                    $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url', getCurrentStore()));
                    $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token', getCurrentStore());

                    $limit = $request->input('limit', 10);
                    $page_info = $request->input('page_info', null);
                    $previous_page_info = $request->input('previous_page_info', null);

                    $pagination = $this->fetchProducts($shopify_store_url, $shopify_access_token, $limit, $page_info, $previous_page_info);

                    $products = $pagination['products'];
                    $next_page_info = $pagination['next_page_info'];
                    $prev_page_info = $pagination['prev_page_info'];

                    $count_response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/products/count.json", $shopify_access_token);

                    if ($count_response === false) {
                        return redirect()->back()->with('error', 'Failed to fetch product count.');
                    }

                    $count_data = json_decode($count_response, true);
                    $total_products = $count_data['count'];

                    $upddata = ShopifyConection::where('store_id', getCurrentStore())
                        ->where('module', '=', 'product')
                        ->pluck('shopify_id')
                        ->toArray();

                    return view('shopify.product', compact('products', 'upddata', 'total_products', 'limit', 'page_info', 'next_page_info', 'prev_page_info'));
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

    private function fetchProducts($shopify_store_url, $shopify_access_token, $limit, $page_info, $previous_page_info)
    {
        $products = [];
        $next_page_info = null;
        $prev_page_info = null;

        // P1-SEC-06 acceptance 3. The PATH, not a whole URL: the host is assembled from the validated label
        // inside ShopifyAdminApi, so no page_info value can reach the host part of the address.
        $path = "admin/api/2023-07/products.json?limit=$limit&fields=id,title,product_type,variants,image";

        if ($page_info) {
            $path .= "&page_info=$page_info";
        } elseif ($previous_page_info) {
            $path .= "&page_info=$previous_page_info";
        }

        // getWithHeaders() because Shopify's cursor pagination lives in the `Link` RESPONSE header, which
        // this handler splits off below; the handle is closed inside the service, so it returns the size.
        $fetched = \App\Services\ShopifyAdminApi::getWithHeaders($shopify_store_url, $path, $shopify_access_token);

        if ($fetched === false) {
            throw new \Exception('Something went wrong while fetching products.');
        }

        $response = $fetched['raw'];
        $header_size = $fetched['header_size'];
        $header = substr($response, 0, $header_size);
        $body = substr($response, $header_size);

        $page_data = json_decode($body, true);

        if (isset($page_data['errors'])) {
            throw new \Exception($page_data['errors']);
        }

        $products = $page_data['products'];

        $next_page_info = $this->getNextPageInfo($header, 'next');
        $prev_page_info = $this->getNextPageInfo($header, 'previous');

        return [
            'products' => $products,
            'next_page_info' => $next_page_info,
            'prev_page_info' => $prev_page_info,
        ];
    }

    private function getNextPageInfo($header, $direction)
    {
        $pattern = $direction === 'next' ? '/<([^>]*)>; rel="next"/' : '/<([^>]*)>; rel="previous"/';
        if (preg_match($pattern, $header, $matches)) {
            $url = $matches[1];
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            return $query['page_info'] ?? null;
        }
        return null;
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {

        if (auth()->user() && auth()->user()->isAbleTo('Create Shopify Product')) {
            try {
                $user = auth()->user();
                // P1-SEC-64b (f): the merchant's own plan, never the operator's (`QuotaOwner::forActor()`).
                $entitlements = \App\Support\Saas\PlanEntitlements::forActor($user);
                if (! $entitlements->allowsOneMore($entitlements::PRODUCTS, (float) $user->countProducts())) {
                    return redirect()->back()->with('error', __('Your Product limit is over, Please upgrade plan'));
                }
                $store_id = getStoreById(getCurrentStore());
                $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url',  getCurrentStore()));
                $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token',  getCurrentStore());

                $response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/products.json?ids=$id", $shopify_access_token);
                if ($response == false) {
                    return redirect()->back()->with('error', 'Something went wrong.');
                } else {
                    $themeId = APP_THEME();
                    $storeId = getCurrentStore();

                    $maincategory = Category::where('store_id', $storeId)->first();

                    $products = json_decode($response, true);

                    $upddata = ShopifyConection::where('store_id', $storeId)->where('module', '=', 'category')->where('shopify_id', $products['products'][0]['product_type'])->pluck('shopify_id')->first();

                    if (isset($products['errors'])) {

                        $errorMessage = $products['errors'];
                        return redirect()->back()->with('error', $errorMessage);
                    } else {

                        if (isset($products) && !empty($products)) {


                            if (!empty($products['products'][0]['image']['src'])) {
                                $ImageUrl = $products['products'][0]['image']['src'];
                                $url =  strtok($ImageUrl, '?');
                                $file_type = config('files_types');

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

                                $url    = asset(Storage::url('uploads/woocommerce.png'));
                                $name   = 'woocommerce.png';
                                $file2  = rand(10, 100) . '_' . time() . "_" . $name;
                                $path   = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);
                            }
                            $product                          = new Product();
                            $product->name                    = $products['products'][0]['title'];
                            $product->description             = strip_tags($products['products'][0]['body_html']);
                            $product->cover_image_path      = $uplaod['url'];
                            $product->cover_image_url       = $uplaod['full_url'];
                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $product->product_weight          = $products['products'][0]['variants'][0]['weight'];
                            }
                            $product->category_id             = $maincategory->id;

                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $product->variant_product = 0;
                            } else {
                                $product->variant_product = 1;
                            }
                            $product->slug    = str_replace(' ', '_', strtolower($products['products'][0]['title']));
                            $product->status = 1;
                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $product->track_stock = 1;
                                $product->stock_order_status = 'not_allow';
                                $product->price = $products['products'][0]['variants'][0]['price'];
                                $product->product_stock = $products['products'][0]['variants'][0]['inventory_quantity'];
                            }
                            $product->track_stock = 1;
                            $product->store_id              = $storeId;
                            $product->created_by            = auth()->user()->id;
                            $attribute_id = [];


                            $option_attribute_value = [];
                            foreach ($products['products'][0]['options'] as $option) {
                                $option_attribute_value[] = $option['values'];
                            }
                            $mergedArray = [];
                            foreach ($option_attribute_value as $array) {
                                $mergedArray = array_merge($mergedArray, $array);
                            }
                            $options_value_mergedArray = array_map(function ($element) {
                                return str_replace(' ', '', $element);
                            }, $mergedArray);


                            if ($products['products'][0]['variants'][0]['title'] != 'Default Title') {
                                foreach ($products['products'][0]['options'] as $option) {
                                    $product_Attrybute = ProductAttribute::where('name', $option['name'])->where('store_id', $storeId)->first();
                                    $slug = User::slugs($option['name']);

                                    if (!empty($product_Attrybute->name) != $option['name']) {
                                        $attribute                      = new ProductAttribute();

                                        $attribute->name                = $option['name'];
                                        $attribute->slug                = $slug;
                                        $attribute->store_id            = $storeId;
                                        $attribute->save();
                                    }

                                    foreach ($option['values'] as $ProductAttribute) {
                                        $title = str_replace(' ', '', $ProductAttribute);
                                        $product_AttributeOption = ProductAttributeOption::where('terms', $title)->where('store_id', $storeId)->first();
                                        if (!empty($product_AttributeOption->terms) != $title) {
                                            $attribute_option                      = new ProductAttributeOption();
                                            $attribute_option->attribute_id        = !empty($attribute->id) ? $attribute->id : $product_Attrybute->id;
                                            $attribute_option->terms               = $title;
                                            $attribute_option->store_id            = $storeId;
                                            $attribute_option->save();
                                        }
                                    }
                                    if (!empty($attribute)) {
                                        $attribute_id[] = $attribute->id;
                                    } else {
                                        $attribute_id[] = $product_Attrybute->id;
                                    }
                                }

                                $product->attribute_id = json_encode($attribute_id);
                                $attribute_options = [];
                                $options_value = array_map(function ($element) {
                                    return str_replace(' ', '', $element);
                                }, $option['values']);
                                $attribute_option_terms = ProductAttributeOption::whereIn('attribute_id', $attribute_id)->whereIn('terms', $options_value_mergedArray)->pluck('terms')->toArray();
                                foreach ($attribute_id as $key => $no) {


                                    $conditionMet = false;

                                    foreach ($options_value_mergedArray as $ProductAttribute) {
                                        if (in_array($ProductAttribute, $attribute_option_terms)) {
                                            $conditionMet = true;
                                            break;
                                        }
                                    }
                                    if ($conditionMet) {
                                        $attribute_option_id = ProductAttributeOption::where('attribute_id', $no)->whereIn('terms', $options_value_mergedArray)->pluck('id')->toArray();
                                    } else {
                                        $attribute_option_id = ProductAttributeOption::where('attribute_id', $no)->pluck('id')->toArray();
                                    }

                                    $enable_option = 1;
                                    $variation_option = 1;
                                    $item['attribute_id'] = $no;

                                    $item['values'] = explode(',', implode('|', $attribute_option_id));

                                    $item['visible_attribute_' . $no] = $enable_option;
                                    $item['for_variation_' . $no] = $variation_option;
                                    array_push($attribute_options, $item);
                                }
                                $attribute_options = json_encode($attribute_options);
                                $product->product_attribute = $attribute_options;
                            }


                            if (! $entitlements->saveOneMore($entitlements::PRODUCTS, $product)) {
                                \App\Services\StoredUpload::discard($user->creatorId(), (float) ($file_size ?? 0), $uplaod['url'] ?? null);

                                return redirect()->back()->with('error', __('Your Product limit is over, Please upgrade plan'));
                            }

                            /*
                             * `INV-003` -- this door recorded NOTHING before (measured 2026-12-06:
                             * no `StockMovement`, no `CatalogueAudit` call site in this file), so a
                             * Shopify import that set a merchant's shelf left no trace anywhere.
                             * The external id is in the note: *"an import did it"* and *"THIS
                             * Shopify product did it"* are different amounts of help.
                             */
                            $SC::noteProductFigure(
                                $product,
                                $SC::SOURCE_SHOPIFY_IMPORT,
                                $SC::EVENT_PRODUCT_CREATE,
                                null,
                                isset($products['products'][0]['id']) && is_scalar($products['products'][0]['id'])
                                    ? 'shopify:' . $products['products'][0]['id']
                                    : null
                            );

                            if ($products['products'][0]['variants'][0]['title'] != 'Default Title') {

                                foreach ($products['products'][0]['variants'] as $variants) {
                                    $title_spase = str_replace(' / ', '-', $variants['title']);
                                    $title = str_replace(' ', '', $title_spase);

                                    $sku = str_replace(' ', '_', $product->name . '-' . $title);
                                    $productVariant                 = new ProductVariant();
                                    $productVariant->product_id     = $product->id;
                                    $productVariant->variant        = $title;
                                    $productVariant->sku            = $sku;
                                    $productVariant->stock          = $variants['inventory_quantity'];
                                    $productVariant->price          = $variants['price'];
                                    $productVariant->variation_price = $variants['price'];
                                    $productVariant->stock_order_status = 'not_allow';
                                    $productVariant->variation_option = 'manage_stock';
                                    $productVariant->variation_option = 'manage_stock';
                                    $productVariant->store_id            = $storeId;
                                    $productVariant->save();

                                    /* `INV-003`: this variant row's figure, as a correction.
                                       The store comes from the parent product -- see
                                       `StockCorrections::noteVariantFigure()`. */
                                    \App\Services\StockCorrections::noteVariantFigure(
                                        $productVariant,
                                        $product,
                                        \App\Services\StockCorrections::SOURCE_SHOPIFY_IMPORT,
                                        \App\Services\StockCorrections::EVENT_VARIANT_CREATE,
                                        null,
                                        isset($title) && is_scalar($title) ? (string) $title : null
                                    );
                                }
                            }

                            if (empty($products['products'][0]['images'][0])) {
                                $url  = asset(Storage::url('uploads/woocommerce.png'));
                                $name = 'woocommerce.png';
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $ulpaod = Utility::upload_woo_file($url, $file2, $path);

                                $ProductImage = new ProductImage();
                                $ProductImage->product_id = $product->id;

                                $ProductImage->image_path = $ulpaod['url'];
                                $ProductImage->image_url  = $ulpaod['full_url'];
                                $ProductImage->store_id   = $storeId;
                                $ProductImage->save();
                            } else {
                                for ($i = 1; $i < count($products['products'][0]['images']); $i++) {
                                    $image = $products['products'][0]['images'][$i];
                                    $id = $image['id'];
                                    $dateCreated = $image['created_at'];
                                    $src = $image['src'];

                                    $ImageUrl = $src;
                                    $url =  strtok($ImageUrl, '?');

                                    $file_type = config('files_types');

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
                                    $subimg = Utility::upload_woo_file($url, $file2, $path);

                                    $ProductImage = new ProductImage();
                                    $ProductImage->product_id = $product->id;

                                    $ProductImage->image_path = $subimg['url'];
                                    $ProductImage->image_url  = $subimg['full_url'];
                                    $ProductImage->store_id   = $storeId;
                                    $ProductImage->save();
                                }
                            }

                            $products_connection                    = new ShopifyConection();
                            $products_connection->store_id          = $storeId;
                            $products_connection->module            = 'product';
                            $products_connection->shopify_id        = $products['products'][0]['id'];
                            $products_connection->original_id       = $product->id;
                            $products_connection->save();





                            return redirect()->back()->with('success', 'Product successfully add.');
                        }
                    }
                }
            } catch (\Exception $e) {
                return redirect()->back()->with('error', 'Something went wrong.');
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

        if (auth()->user() && auth()->user()->isAbleTo('Edit Shopify Product')) {
            try {
                $store_id = getStoreById(getCurrentStore());
                $shopify_store_url = \App\Services\ImportStoreUrl::shopifyLabel(\App\Models\Utility::GetValueByName('shopify_store_url', getCurrentStore()));
                $shopify_access_token = \App\Models\Utility::GetValueByName('shopify_access_token', getCurrentStore());

                $response = \App\Services\ShopifyAdminApi::get($shopify_store_url, "admin/api/2023-07/products.json?ids=$id", $shopify_access_token);

                if ($response == false) {
                    return redirect()->back()->with('error', 'Something went wrong.');
                } else {
                    $products = json_decode($response, true);
                    if (isset($products['errors'])) {

                        $errorMessage = $products['errors'];
                        return redirect()->back()->with('error', $errorMessage);
                    } else {
                        $themeId = APP_THEME();
                        $storeId = getCurrentStore();
                        $mainCategory = Category::where('store_id', $storeId)->first();
                        if (isset($products) && !empty($products)) {

                            $upddata = ShopifyConection::where('store_id', $storeId)->where('module', '=', 'product')->where('shopify_id', $id)->first();
                            // P1-INV-13: no mapping, or a mapping to a product this store does not own, is refused before any fetch, quota charge or write
                            // (Product is not in scoped_models, so find() reaches every tenant's catalogue).
                            $product = \App\Services\ImportMappingOwnership::owned($upddata, Product::class, $storeId);
                            if (!$product) {
                                return redirect()->back()->with('error', __('Product Not Found.'));
                            }

                            if (!empty($products['products'][0]['image']['src'])) {
                                $ImageUrl = $products['products'][0]['image']['src'];
                                $url =  strtok($ImageUrl, '?');
                                $file_type = config('files_types');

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

                                $url    = asset(Storage::url('uploads/woocommerce.png'));
                                $name   = 'woocommerce.png';
                                $file2  = rand(10, 100) . '_' . time() . "_" . $name;
                                $path   = 'uploads/' .getCurrentStore();
                                $uplaod = Utility::upload_woo_file($url, $file2, $path);
                            }
                            $product->name                    = $products['products'][0]['title'];
                            $product->description             = strip_tags($products['products'][0]['body_html']);
                            $product->cover_image_path        = $uplaod['url'];
                            $product->cover_image_url         = $uplaod['full_url'];
                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $product->product_weight          = $products['products'][0]['variants'][0]['weight'];
                            }
                            $product->category_id             = $mainCategory->id;

                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $product->variant_product = 0;
                            } else {
                                $product->variant_product = 1;
                            }
                            $product->slug    = str_replace(' ', '_', strtolower($products['products'][0]['title']));

                            /*
                             * `CHAN-001`..`CHAN-004` OBLIGATION 2 -- «مزامنة ثنائية محكومة مع ملكية
                             * واضحة للبيانات.» / GOVERNED two-way sync with CLEAR data ownership.
                             *
                             * THIS IS THE RESYNC PATH: the product already exists and already holds
                             * the merchant's own price, stock and publication status. These five
                             * columns used to be assigned straight from the Shopify payload, so the
                             * channel set the merchant's PRICE and STOCK, and `status = 1`
                             * REPUBLISHED a product the merchant had withdrawn -- with nothing
                             * deciding that it may. That is the inbound half of obligation 2, and
                             * it was absent rather than one-way.
                             *
                             * `applyInbound()` sets only what the channel owns for this store and
                             * answers which columns it withheld. **TODAY'S BEHAVIOUR IS UNCHANGED**:
                             * `ChannelDataOwnership::UNREGISTERED_AUTHORITY` is `channel`, no
                             * channel is registered in production (the `sales_channels` migration
                             * is development-and-test only), so every column below is still
                             * written. A channel registered through the registry defaults the other
                             * way and the merchant's figures stand. Which default is right in the
                             * end is the owner's, and is asked as `J290` rather than decided here:
                             * CLAUDE.md reserves material changes to prices and stock to them.
                             *
                             * The CREATE path in `show()` still assigns these directly, on purpose:
                             * ownership governs an OVERWRITE, and on a first import there is no
                             * platform value to protect.
                             */
                            $inbound = ['status' => 1];

                            if ($products['products'][0]['variants'][0]['title'] == 'Default Title') {
                                $inbound['stock_order_status'] = 'not_allow';
                                $inbound['price'] = $products['products'][0]['variants'][0]['price'];
                                $inbound['product_stock'] = $products['products'][0]['variants'][0]['inventory_quantity'];
                            }

                            // Unconditional before this change too: it was assigned inside the
                            // branch and again immediately after it, to the same value.
                            $inbound['track_stock'] = 1;

                            (new \App\Support\Channels\ChannelDataOwnership(\Illuminate\Support\Facades\DB::connection()))
                                ->applyInbound($product, (int) $storeId, 'shopify', 'products', $inbound);

                            $attribute_id = [];


                            $option_attribute_value = [];
                            foreach ($products['products'][0]['options'] as $option) {
                                $option_attribute_value[] = $option['values'];
                            }
                            $mergedArray = [];
                            foreach ($option_attribute_value as $array) {
                                $mergedArray = array_merge($mergedArray, $array);
                            }
                            $options_value_mergedArray = array_map(function ($element) {
                                return str_replace(' ', '', $element);
                            }, $mergedArray);




                            if ($products['products'][0]['variants'][0]['title'] != 'Default Title') {
                                foreach ($products['products'][0]['options'] as $option) {
                                    $product_Attrybute = ProductAttribute::where('name', $option['name'])->where('store_id', $storeId)->first();
                                    $slug = User::slugs($option['name']);

                                    if (!empty($product_Attrybute->name) != $option['name']) {
                                        $attribute                      = new ProductAttribute();

                                        $attribute->name                = $option['name'];
                                        $attribute->slug                = $slug;
                                        $attribute->store_id            = $storeId;
                                        $attribute->save();
                                    }

                                    foreach ($option['values'] as $ProductAttribute) {
                                        $title = str_replace(' ', '', $ProductAttribute);
                                        $product_AttributeOption = ProductAttributeOption::where('terms', $title)->where('store_id', $storeId)->first();
                                        if (!empty($product_AttributeOption->terms) != $title) {
                                            $attribute_option                      = new ProductAttributeOption();
                                            $attribute_option->attribute_id        = !empty($attribute->id) ? $attribute->id : $product_Attrybute->id;
                                            $attribute_option->terms               = $title;
                                            $attribute_option->store_id            = $storeId;
                                            $attribute_option->save();
                                        }
                                    }
                                    if (!empty($attribute)) {
                                        $attribute_id[] = $attribute->id;
                                    } else {
                                        $attribute_id[] = $product_Attrybute->id;
                                    }
                                }

                                $product->attribute_id = json_encode($attribute_id);
                                $attribute_options = [];
                                $options_value = array_map(function ($element) {
                                    return str_replace(' ', '', $element);
                                }, $option['values']);
                                $attribute_option_terms = ProductAttributeOption::whereIn('attribute_id', $attribute_id)->whereIn('terms', $options_value_mergedArray)->pluck('terms')->toArray();
                                foreach ($attribute_id as $key => $no) {


                                    $conditionMet = false;

                                    foreach ($options_value_mergedArray as $ProductAttribute) {
                                        if (in_array($ProductAttribute, $attribute_option_terms)) {
                                            $conditionMet = true;
                                            break;
                                        }
                                    }
                                    if ($conditionMet) {
                                        $attribute_option_id = ProductAttributeOption::where('attribute_id', $no)->whereIn('terms', $options_value_mergedArray)->pluck('id')->toArray();
                                    } else {
                                        $attribute_option_id = ProductAttributeOption::where('attribute_id', $no)->pluck('id')->toArray();
                                    }

                                    $enable_option = 1;
                                    $variation_option = 1;
                                    $item['attribute_id'] = $no;

                                    $item['values'] = explode(',', implode('|', $attribute_option_id));

                                    $item['visible_attribute_' . $no] = $enable_option;
                                    $item['for_variation_' . $no] = $variation_option;
                                    array_push($attribute_options, $item);
                                }
                                $attribute_options = json_encode($attribute_options);
                                $product->product_attribute = $attribute_options;
                            }


                            /* `INV-003`: the prior figure, read before `save()` syncs it away. */
                            $ssShopifyStockBefore = $product->getOriginal('product_stock');
                            $product->save();

                            /*
                             * `INV-003`: the RE-IMPORT path, and the prior figure is real here
                             * because the product already existed --
                             * `ImportMappingOwnership::owned()` resolved it above. Read from
                             * `getOriginal()` BEFORE this save would have been wrong: `save()`
                             * runs `syncOriginal()`. So the pair is captured on the line above
                             * the save instead, and a re-import that changed nothing records
                             * nothing.
                             */
                            if (is_numeric($ssShopifyStockBefore)
                                && (int) $ssShopifyStockBefore !== (int) ($product->product_stock ?? 0)) {
                                \App\Services\StockCorrections::noteProductFigure(
                                    $product,
                                    \App\Services\StockCorrections::SOURCE_SHOPIFY_IMPORT,
                                    \App\Services\StockCorrections::EVENT_PRODUCT_UPDATE,
                                    (int) $ssShopifyStockBefore,
                                    isset($products['products'][0]['id']) && is_scalar($products['products'][0]['id'])
                                        ? 'shopify:' . $products['products'][0]['id']
                                        : null
                                );
                            }

                            if ($products['products'][0]['variants'][0]['title'] != 'Default Title') {
                                foreach ($products['products'][0]['variants'] as $variants) {
                                    $productVariant = ProductVariant::where('product_id', $product->id)->get();
                                    $title_spase = str_replace(' / ', '-', $variants['title']);
                                    $title = str_replace(' ', '', $title_spase);

                                    $sku = str_replace(' ', '_', $product->name . '-' . $title);
                                    foreach ($productVariant as $stock) {
                                        if ($stock['variant'] != $title) {
                                            $stock->delete();
                                        }
                                    }
                                }
                                foreach ($products['products'][0]['variants'] as $variants) {
                                    $title_spase = str_replace(' / ', '-', $variants['title']);
                                    $title = str_replace(' ', '', $title_spase);
                                    $sku = str_replace(' ', '_', $product->name . '-' . $title);
                                    $productVariant = ProductVariant::where('product_id', $product->id)->get();


                                    $productVariant = ProductVariant::where('product_id', $product->id)->where('variant', $title)->first();

                                    if ($productVariant != null) {
                                        $productVariant->variant        = $title;
                                        $productVariant->sku            = $sku;
                                        $productVariant->stock          = $variants['inventory_quantity'];
                                        $productVariant->price          = $variants['price'];
                                        $productVariant->variation_price = $variants['price'];
                                    }
                                    if ($productVariant == null) {
                                        $productVariant = new ProductVariant;
                                        $productVariant->product_id = $product->id;
                                        $productVariant->product_id     = $product->id;
                                        $productVariant->variant        = $title;
                                        $productVariant->sku            = $sku;
                                        $productVariant->stock          = $variants['inventory_quantity'];
                                        $productVariant->price          = $variants['price'];
                                        $productVariant->variation_price = $variants['price'];
                                        $productVariant->stock_order_status = 'not_allow';
                                        $productVariant->variation_option = 'manage_stock';
                                        $productVariant->variation_option = 'manage_stock';
                                        $productVariant->store_id            = $storeId;
                                        $productVariant->save();

                                        /*
                                         * `INV-003`: this variant row's figure. Recorded in
                                         * THIS branch only, and that is a deliberate
                                         * boundary rather than an omission -- see the
                                         * `$productVariant != null` branch above, which
                                         * assigns `stock` and NEVER SAVES. Recording there
                                         * would put a row in the merchant's history for a
                                         * figure that was never written, which is exactly the
                                         * dishonesty this record exists to prevent. The
                                         * missing `save()` is a pre-existing defect of this
                                         * importer and fixing it would change stock
                                         * behaviour, which CLAUDE.md reserves to the owner;
                                         * it is reported rather than repaired here.
                                         */
                                        \App\Services\StockCorrections::noteVariantFigure(
                                            $productVariant,
                                            $product,
                                            \App\Services\StockCorrections::SOURCE_SHOPIFY_IMPORT,
                                            \App\Services\StockCorrections::EVENT_VARIANT_CREATE,
                                            null,
                                            isset($title) && is_scalar($title) ? (string) $title : null
                                        );
                                    }
                                }
                            }
                            $ProductImage = ProductImage::where('product_id', $product->id)->where('store_id', $storeId)->first();
                            if (empty($products['products'][0]['images'][0])) {
                                $url  = asset(Storage::url('uploads/woocommerce.png'));
                                $name = 'woocommerce.png';
                                $file2 = rand(10, 100) . '_' . time() . "_" . $name;
                                $path = 'uploads/' .getCurrentStore();
                                $ulpaod = Utility::upload_woo_file($url, $file2, $path);

                                $ProductImage->product_id = $product->id;

                                $ProductImage->image_path = $ulpaod['url'];
                                $ProductImage->image_url  = $ulpaod['full_url'];
                                $ProductImage->store_id   = $storeId;
                                $ProductImage->save();
                            } else {
                                for ($i = 1; $i < count($products['products'][0]['images']); $i++) {
                                    $image = $products['products'][0]['images'][$i];
                                    $id = $image['id'];
                                    $dateCreated = $image['created_at'];
                                    $src = $image['src'];

                                    $ImageUrl = $src;
                                    $url =  strtok($ImageUrl, '?');

                                    $file_type = config('files_types');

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
                                    $subimg = Utility::upload_woo_file($url, $file2, $path);

                                    $ProductImage->product_id = $product->id;

                                    $ProductImage->image_path = $subimg['url'];
                                    $ProductImage->image_url  = $subimg['full_url'];
                                    $ProductImage->store_id   = $storeId;
                                    $ProductImage->save();
                                }
                            }

                            return redirect()->back()->with('success', 'Product successfully update.');
                        }
                    }
                }
            } catch (\Exception $e) {
                return redirect()->back()->with('error', 'Something went wrong.');
            }
        } else {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }
}
