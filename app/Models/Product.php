<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Category;
use App\Models\TaxOption;
use Illuminate\Support\Facades\Cache;
use DB;
use App\Models\Concerns\BelongsToStore;

class Product extends Model
{
    use HasFactory, Cachable, BelongsToStore;

    /**
     * P1-SEC-28: the path columns the vendored module deleters unlink are kept inside the roots uploads live in
     * (App\Services\StoredPathPolicy). The ImportExport CSV importer writes them from a spreadsheet cell.
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            \App\Services\StoredPathPolicy::product($product);
        });
    }
    protected $fillable = [
        'name',
        'slug',
        'tag_id',
        'category_id',
        'brand_id',
        'label_id',
        'tax_id',
        'tax_status',
        'shipping_id',
        'preview_type' ,
        'preview_video',
        'preview_content' ,
        'trending',
        'status',
        'video_url',
        'track_stock',
        'stock_order_status',
        'price',
        'sale_price',
        'product_stock',
        'minimum_quantity',
        'maximum_quantity',
        'low_stock_threshold',
        'downloadable_product',
        'product_weight',
        'cover_image_path' ,
        'cover_image_url' ,
        'stock_status',
        'variant_product',
        'attribute_id',
        'product_attribute',
        'custom_field_status',
        'custom_field',
        'description',
        'detail',
        'specification',
        'average_rating',
        'product_type',
        
        'store_id'
    ];


protected $appends = ["in_cart", "in_whishlist", "final_price", "category_name"];


    public function getCategoryNameAttribute()
    {
        return !empty($this->ProductData) ? $this->ProductData->name : '';
    }

    public static function slugs($data)
    {
        $slug = '';
        
        $slug = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $data); // Remove special chars
        // $slug = transliterator_transliterate('Any-Latin; Latin-ASCII', $slug); // Transliterate to Latin
        $slug = strtolower(trim($slug)); // Convert to lowercase and trim
        $slug = preg_replace('/\s+/', '-', $slug); // Replace spaces with hyphens
        $slug = preg_replace('/-+/', '-', $slug); // Replace multiple hyphens with single hyphen

        $table = with(new Product)->getTable();

        $allSlugs = self::getRelatedSlugs($table, $slug ,$id = 0);

        if (!$allSlugs->contains('slug', $slug)) {
            return $slug;
        }
        for ($i = 1; $i <= 100; $i++) {
            $newSlug = $slug . '-' . $i;
            if (!$allSlugs->contains('slug', $newSlug)) {
                return $newSlug;

            }
        }
    }

    protected static function getRelatedSlugs($table, $slug, $id = 0)
    {
        return DB::table($table)->select()->where('slug', 'like', $slug . '%')->where('id', '<>', $id)->get();
    }

    public function ProductData()
    {
        return $this->hasOne(Category::class, 'id', 'category_id');
    }

    public function brand()
    {
        return $this->hasOne(ProductBrand::class, 'id', 'brand_id');
    }

    public function label() {
        return $this->hasOne(ProductLabel::class, 'id', 'label_id');
    }

    public function reviewData()
    {
        return $this->hasMany(Testimonial::class, 'id', 'product_id');
    }

    public function tagData()
    {
        if($this->tag_id) {
            $tagIds = explode(',', $this->tag_id);
            $tags = Tag::whereIn('id', $tagIds)->select('id', 'name')->get()->toArray();
            return $tags;
        }
        return [];
    }

    public function ProductVariant($sku_name = null)
    {
        $ProductStock = ProductVariant::where('product_id', $this->id)->where('variant', $sku_name)->first();
        return $ProductStock;
    }

    public static function bestseller_guest($theme_id = null, $storeId = null, $per_page = '6', $destination = 'app')
    {
        $bestseller_array_query = Product::where('store_id', $storeId)->where('status' , 1);
        if (!empty($destination) && $destination == 'web') {
            if ($per_page != 'all') {
                $bestseller_array_query->limit($per_page);
            }
            $bestseller_array = $bestseller_array_query->inRandomOrder()->get();
        } else {
            $bestseller_array = $bestseller_array_query->paginate($per_page);
        }
        // $bestseller_array = Product::where('tag_api', 'best seller')->paginate(6);
        $cart = 0;

        $return['status'] = 'success';
        $return['bestseller_array'] = $bestseller_array;
        $return['cart'] = $cart;
        return $return;
    }

    public static function Sub_image($product_id = 0)
    {
        $images = ProductImage::where('product_id', $product_id)->get();

        if ($images->isNotEmpty()) {
            return [
                'status' => true,
                'data' => $images,
            ];
        }

        $fallback = Product::select('id', 'store_id',  'id as product_id', 'cover_image_path as image_path')
                    ->where('id', $product_id)
                    ->get();

        return [
            'status' => true,
            'data' => $fallback,
        ];
    }


    public function getInWhishlistAttribute()
    {
        $id = !empty(auth('customers')->user()) ? auth('customers')->user()->id : 0;
        if (empty($id)) {
            $id = auth()->user() ? auth()->user()->id : 0;
        }
        $wishlist = Wishlist::where('product_id', $this->id)->where('customer_id', $id)->exists();
        return $wishlist;
    }

    public function getInCartAttribute()
    {
        $id = !empty(auth('customers')->user()) ? auth('customers')->user()->id : 0;
        return Cart::where('product_id', $this->id)->where('customer_id', $id)->exists();
    }


    public static function productSalesPage($slug, $productId, $details = false)
    {
        $storeId = getCurrenctStoreId($slug);
        date_default_timezone_set('Asia/Kolkata');
        $currentDateTime = \Carbon\Carbon::now();
        $sale_product = FlashSale::where('store_id', $storeId)
            ->where('is_active', 1)
            ->get();

        $latestSales = [];

        if(module_is_active('PreOrder')){
            $customer = auth('customers')->user() ?? null;
            $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $storeId)->first();
            $product = Product::find($productId);
            if (isset($customer) && isset($product) && isset($pre_order_detail) && $pre_order_detail->enable_pre_order == 'on' && (($product->track_stock == 0 && $product->stock_status == 'out_of_stock') || ($product->variant_product == 0 && $product->product_stock <= 0) || ($product->variant_product == 1))) {
            }else{
                foreach ($sale_product as $flashsale) {
                    $saleEnableArray = json_decode($flashsale->sale_product, true);
                    $startDate = \Carbon\Carbon::parse($flashsale->start_date . ' ' . $flashsale->start_time);
                    $endDate = \Carbon\Carbon::parse($flashsale->end_date . ' ' . $flashsale->end_time);

                    if ($endDate < $startDate) {
                        $endDate->addDay();
                    }
                    $currentDateTime->setTimezone($startDate->getTimezone());

                    if ($currentDateTime >= $startDate && $currentDateTime <= $endDate) {
                        if (is_array($saleEnableArray) && in_array($productId, $saleEnableArray)) {
                            $latestSales[$productId] = [
                                'discount_type' => $flashsale->discount_type,
                                'discount_amount' => $flashsale->discount_amount,
                                'start_date' => $flashsale->start_date,
                                'end_date' => $flashsale->end_date,
                                'start_time' => $flashsale->start_time,
                                'end_time' => $flashsale->end_time,
                            ];
                        }
                    }
                }
            }
        }else{
            foreach ($sale_product as $flashsale) {
                $saleEnableArray = json_decode($flashsale->sale_product, true);
                $startDate = \Carbon\Carbon::parse($flashsale->start_date . ' ' . $flashsale->start_time);
                $endDate = \Carbon\Carbon::parse($flashsale->end_date . ' ' . $flashsale->end_time);
    
                if ($endDate < $startDate) {
                    $endDate->addDay();
                }
                $currentDateTime->setTimezone($startDate->getTimezone());
    
                if ($currentDateTime >= $startDate && $currentDateTime <= $endDate) {
                    if (is_array($saleEnableArray) && in_array($productId, $saleEnableArray)) {
                        $latestSales[$productId] = [
                            'discount_type' => $flashsale->discount_type,
                            'discount_amount' => $flashsale->discount_amount,
                            'start_date' => $flashsale->start_date,
                            'end_date' => $flashsale->end_date,
                            'start_time' => $flashsale->start_time,
                            'end_time' => $flashsale->end_time,
                        ];
                    }
                }
            }
        }

        if ($details) {
            return view('front_end.sections.product_detail_sale_lable', compact('latestSales'))->render();
        }
        
        return view('front_end.sections.product_sales', compact('latestSales'))->render();
    }

    public static function productSalesTag($slug, $productId)
    {
        $storeId = getCurrenctStoreId($slug);
        date_default_timezone_set('Asia/Kolkata');
        $currentDateTime = \Carbon\Carbon::now();
        $sale_product = FlashSale::where('store_id', $storeId)
            ->where('is_active', 1)
            ->get();
        $latestSales = [];

        foreach ($sale_product as $flashsale) {
            $saleEnableArray = json_decode($flashsale->sale_product, true);
            $startDate = \Carbon\Carbon::parse($flashsale->start_date . ' ' . $flashsale->start_time);
            $endDate = \Carbon\Carbon::parse($flashsale->end_date . ' ' . $flashsale->end_time);

            if ($endDate < $startDate) {
                $endDate->addDay();
            }
            $currentDateTime->setTimezone($startDate->getTimezone());

            if ($currentDateTime >= $startDate && $currentDateTime <= $endDate) {
                if (is_array($saleEnableArray) && in_array($productId, $saleEnableArray)) {
                    $latestSales[$productId] = [
                        'discount_type' => $flashsale->discount_type,
                        'discount_amount' => $flashsale->discount_amount,
                        'start_date' => $flashsale->start_date,
                        'end_date' => $flashsale->end_date,
                        'start_time' => $flashsale->start_time,
                        'end_time' => $flashsale->end_time,
                    ];
                }
            }
        }

       return $latestSales;
    }

    /**
     * THE ONE FLASH-SALE WINDOW PREDICATE. `PRICE-004` / `PRICE-005` / owner ruling `J18`.
     * ====================================================================================
     *
     * Is a flash sale of `$storeId` naming `$productId` live right now, and if so with what
     * discount? `null` means no campaign applies — which is a DIFFERENT answer from a campaign
     * worth nothing, and the two were previously indistinguishable.
     *
     * WHY THIS EXISTS RATHER THAN A COPY IN THE POLICY. `ProductPrice()` carried this loop
     * **twice**, byte for byte, in the two arms of a `module_is_active('PreOrder')` branch, and
     * `productSales()` and `productSalesTag()` carry two further near-copies. A fifth copy inside
     * `App\Support\Commerce\DiscountStackPolicy` would be the one that decides whether a
     * shopper's coupon is withheld, so a disagreement between it and the engine would withhold a
     * coupon for a discount the shopper never received. The predicate has three parts a copy gets
     * wrong:
     *
     *   1. the `$endDate < $startDate` correction, for a campaign whose window crosses midnight;
     *   2. the LAST matching campaign wins — the loop overwrites its entry rather than breaking,
     *      so two live campaigns naming one product resolve to the later ROW, not the better
     *      discount. That is the shipped behaviour and this method keeps it: `J18` asks for
     *      determinism, and "whichever row is last" is at least deterministic, where changing it
     *      would move a charge. Which of two overlapping campaigns should win is named in this
     *      lane's report as an owner question rather than answered here;
     *   3. the `PreOrder` arm, which suppresses the flash sale ENTIRELY for a signed-in customer
     *      looking at an out-of-stock or variant line while pre-ordering is enabled.
     *
     * The timezone call and the string-valued `$currentDateTime` are `ProductPrice()`'s own, kept
     * deliberately: `Carbon::__toString()` renders `Y-m-d H:i:s`, so the string comparisons below
     * order correctly, and a "tidy-up" to Carbon objects would silently change which campaigns are
     * live at the boundary.
     *
     * @param  int|string  $storeId    the tenant, from the authenticated principal or the route's store
     * @param  int|string  $productId  the line's product
     * @param  object|null $product    the already-loaded row, when the caller has one
     * @return array{discount_type: string|null, discount_amount: mixed}|null
     */
    public static function activeFlashSaleFor($storeId, $productId, $product = null): ?array
    {
        if (! is_numeric($storeId) || (int) $storeId <= 0) {
            return null;
        }

        $storeId = (int) $storeId;

        if ($product === null && is_numeric($productId)) {
            $product = Product::find((int) $productId);

            /*
             * `Product` IS NOT TENANT-SCOPED. `config/tenancy.php`'s `scoped_models` does not
             * carry it and `null_tenant` is `open`, so `find()` reaches every tenant's catalogue
             * (`CLAUDE.md` §1). A product of another store cannot be priced by this store's
             * campaigns, so the predicate is written here rather than relied on from the scope.
             */
            if ($product !== null && (int) ($product->store_id ?? 0) !== $storeId) {
                return null;
            }
        }

        /*
         * THE TIMEZONE SET STAYS ABOVE THE SUPPRESSION CHECK, AND THAT ORDERING IS DELIBERATE.
         *
         * Both shipped call sites set it as their FIRST statement, before the `PreOrder` branch
         * (`git show HEAD~:app/Models/FlashSale.php` line 1 of `saleDiscount()`, and
         * `Product::ProductPrice()` likewise). `date_default_timezone_set()` is PROCESS-GLOBAL, so
         * the shipped code leaks `Asia/Kolkata` to everything that calls `now()` later in the same
         * request -- an order's `created_at` included. Returning before it, as a tidier lift would,
         * would silently change those timestamps by five and a half hours on the one path where a
         * pre-order suppresses the campaign. That is a behaviour change on a shipped money path
         * dressed as a refactor, so the leak is preserved exactly where it was and recorded here
         * instead. `PriceExplanation::matchedFlashSale()` is the one caller that restores the
         * previous zone around this call, because a PREVIEW must not mutate process state.
         */
        date_default_timezone_set('Asia/Kolkata');

        if (self::flashSaleSuppressedByPreOrder($storeId, $product)) {
            return null;
        }

        $currentDateTime = \Carbon\Carbon::now()->toDateTimeString();

        $sale_product = FlashSale::where('store_id', $storeId)
            ->where('is_active', 1)
            ->get();

        $latest = null;

        foreach ($sale_product as $flashsale) {
            $saleEnableArray = json_decode($flashsale->sale_product, true);
            $startDate = \Carbon\Carbon::parse($flashsale['start_date'] . ' ' . $flashsale['start_time']);
            $endDate = \Carbon\Carbon::parse($flashsale['end_date'] . ' ' . $flashsale['end_time']);

            if ($endDate < $startDate) {
                $endDate->addDay();
            }
            if ($currentDateTime >= $startDate && $currentDateTime <= $endDate) {
                if (is_array($saleEnableArray) && in_array($productId, $saleEnableArray)) {
                    $latest = [
                        'discount_type' => $flashsale->discount_type,
                        'discount_amount' => $flashsale->discount_amount,
                    ];
                }
            }
        }

        return $latest;
    }

    /**
     * Does the `PreOrder` module suppress this store's flash sale for this line?
     *
     * Lifted verbatim from `ProductPrice()`'s guard, including its `isset()`s and its `==`
     * comparison, because this is the half of the predicate a re-implementation would omit and
     * omitting it withholds a coupon for a discount the shopper never got.
     *
     * `module_is_active()` resolves its principal from `Auth::check()` first (`CLAUDE.md` §1), so
     * from a storefront request with no panel session it answers false and the guard does not
     * engage — which is the shipped behaviour and not something this change may quietly alter.
     */
    private static function flashSaleSuppressedByPreOrder(int $storeId, $product): bool
    {
        if (! module_is_active('PreOrder')) {
            return false;
        }

        $customer = auth('customers')->user() ?? null;
        $pre_order_detail = \Workdo\PreOrder\app\Models\PreOrder::where('store_id', $storeId)->first();

        return isset($customer) && isset($product) && isset($pre_order_detail)
            && $pre_order_detail->enable_pre_order == 'on'
            && (($product->track_stock == 0 && $product->stock_status == 'out_of_stock')
                || ($product->variant_product == 0 && $product->product_stock <= 0)
                || ($product->variant_product == 1));
    }

    public static function ProductPrice($slug, $productId,$variantId = 0,$price=0)
    {
        $store = getStore($slug);
        $storeId = getCurrenctStoreId($slug);
        $product = Product::find($productId);
        if(empty($price))
        {
            if (!empty($product->sale_price)) {
                $price = $product->sale_price;
            } else {
                $price = $product->price;                
            }
        }
        // $price = $product->sale_price;
        $tax = Tax::find($product->tax_id);

        $taxmethod = TaxMethod::where('tax_id',$product->tax_id)->where('store_id', $storeId)->orderBy('priority', 'asc')->first();
        $tax_option = TaxOption::where('store_id', $store->id)
            ->pluck('value', 'name')->toArray();
        
        /*
         * `PRICE-004` / `PRICE-005` / owner ruling `J18` — ONE WINDOW PREDICATE, NOT THREE.
         *
         * This block held the SAME flash-sale loop twice, in the two arms of a
         * `module_is_active('PreOrder')` branch whose `else` was a byte-for-byte copy of its `if`.
         * `Product::activeFlashSaleFor()` is that predicate, with the `PreOrder` guard inside it,
         * so `DiscountStackPolicy` can ask the engine whether a campaign is live instead of
         * carrying a fourth copy that could disagree with this one.
         *
         * `$latestSales` keeps its shape — a one-entry map keyed by product id — because the
         * `$latestSales == null` fill below it and the `foreach` after that are load-bearing for
         * VARIANT products: with no campaign, the fill is what makes the loop run once and take
         * the variant's own price. Changing the shape here would charge a variant line the
         * parent product's price.
         */
        $latestSales = [];
        $ssActiveFlashSale = self::activeFlashSaleFor($store->id, $productId, $product);

        if ($ssActiveFlashSale !== null) {
            $latestSales[$productId] = $ssActiveFlashSale;
        }

        if ($latestSales == null) {
            $latestSales[$productId] = [
                'discount_type' => null,
                'discount_amount' => 0,
            ];
        }
        foreach ($latestSales as $productId => $saleData) {

            if ($product->variant_product == 0) {
                // J17 (owner decision, 2026-11-29): a stored `0` in `sale_price` means "no sale
                // price". These two sites took their base from `$product->sale_price` DIRECTLY,
                // skipping the `!empty($product->sale_price) ? … : $product->price` guard this very
                // method applies twenty lines up — so a merchant who left the field blank was
                // charged `0 - 10.00` clamped to 0.00 (flat) or `0 - 0 x 10/100` = 0.00
                // (percentage) in a flash sale. `GAP-310`.
                //
                // `SalePriceBase::baseFor()` IS that same guard and nothing more. The base for a
                // non-zero sale price is unchanged, so the flash sale still compounds on the sale
                // price (72.00 off 80.00 at 10%) — which discounts may stack and against which
                // base is `J18` and is undecided; this change must not answer it.
                //
                // `PRICE-005` / `J18` (owner ruling, 2026-12-03) NOW ANSWERS THE QUESTION THE
                // PARAGRAPH ABOVE LEFT OPEN. `DiscountStackPolicy::flashSaleBaseFor()` returns
                // exactly `SalePriceBase::baseFor()` for a store that stacks -- which is every
                // store until a merchant configures otherwise, so no shopper's charge moves -- and
                // the LIST price for a store configured for one discount only, where the campaign
                // outranks the standing sale price and so comes off the undiscounted figure.
                $saleBase = \App\Support\Commerce\DiscountStackPolicy::flashSaleBaseFor($product, $store->id);

                if ($saleData['discount_type'] == 'flat') {
                    $price = $saleBase - $saleData['discount_amount'];
                }
                if ($saleData['discount_type'] == 'percentage') {
                    $discount_price =  $saleBase * $saleData['discount_amount'] / 100;
                    $price = $saleBase - $discount_price;
                }
            } else {
                $product_variant_data = ProductVariant::where('product_id', $product->id)->where('id',$variantId)->first();

                if ($product_variant_data) {
                    if ($saleData['discount_type'] == 'flat') {
                        $price = $product_variant_data->price - $saleData['discount_amount'];
                    } elseif ($saleData['discount_type'] == 'percentage') {
                        $discount_price = $product_variant_data->price * $saleData['discount_amount'] / 100;
                        $price = $product_variant_data->price - $discount_price;
                    }else{
                        $price = $product_variant_data->price;
                    }
                }
            }
        }
        $price = max($price, 0);
        if($tax && count($tax->tax_methods()) > 0)
        {
            if(isset($tax_option['price_type']) && isset($tax_option['shop_price']) &&$tax_option['price_type'] == 'inclusive' && $tax_option['shop_price'] == 'including')
            {
                // For inclusive tax, the price already includes tax, so we don't add it again
                // The price remains as is since tax is already included
                $price = $price;
            }
            else{
                // For exclusive tax, add tax to the price
                $tax_price = 0;
                foreach ($tax->tax_methods() as $mkey => $method) {
                    $amount = $method->tax_rate * $price / 100;
                    $tax_price += $amount;
                }
                if(isset($tax_option['round_tax']) && $tax_option['round_tax'] == 1)
                {
                    $include_price = $price + $tax_price;
                    $price = round($include_price);
                }
                else{
                    $price = $price + $tax_price;
                }
            }
        }else{
            $price = $price;
        }
        return $price;
    }

    public static function GetLatestProduct($theme, $slug = null, $no = 2)
    {
        $storeId = getCurrenctStoreId($slug);
        $currentTheme = $theme;
        $lat_products = Product::orderBy('created_at', 'Desc')->where('store_id', $storeId)->where('status' , 1)->limit($no)->get();
        return view('front_end.sections.homepage_latest_product', compact('currentTheme','theme','slug', 'lat_products'))->render();
    }

    public static function GetLatProduct($theme, $slug = null, $no = 1)
    {
        $storeId = getCurrenctStoreId($slug);
        $currentTheme = $theme;
        $latest_pro = Product::orderBy('created_at', 'Desc')->where('store_id', $storeId)->where('status' , 1)->limit($no)->first();
        $store = getStore($slug);
        return view('front_end.sections.home_latest_product', compact('currentTheme','theme', 'storeId','slug', 'latest_pro','store'))->render();
    }

    public static function ProductPageBestseller($theme, $slug = null)
    {
        $currentTheme = $theme;
        $storeId = getCurrenctStoreId($slug);
        $Category = Category::where('store_id', $storeId)->get()->pluck('name', 'id');
        $Category->prepend('All Products', '0');
        $homeproducts = Product::where('store_id', $storeId)->where('status' , 1)->get();
        $store = getStore($slug);
        return view('front_end.sections.bestseller_product', compact('theme','homeproducts', 'Category', 'slug', 'storeId','store', 'currentTheme'))->render();
    }

    // Calculate Product Inclusive amount
    public static function productTaxIncludeAmount($theme = null, $slug = null, $amount = 0, $taxId = null)
    {
        $storeId = getCurrenctStoreId($slug);
        $tax_price = 0;
        $tax_option = TaxOption::where('store_id',$storeId)
        ->pluck('value', 'name')->toArray();
        if ($tax_option && $tax_option['price_type'] == 'inclusive') {
            $tax_price = Cart::getProductTaxAmount($taxId, $amount, $storeId, $theme, null, null, null, true);
        }

        return $amount + $tax_price;
    }

    public function getOriginalPriceAttribute()
    {
        $variantId = $this->getAttribute('variantId');
        $variantName = $this->getAttribute('variantName');
        $variant_data = ProductVariant::where('variant', $variantName)->where('product_id', $this->id)->first();

        $variant_id = !empty($variantId) ? $variantId : ($variant_data ? $variant_data->id : null);
        $price = $this->price;
        if ($this->variant_product == 1) {
            $ProductStock = ProductVariant::find($variant_id);
            $price = 0;
            if (!empty($ProductStock)) {
                if ($ProductStock->price == 0 && $ProductStock->variation_price == 0) {
                    $price = $this->price;
                } else {
                    $price = $ProductStock->variation_price;
                }
            }
        }
        return SetNumber($price);
    }

    public function getFinalPriceAttribute()
    {
        $variantId = $this->getAttribute('variantId');
        $variantName = $this->getAttribute('variantName');
        $variant_data = ProductVariant::where('variant', $variantName)->where('product_id', $this->id)->first();

        $variant_id = !empty($variantId) ? $variantId : ($variant_data ? $variant_data->id : null);
        $price = $this->price;
        $discount_type = $this->discount_type;
        $discount_amount = $this->discount_amount;
        date_default_timezone_set('Asia/Kolkata');
        $currentDateTime = \Carbon\Carbon::now()->toDateTimeString();
        $sale_product = \App\Models\FlashSale::where('store_id', getCurrentStore())
            ->get();
        $latestSales = [];
        foreach ($sale_product as $flashsale) {
            if($flashsale->is_active == 1)
            {
                $saleEnableArray = json_decode($flashsale->sale_product, true);
                $startDate = \Carbon\Carbon::parse($flashsale['start_date'] . ' ' . $flashsale['start_time']);
                $endDate = \Carbon\Carbon::parse($flashsale['end_date'] . ' ' . $flashsale['end_time']);

                if ($endDate < $startDate) {
                    $endDate->addDay();
                }

                if ($currentDateTime >= $startDate && $currentDateTime <= $endDate) {
                    if (is_array($saleEnableArray) && in_array($this->id, $saleEnableArray)) {
                        $latestSales[$this->id] = [
                            'discount_type' => $flashsale->discount_type,
                            'discount_amount' => $flashsale->discount_amount,
                        ];
                    }
                }
            }
        }
        if ($latestSales == null) {
            $latestSales[$this->id] = [
                'discount_type' => $this->discount_type,
                'discount_amount' => $this->discount_amount,
            ];
        }
        foreach ($latestSales as $productId => $saleData) {

            if ($this->variant_product == 0) {
                if ($saleData['discount_type'] == 'flat') {
                    $price = $this->price - $saleData['discount_amount'];
                }
                if ($saleData['discount_type'] == 'percentage') {
                    $discount_price =  $this->price * $saleData['discount_amount'] / 100;
                    $price = $this->price - $discount_price;
                }
            } else {
                $product_variant_data = ProductVariant::where('product_id', $this->id)->where('id',$variant_id)->first();

                if ($product_variant_data) {
                    if ($saleData['discount_type'] == 'flat') {
                        $price = $product_variant_data->price - $saleData['discount_amount'];
                    } elseif ($saleData['discount_type'] == 'percentage') {
                        $discount_price = $product_variant_data->price * $saleData['discount_amount'] / 100;
                        $price = $product_variant_data->price - $discount_price;
                    }else{
                        $price = $product_variant_data->price;
                    }
                }
            }
        }
        return SetNumber($price);
    }

    public static function instruction_array($store_id = null)
    {
        $return = [];
        if (!empty($theme_id)) {
            $path = base_path('themes/' . $theme_id . '/theme_json/homepage.json');
            $json = json_decode(file_get_contents($path), true);
            $setting_json = AppSetting::select('theme_json')
                ->where('page_name', 'main')
                ->where('store_id', $store_id)
                ->first();
            if (!empty($setting_json)) {
                $json = json_decode($setting_json->theme_json, true);
            }
            foreach ($json as $key => $value) {
                if ($value['unique_section_slug'] == 'homepage-plant-instruction') {
                    if ($value['array_type'] == 'multi-inner-list') {
                        for ($i = 0; $i < $value['loop_number']; $i++) {
                            foreach ($value['inner-list'] as $key1 => $value1) {
                                // $img_path = '';
                                // $description = '';
                                if ($value1['field_slug'] == 'homepage-plant-instruction-image') {
                                    $img_path = $value1['field_default_text'];
                                    if (!empty($json[$key][$value1['field_slug']])) {
                                        if (!empty($json[$key][$value1['field_slug']][$i]['image'])) {
                                            $img_path = $json[$key][$value1['field_slug']][$i]['image'];
                                        }
                                    }
                                }
                                if ($value1['field_slug'] == 'homepage-plant-instruction-description') {
                                    $description = $value1['field_default_text'];
                                    $return[$i]['description'] = $value1['field_default_text'];
                                    if (!empty($json[$key][$value1['field_slug']])) {
                                    }
                                }
                            }
                            $return[$i]['img_path'] = $img_path;
                            $return[$i]['description'] = $description;
                        }
                    }
                }
            }
        }
        return $return;
    }

    public static function VariantAttribute($id = 0)
    {
        $return = '';
        if ($id) {
            $ProductVariant = ProductAttribute::find($id);
            if (!empty($ProductVariant)) {
                $return = $ProductVariant;
            }
        }
        return $return;
    }

    public static function productImageDelete($product)
    {
        $ProductImages = ProductImage::where('product_id', $product->id)->get();

        $Product = Product::find($product->id);
        $file_path1 = [];
        foreach ($ProductImages as $key => $ProductImage) {
            $file_path1[] =  $ProductImage->image_path;
        }
        $file_paths2[] = $Product->cover_image_path;
        if (!empty($Product->downloadable_product)) {
            $file_paths2[] = $Product->downloadable_product;
        }
        if ($Product->preview_type == "Video File" && !empty($Product->preview_content) && \File::exists(base_path($Product->preview_content))) {
            $file_paths2[] = $Product->preview_content;
        }
        $file_path = array_merge($file_path1, $file_paths2);
        Utility::changeproductStorageLimit(\Auth::user()->creatorId(), $file_path, $file_path1);
        /*
         * THIS LOOP IS REDUNDANT, AND IT IS KEPT -- which is the opposite of the answer P1-INV-25
         * gave to the same shape, so the difference is recorded here rather than left to look like
         * an inconsistency.
         *
         * `changeproductStorageLimit()` above already deletes every file it resolved
         * (Utility.php:877-882), and `$file_path` includes `$file_path1`, so these gallery files
         * are gone before this loop runs. A P1-INV-09 mutant removing the loop SURVIVED all 148
         * tests across the four media suites.
         *
         * IN P1-INV-25 the identical loop WAS removed, from `ProductController::destroy()`. The
         * difference is reachability: `destroy()` is a live route, so a surviving mutant there
         * proved the code dead. `productImageDelete()`'s ONLY caller is
         * `CategoryController:585-590`, which that file's own comment records as
         * "UNREACHABLE-BY-DESIGN" since the D13 guard refuses a category delete while any product
         * carries the category -- and it is kept deliberately, as the last line of defence for an
         * irreversible disk operation. A mutant cannot distinguish dead code from code no test can
         * reach, so removing anything here would be deleting a defence on the strength of the
         * unreachability that defence exists to survive.
         *
         * (The third argument to changeproductStorageLimit() above is also surplus -- the method
         * takes two -- and is left for the same reason: this path is not live, and editing it buys
         * nothing while risking the one thing it is kept for.)
         */
        if (!empty($ProductImages)) {
            // image remove from product variant image
            foreach ($ProductImages as $key => $ProductImage) {
                \App\Services\StoredUpload::delete($ProductImage->image_path, \Auth::user()->creatorId());
            }
        }

        ProductImage::where('product_id', $product->id)->delete();

        ProductVariant::where('product_id', $product->id)->delete();

        Cart::where('product_id', $product->id)->delete();

        $Product = Product::find($product->id);
        if (!empty($Product)) {
            // image remove from description json
            $description_json = $Product->other_description_api;
            if (!empty($description_json)) {
                $description_json = json_decode($Product->other_description_api, true);
                foreach ($description_json['product-other-description'] as $key => $value) {
                    if ($value['field_type'] == 'photo upload') {
                        \App\Services\StoredUpload::delete($value['value'], \Auth::user()->creatorId());
                    }
                }
            }

        }
    }

    public static function actionLinks($store, $product)
    {
         // If $store is a string, assume it's a slug and fetch the store
        if (is_string($store)) {
            $store = Store::where('slug', $store)->first();
        }

        // If store is still null, return empty or handle the error
        if (!$store || !($store instanceof Store)) {
            return ''; // or throw an exception, log, etc.
        }
            $slug = $store->slug;
            return view('front_end.hooks.action_link', compact('product', 'store' , 'slug'))->render();
    }

    public function Tax()
    {
        return $this->hasOne(Tax::class, 'id', 'tax_id');
    }
    public static function ProductcardButton($slug, $product)
    {
        return view('front_end.hooks.card_button', compact('product', 'slug'))->render();
    }

    public static function getProductPrice($product, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.product_price', compact('product', 'store','slug'))->render();
    }

    public static function ManageProductPrice ($item, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.manage_product_price', compact('item', 'store','slug'))->render();
    }

    public static function ManageCartPrice ($item, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.manage_cart_price', compact('item', 'store','slug'))->render();
    }

    public static function ManageCheckoutPrice ($item, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.manage_checkout_price', compact('item', 'store','slug'))->render();
    }

    public static function ManageCheckoutProductPrice ($item, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.manage_checkout_product_price', compact('item', 'store','slug'))->render();
    }

    public static function ManageCartListPrice ($item, $store) {
        $slug = $store->slug;
        return view('front_end.hooks.manage_cartlist_price', compact('item', 'store','slug'))->render();
    }

    public function menuItems()
    {
        return $this->morphMany(MenuItem::class, 'menu_itemable');
    }
}