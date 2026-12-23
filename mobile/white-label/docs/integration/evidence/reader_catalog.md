# Store Syria backend — Catalog domain reader

- Repo: `/home/user/syriastore98` @ commit `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only; no vendor/).
- Written: 2026-10-20 by the "catalog" domain reader.
- Legend: **CONFIRMED** = read in code at this commit (path:line cited). **INFERRED** = deduced from code (e.g. framework default, PHP semantics, or a code path traced but not executed). **UNKNOWN** = could not be established from the repo.
- No secrets opened or quoted. `.env` was not read.

---

## 0. Headline findings (summary; details and citations below)

1. **Envelope is always `{status, message, data}` plus an unconditional `max_price` key** (default `0`) and an optional `count` key (cart count) placed *before* `status` — `app/Traits/ApiResponser.php:26-44` (`isset($max_price)` is always true for the default `0`). HTTP 200 is used for most errors; `status:0`. CONFIRMED.
2. **Every catalog route, including every `*-guest` route, requires a valid Sanctum Bearer token** — `routes/api.php:56-131` all carry `custom.auth`, and `app/Http/Middleware/CustomAuth.php:56-58` returns 401 when no bearer. "Guest" is only a difference in controller logic (no cart count), not in auth. CONFIRMED.
3. **Two advertised catalog routes are dead**: `POST {slug}/random-product` points at `ApiController::random_product`, which does not exist anywhere (`routes/api.php:122`; grep of `function random_product` across app/, packages/, routes/ = 0 hits) → INFERRED 500. `POST {slug}/discount-products` eager-loads a non-existent relation `CategoryctData` (`ApiController.php:6687`, only occurrence in repo) → INFERRED `RelationNotFoundException` 500 on every call; it also filters products by *flash-sale ids* instead of product ids (`:6680-6687`).
4. **Catalog product payloads are raw Eloquent `Product` rows** (all DB columns incl. `product_attribute`, `custom_field`, `description` HTML, `store_id`) plus four appended attributes `in_cart`, `in_whishlist`, `final_price`, `category_name` (`app/Models/Product.php:61`). There is **no full-URL accessor on Product**: `cover_image_path` is a relative path such as `uploads/{store_id}/{rand}_{time}_{origname}` (`app/Http/Controllers/ProductController.php:169,225,240`; `app/Models/Utility.php:410-416`); clients must prefix it with `image_url` from `POST {slug}/` (`ApiController.php:4443-4449`). `ProductImage` and `Category` DO append `*_full_url` (`ProductImage.php:19,27-29`; `Category.php:32,65-79`).
5. **`final_price` (appended) effectively equals `products.price`, not `sale_price`, for API consumers**: `Product::getFinalPriceAttribute()` (`Product.php:501-569`) resolves flash sales via `getCurrentStore()` which reads `auth()->user()` on the default `web` guard (`app/Helper/helper.php:387-394`; `config/auth.php:16-19`); a customer token logs into the `customers` guard only (`CustomAuth.php:78-79`), so the store resolves to `null`, no flash sale matches, and the fallback reads `$this->discount_type` / `$this->discount_amount` which are **not columns on `products`** (base migration `database/migrations/2023_12_26_092822_create_products_table.php:15-55`; no addon migration adds them). INFERRED (traced, not executed). `sale_price` is only ever used by `Product::ProductPrice()` (`Product.php:305-317`), which the catalog endpoints never call (cart endpoints do: `ApiController.php:334,346,616,628,640`).
6. **Prices are strings**: every price that goes through `SetNumber()` is `number_format($n, 2)` with thousands separators stripped → e.g. `"12.00"` (`helper.php:129-138`). Raw `price`/`sale_price` on Product rows stay numeric floats. `SetNumber` truncates string input to its first integer run (`preg_match('/\d+/')`) — `"12.50"` becomes `"12.00"`. CONFIRMED.
7. **No "SubCategory"/"MainCategory" models exist** — a single `categories` table with `parent_id` (default 0) (`Category.php:16-26,111-119`; migration `2023_12_25_093024:21`). `main_category`/`home_category`/`category` endpoints do **not** filter `parent_id = 0`, so children appear as top-level rows too. CONFIRMED.
8. **`sub-category` (auth variant) is broken for children**: it filters `parent_id = $maincategory->category_id`, and `Category` has no `category_id` attribute → `WHERE parent_id IS NULL` → never matches (parent_id is NOT NULL default 0) → only the synthetic "All Products"/"Trending Products" rows come back (`ApiController.php:5622-5627`). The guest variant uses `$request->category_id` and works (`:5683-5686`). INFERRED (logic traced).
9. **Reviews/ratings use the `testimonials` table** (`App\Models\Testimonial`), not the `ProductReview` addon. `product_detail` builds a review array from `Testimonial` rows (`user_*` fields via `UserData`, `Testimonial.php:28-31`); the rating endpoints are `ApiController.php:4804-4861`. Authorization of the review endpoints: details withheld from the public repository (D-023). CONFIRMED.
10. **Variant addressing**: variant rows are named by the option terms joined with `-` (e.g. `Red-XL`) in `product_variants.variant`; `sku = str_replace(' ', '_', name) . product_sku_x` (`ProductController.php:780-787`). `check-variant-stock` looks up by `sku` (`ApiController.php:5755`); `variant-list` looks up by the `-`-joined `variant` string parsed from a JSON-ish/CSV/array `variant` field (`:7322-7395`). The `variant` option list for the detail page is reconstructed from `products.product_attribute` JSON (`:4660-4696`). `variant-list` for a *non-variant* product always ends in an error `Variant not found.` after computing prices (`:7353-7367`). CONFIRMED.
11. **`product_type` discriminator**: `NULL` = normal, `'digital'` (DigitalProduct addon, `packages/workdo/DigitalProduct/src/app/Http/Controllers/DigitalProductController.php:35,135`), `'auction'` (AuctionProduct addon). Listing endpoints `bestseller`, `tranding-category-product`, `recent-product`, `releted-product`, `sub-category` products, `product-detail.releted_products` and the `max_price` computation filter `product_type IS NULL`; `search`, `categorys-product`, `home-category` do not. CONFIRMED.
12. **Addon modules that touch the catalog exist but expose no customer API of their own** (each `routes/api.php` is a WorkDo stub behind an authentication guard that fails closed → dead): DigitalProduct, BundleProduct, WholesaleProduct, PreOrder, ProductPricing, CartQuantityControl (adds `minimum_quantity`/`maximum_quantity` to `products` and `product_variants`), ProductReview, ProductBadgeManagement, AuctionProduct, RecentlyViewedProducts, ProductCompare, FrequentlyProduct, ProductCatelog (`packages/workdo/` listing). PreOrder/WholesaleProduct/CartQuantityControl/ProductPricing/SizeGuideline/PartialPayments are consulted inside `ApiController` cart/order code via `module_is_active()` (9/6/2/1/11/2 call sites), **not** inside the catalog methods read here. CONFIRMED.
13. **`product_json` is an *order* snapshot, not a catalog field**: `orders.product_json = json_encode($cartlist['product_list'])` where `product_list` entries are built in `cart_list` (`ApiController.php:3003,3218`; `:6786,7130`; entry keys at `:657-706`). The addon table `product_pricing_rules.product_json` is an unrelated column (`packages/workdo/ProductPricing/src/database/migrations/2024_05_29_065901_...:20`). CONFIRMED.

---

## 1. Transport conventions (apply to every endpoint below)

| Aspect | Value | Evidence | Status |
|---|---|---|---|
| Base path | `/api/{slug}/<action>` — `routes/api.php` is mounted as the `api` route file (`bootstrap/app.php:10`), Laravel default prefix `api` | `routes/api.php:53-131`; contract manifest lists `/api/{slug}/…` (`tests/Support/ApiContract/manifests/server-api-routes.json:137-214`) | CONFIRMED |
| Verb | `POST` for every catalog route (even pure reads) | `routes/api.php:56-131` | CONFIRMED |
| Tenant | resolved from the `{slug}` path segment via `getStore($slug)` | `app/Helper/helper.php:2406-2409` | CONFIRMED |
| Auth | `custom.auth` on all catalog routes; needs `Authorization: Bearer {id}\|{plain}` (Sanctum `PersonalAccessToken::findToken`); missing/invalid → `{"status":0,"message":"Unauthenticated.","data":{"message":"Unauthenticated."}}` HTTP 401; a Customer token logs into guard `customers` | `app/Http/Middleware/CustomAuth.php:47-105` | CONFIRMED |
| Success envelope | `{"status":1,"message":"…","data":<payload>,"max_price":0}`; when a count is passed: `{"count":<n>,"max_price":0,"status":1,…}` (`array_merge` puts `count`/`max_price` first) | `app/Traits/ApiResponser.php:26-44` | CONFIRMED |
| Error envelope | `{"status":0,"message":"…","data":{"message":"…"}}`, HTTP code defaults to **200**; 4th arg is `$status`, 5th `$count_data` | `ApiResponser.php:54-67` | CONFIRMED |
| `count` semantics | = number of `carts` rows for the logged-in customer in this store (“cart badge”), passed on auth variants | e.g. `ApiController.php:4605-4609, 4712` | CONFIRMED |
| Pagination | Laravel `paginate(N)` serialised directly as `data` → `{current_page, data:[…], first_page_url, from, last_page, last_page_url, links, next_page_url, path, per_page, prev_page_url, to, total}`; page via `?page=` | Laravel `LengthAwarePaginator::toArray()` (vendor absent, cannot cite) | INFERRED |
| Numbers | `SetNumber()` → string `"12.00"`; raw model floats stay numeric | `helper.php:129-138` | CONFIRMED |
| Caching | `Product`, `Category`, `ProductVariant`, `Wishlist`, `Testimonial`, etc. use `GeneaLabs\LaravelModelCaching\Traits\Cachable` → query results may be served from cache | `Product.php:5,16`; `Category.php:5,14` | CONFIRMED |
| Tenant scope | Store scoping is expressed per endpoint query using the store resolved from `{slug}`; the catalog models carry the `BelongsToStore` trait | `app/Models/Concerns/BelongsToStore.php` | CONFIRMED |
| Images | `get_file($path)`: local → `url($path)` (APP_URL + `/` + path); wasabi → `https://s3.{region}.wasabisys.com/{bucket}/{path}`; s3 → `Storage::disk('s3')->url()`; storage driver read from the *super admin's* settings | `helper.php:141-205` | CONFIRMED |
| Upload dir | products: `uploads/{store_id}/…`, videos `uploads/{store_id}/video`, filename `{rand}_{time}_{original}`; stored paths are relative (storage configuration details withheld from the public repository (D-023)) | `ProductController.php:169,225,250,407-422`; `Utility.php:380-416` | CONFIRMED |
| Default cover | `uploads/cover_image_path/default.jpg` used by controllers when `cover_image_path` is empty (API endpoints do not substitute it) | `ProductController.php:2382-2388` | CONFIRMED |

---

## 2. Model / field table

### 2.1 `products` → `App\Models\Product` (`app/Models/Product.php`)

Columns (CONFIRMED from `database/migrations/2023_12_26_092822_create_products_table.php:15-55` unless noted):

| Column | Type / default | Notes |
|---|---|---|
| `id` | bigint PK | |
| `name` | string | |
| `slug` | string null | `Product::slugs()` lowercases, keeps `\p{L}\p{N}`, spaces→`-` (Arabic preserved) `Product.php:69-93` |
| `tag_id` | string null | CSV of `tags.id`; `tagData()` explodes it `Product.php:119-127` |
| `category_id` | FK categories (cascade) | relation `ProductData()` = hasOne Category `Product.php:100-103`; appended `category_name` `:64-67` |
| `brand_id` | bigint null | added `2024_03_21_071117:15`; relation `brand()` `Product.php:105-108` (NOT eager-loaded by any catalog endpoint) |
| `label_id` | bigint null | added `2024_03_26_102706:15`; relation `label()` `Product.php:110-112` |
| `tax_id` | **string** null | relation `Tax()` `Product.php:694-697` |
| `tax_status` | string null | values `taxable`/`shipping_only`/`none` `Tax.php:18-27` |
| `shipping_id` | int null | |
| `preview_type` | string null | values seen: `'Video File'`, `'Video Url'`, `'iFrame'` (grep over app/packages) |
| `preview_video`, `preview_content`, `video_url` | string null | |
| `trending` | int 0/1 | |
| `status` | int default 1 (0 inactive) | |
| `track_stock` | int 0/1 | |
| `stock_order_status` | string null | values seen: `not_allow`, `notify_customer`, `''` |
| `price` | float 0 | regular price |
| `sale_price` | float 0 | |
| `product_type` | string null | added `2024_04_18_085057:15`; `null`/`digital`/`auction` |
| `product_stock` | int 0 | |
| `minimum_quantity`, `maximum_quantity` | int default 1 | **addon** CartQuantityControl `packages/workdo/CartQuantityControl/src/database/migrations/2024_05_22_091905_add_minimum_quantity_to_products.php:16-17` (present only if that migration ran) |
| `low_stock_threshold` | int 0 | |
| `downloadable_product` | string null | file path (digital) |
| `product_weight` | int null | |
| `cover_image_path` | string null | relative path (see §1) |
| `cover_image_url` | string null | full URL at upload time (`$path['full_url']`) |
| `stock_status` | string default `0` | values seen: `in_stock`, `out_of_stock`, `on_backorder` |
| `variant_product` | bool default **1** | 0 = simple, 1 = has variants |
| `attribute_id` | string null | CSV of `product_attributes.id` or `0` `ProductController.php:195-198,289` |
| `product_attribute` | text(1000) null | JSON, see §3.2 |
| `custom_field_status` | bool 0 | |
| `custom_field` | longtext null | |
| `description` | longtext null | raw HTML |
| `detail`, `specification` | text null | |
| `average_rating` | double(8,2) 0 | written by `Testimonial::AvregeRating()` as `number_format(avg,0)` (integer-rounded) `Testimonial.php:39-54` |
| `store_id` | bigint null idx | |
| `created_by` | int | |
| `is_active` | int null | |
| `created_at`, `updated_at` | | |

Not columns but referenced in code (INFERRED null at runtime): `discount_type`, `discount_amount` (`Product.php:509-510,539-540`; `ProductVariant.php:33-34,72-73`), `default_variant_id` (`Wishlist.php:49,58`), `variant_attribute` (`ApiController.php:4780`), `other_description_api` (`Product.php:664`), `variant_id` (`helper.php:1148`).

`$fillable` = the column list above minus `created_by`/`is_active` (`Product.php:17-58`).
`$appends = ["in_cart", "in_whishlist", "final_price", "category_name"]` (`Product.php:61`):
- `in_cart` → `Cart::where(product_id, customer_id)->exists()` using `auth('customers')` (`:187-191`)
- `in_whishlist` → `Wishlist::where(product_id, customer_id)->exists()` (`:177-185`)
- `final_price` → string, see finding 5 (`:501-569`)
- `category_name` → `ProductData->name` (`:64-67`)
Each appended attribute costs extra queries per row (N+1) — INFERRED performance note.

Other accessors/helpers: `original_price` (not appended; variant → `variation_price`) `:479-499`; `Product::ProductPrice($slug,$id,$variantId,$price)` = sale_price||price → flash-sale discount → + exclusive tax (`:305-435`); `Product::Sub_image()` `:155-174`; `Product::productSalesTag()` `:268-303`; `Product::instruction_array()` always returns `[]` because `$theme_id` is undefined inside (`:571-614`, test at `:574`) — INFERRED; `reviewData()` = `hasMany(Testimonial, 'id', 'product_id')` with reversed keys (`:114-117`) — INFERRED broken, unused by API.

### 2.2 `product_variants` → `App\Models\ProductVariant` (`app/Models/ProductVariant.php`)

Columns (`database/migrations/2024_01_01_104858_create_product_variants_table.php:15-33`):

| Column | Type | Notes |
|---|---|---|
| `id` | PK | |
| `product_id` | FK products cascade | |
| `variant` | string | `-`-joined option terms, e.g. `Red-XL` (`ProductController.php:780`; `ProductVariant.php:117`) |
| `sku` | string | `str_replace(' ', '_', name) . product_sku_x` (`ProductController.php:787`) |
| `price` | double(10,2) | **sale** price of the variant (`ProductController.php:784`: from `product_sale_price_x`) |
| `variation_price` | double null | **regular** price (`:786`) |
| `stock` | int 0 | only maintained when `variation_option` contains `manage_stock` (`:790-800`) |
| `minimum_quantity`, `maximum_quantity` | int 1 | addon CartQuantityControl `…/2024_05_30_110102:16-17` |
| `weight` | int null | |
| `stock_order_status` | string null | |
| `low_stock_threshold` | int 0 | |
| `downloadable_product` | string null | |
| `variation_option` | string null | CSV with trailing comma, e.g. `manage_stock,` (`:770-775,782`) |
| `description` | text null | |
| `stock_status` | string null | |
| `shipping` | string null | |
| `store_id` | bigint null idx | |

`$fillable` = `product_id, variant, sku, price, stock, store_id, minimum_quantity, maximum_quantity` (`ProductVariant.php:12-22`).
Accessors (none appended): `original_price` = `variation_price ?: price` (`:24-27`); `discount_price` = product-level `discount_type/amount` (nonexistent → `"0.00"`) (`:29-39`); `final_price` = flash-sale-adjusted `price` (`:41-101`, same `getCurrentStore()` caveat).

### 2.3 `categories` → `App\Models\Category` (`app/Models/Category.php`) — one table for main + sub categories

Columns (`2023_12_25_093024_create_categories_table.php:15-25`): `id, name (null), slug, image_url (null), image_path (null), icon_path (null), parent_id (bigint default 0), trending (0/1), status (0/1 default 0), store_id, timestamps`.
`$fillable` `Category.php:16-26`; `$hidden = ['image_url']` `:28-30`; `$appends = ["demo_field","total_product","image_path_full_url","icon_path_full_url"]` `:32`:
- `demo_field` → literal `"demo_field"` (`:38-41`)
- `total_product` → `COUNT(products where category_id = id)` (`:51-54`) (one query per row)
- `image_path_full_url` / `icon_path_full_url` → `get_file(path)` or `[]` when empty (`:65-79`) — **type varies string|array**
Relations: `product_details()` hasMany Product; `parent_category()` belongsTo; `children()` hasMany by `parent_id` (`:43-45,111-119`). Non-appended accessor `icon_img_path` (fallback `uploads/require/dot.png`) `:56-63`; `maincategory_id` = id `:47-49`.

### 2.4 `product_brands` → `ProductBrand`; `product_labels` → `ProductLabel`

- brands: `id, name, slug, logo (longtext), status (tinyint 1), is_popular (tinyint 0), store_id FK, created_by FK, timestamps` (`2024_03_21_051038:15-26`); `$fillable` `ProductBrand.php:13-15`.
- labels: `id, name, slug, status, store_id, created_by, timestamps` (`2024_03_26_090355:15-24`); `$fillable` `ProductLabel.php:13-15`.
- **Neither is returned or eager-loaded by any customer catalog endpoint** (only `brand_id`/`label_id` ids appear on Product rows, and `categorys-product` even omits those two ids from its `select`). Admin API has `addproductbrand`/`addproductlable` (`routes/api.php:367-377`). CONFIRMED.

### 2.5 `product_images` → `ProductImage`

`id, product_id (int null), image_path, image_url, store_id, timestamps` (`2024_01_02_064847:15-20`). `$fillable product_id,image_path,image_url` (`ProductImage.php:13-17`); `$hidden image_url`; `$appends demo_field ("demo field"), image_path_full_url = get_file(image_path)` (`:19-29`).

### 2.6 Tax: `taxes` → `Tax`, `tax_methods`, `tax_options` ("ProductTax" = `products.tax_id`)

- `taxes`: `id, name, store_id` (`2023_12_22_060417:15-18`); `Tax::$appends = demo_field, tax_string` where `tax_string` reads non-existent `tax_type/tax_name/tax_amount` → `" ()"`-like string (`Tax.php:29-41`) INFERRED.
- `tax_methods`: `id, name, tax_rate (string), tax_id FK, country_id, state_id, city_id, priority (string), enable_shipping, store_id` (`2023_12_25_040519:15-30`). `Tax::tax_methods()` returns the methods sharing the lowest `priority` (`Tax.php:128-136`).
- `tax_options`: `name/value` KV per store (`2023_12_22_101328:15-20`); keys used: `price_type` (`inclusive`), `shop_price` (`including`), `round_tax` (`Product.php:409,422`).
- `Tax::TaxCount($data)` returns `{original_price, tax_info:[{tax_name,tax_rate,tax_amount,id,tax_price}], total_tax_price, final_price, currency_name, currency, tax_name, tax_rate, tax_type:'percentage'}` (`Tax.php:43-126`) — used by `variant-list`.

### 2.7 Reviews / ratings: `testimonials` → `Testimonial` (the table the API uses)

Columns (`2023_12_26_095726:15-27` + `2024_03_19_104643:16`): `id, category_id (FK, default 0), product_id (null), rating_no (int 0), title, description, avatar (text), username (text), status (1), store_id, user_id (int default 1), timestamps`.
`$fillable` `Testimonial.php:14-16`; relations `MainCategoryData` (Category), `ProductData` (Product), `UserData` = `hasOne(User)` (`:18-31`). `AvregeRating($product_id)` recomputes `products.average_rating` (`:39-54`).
Addon `packages/workdo/ProductReview` has its own `product_reviews` table (`…/2024_03_22_062715:15-25`: `category_id, product_id, rating_no, title, description, status, store_id`) and only **web** storefront routes (`…/src/routes/web.php:18-25`); not used by `ApiController`. CONFIRMED.

### 2.8 `wishlists` → `Wishlist`

Columns (`2024_01_22_040531:15-24`): `id, customer_id (int 0), product_id (FK null default 0), variant_id (int 0), status (1), store_id, timestamps`. `$fillable customer_id, category_id, product_id, status` (`Wishlist.php:13-15`; note `category_id` is not a column, `variant_id` is set by property). `$appends = demo_field, product_name, product_image (= cover_image_path), variant_name, original_price, final_price` (`:17-87`); `variant_name` depends on `products.default_variant_id` which does not exist → always `''` (INFERRED). Relations `UserData` (Customer), `CategoryData`, `ProductData` (Product), `GetVariant` (`:89-107`).

### 2.9 Discounts: `flash_sales` → `FlashSale`

`id, name, start_date, end_date, start_time, end_time, sale_product (string 255 = JSON array of product ids), discount_type ('percentage'|'flat'), discount_amount (float), is_active, created_by, store_id` (`2023_12_25_093243:15-27`; fillable `FlashSale.php:11-24`). Applied by `Product::ProductPrice`, `getFinalPriceAttribute`, `ProductVariant::getFinalPriceAttribute` when `now()` (Asia/Kolkata forced, `Product.php:325`) is inside the window and product id is in `sale_product`.

### 2.10 Attribute dictionary: `product_attributes` / `product_attribute_options`

`ProductAttribute $fillable name, slug, terms, store_id`; `attributeOptions()` ordered by `order` (`ProductAttribute.php:17-19,51-54`). `ProductAttributeOption $fillable attribute_id, terms, order, store_id` (`ProductAttributeOption.php:15-17`). `Utility::ProductAttribute($id)` = `ProductAttribute::find(json_decode($id))` (`Utility.php:2617-2622`).

### 2.11 Addon catalog tables (exist; no customer API) — CONFIRMED from migrations

| Module | Table / columns | Evidence |
|---|---|---|
| DigitalProduct | `digital_product_images(id, product_id, image_path, image_url, store_id)`; products get `product_type='digital'`, `downloadable_product` | `packages/workdo/DigitalProduct/src/database/migrations/2024_09_18_102922_…:15-20`; controller `:35,135,254`; cart_list swaps image for digital products `ApiController.php:661-666` |
| BundleProduct | `bundle_products(id, product_id, bundle_products (string), created_by, store_id)` | `…/BundleProduct/src/database/migrations/2024_09_12_115930_…:15-20` |
| WholesaleProduct | `wholesale_products(id, product_id, min_qty, max_qty, per_product_price, store_id)` | `…/WholesaleProduct/src/database/migrations/2024_04_19_121859_…:15-21` |
| PreOrder | `pre_orders(enable_pre_order 'off', name, message, …)`, `pre_order_settings(product_id, variant_id, available_date, qty, status)`, `pre_order_histories`, `carts.order_type` | `…/PreOrder/src/database/migrations/*:17-25` |
| ProductPricing | `product_pricing_rules(pricing_method, quantity_type, field_json, product_json, product_get_json, conditions, rule_status, …)` | `…/ProductPricing/src/database/migrations/2024_05_29_065901_…:16-26` |
| CartQuantityControl | adds `minimum_quantity`/`maximum_quantity` to `products` and `product_variants` | see §2.1/2.2 |
| ProductReview | `product_reviews` (see §2.7) | |
| Others present (not read): AuctionProduct, ProductBadgeManagement, ProductCompare, FrequentlyProduct, RecentlyViewedProducts, ProductCatelog, ProductQuickView, ProductImageZoom, CountDownTimer | `ls packages/workdo` | CONFIRMED existence only |

All addon `src/routes/api.php` files are WorkDo stubs (`Route::middleware('auth:api')->get('/<module>', …)`; WholesaleProduct uses `auth:sanctum`) that fail closed (authentication, configuration; register entry `docs/STABILIZATION-REGISTER.md:435`) → dead. CONFIRMED.

---

## 3. Catalog data conventions

### 3.1 Stock

- Simple product: `track_stock`, `product_stock`, `stock_status` (`in_stock|out_of_stock|on_backorder`), `stock_order_status` (`not_allow|notify_customer|''`), `low_stock_threshold`; store setting `out_of_stock_threshold` consulted in `variant-list` (`ApiController.php:7351`) and order code.
- Variant product: `product_variants.stock` is authoritative only when `variation_option` contains `manage_stock`; otherwise the product-level stock/status is used (`:7396-7420`; `ProductController.php:790-800`).
- Pre-order flag (addon) overrides flash-sale logic when stock is out (`Product.php:205-209,332-335`).

### 3.2 `products.product_attribute` JSON (CONFIRMED `ProductController.php:173-200`)

```json
[
  {"attribute_id": 3, "values": ["7|8", "9"], "visible_attribute_3": "on", "for_variation_3": "on"},
  …
]
```
`values` are option ids (strings, possibly `|`-joined); `product-detail` explodes on `|` and resolves each id to `product_attribute_options.terms` (`ApiController.php:4675-4686`). `products.attribute_id` = CSV of the same attribute ids.

### 3.3 Variant naming / `variant-list` request parsing (CONFIRMED `ApiController.php:7322-7395`)

`variant` may be an array, a string like `{"Color":"Red","Size":"XL"}` or `Red,XL`; pairs with `:` are parsed into `key=>value`, then `implode('-', values)` → `Red-XL` and matched against `product_variants.variant`.

### 3.4 Pricing / currency

- Regular: `products.price`; sale: `products.sale_price`; variant sale: `product_variants.price`; variant regular: `product_variants.variation_price`.
- Flash sale: see §2.9. Addon rules (ProductPricing, WholesaleProduct, SizeGuideline) are applied in cart endpoints only.
- Tax: `Product::ProductPrice()` adds exclusive tax (unless `price_type=inclusive && shop_price=including`) with optional rounding (`Product.php:407-433`).
- Currency: `POST {slug}/currency` returns settings `CURRENCY` (symbol, default `$`) and `CURRENCY_NAME` (default `USD`) (`ApiController.php:4451-4463`); storefront formatting uses settings `defult_currancy_symbol`, `defult_currancy`, `currency_format`, `decimal_separator`, `thousand_separator`, `site_currency_symbol_position`, `currency_space`, `site_currency_symbol_name` (`helper.php:1135-1185`). Catalog endpoints return **unformatted** numbers (floats) or `SetNumber` strings; no currency conversion is applied in the catalog methods read (UNKNOWN whether `StoreCurrencyConversionService` is wired elsewhere).

### 3.5 `product_json` (order snapshot) — entry keys (CONFIRMED `ApiController.php:657-706`)

```php
['cart_id','cart_created','product_id','image','name','orignal_price','total_orignal_price',
 'per_product_discount_price','discount_price','final_price','qty','variant_id','variant_name',
 'return' => 0,'shipping_price', /* ProductPricing addon only: */ 'sale_price','apply_conditions','qty_json']
```
Prices are `SetNumber` strings; `image` is the relative `cover_image_path` (or `digital_product_images.image_path` for digital). Stored as `orders.product_json = json_encode(product_list)` (`:3218`, `:7130`).

### 3.6 Theme JSON (`them_json`) — shape returned by `landingpage` / `product_banner`

- Customised: `app_settings.theme_json_api` (`2022_06_29_092348:20`; `AppSetting.php:14-19`) built as `$new_array[section_slug][field_slug] = value` (`AppSettingController.php:224,240,247,464,482`).
- Default: derived at request time from `themes/{store.theme_id}/theme_json/homepage.json` as `{section_slug: {field_slug: field_default_text}}` (`ApiController.php:4908-4916`). Themes present: `greentic`, `stylique`, `techzonix`; greentic homepage sections: `homepage-banner, homepage-products, homepage-discount, homepage-testimonial, homepage-category, homepage-newsletter` (6 sections in each theme). Image values are repo-relative paths (e.g. `themes/greentic/assets/images/common-banner.png`).

---

## 4. Endpoint table (request fields → response `data` shape)

All: `POST /api/{slug}/<path>`, middleware `custom.auth` + `APILog`, success envelope §1. "cart" = `count` key with the customer's cart row count. Line refs are `app/Http/Controllers/Api/ApiController.php` unless stated. Per-endpoint authorization, scoping and data-exposure notes are not recorded in this public file for any row (D-023); an empty Notes cell implies nothing.

| # | Path (`routes/api.php`) | Method (lines) | Request fields | `data` on success | Notes | Status |
|---|---|---|---|---|---|---|
| 1 | `/` (`:53`) | `base_url` 4443-4449 | — | `{"base_url": url('/api/'.slug), "image_url": <APP_URL + '/'>, "payment_url": url('/')}` (`image_url` = part of `get_file('themes')` before `themes`) | | CONFIRMED |
| 2 | `currency` (`:408`) | `currency` 4451-4463 | — | `{"currency": "$", "currency_name": "USD"}` from settings `CURRENCY`/`CURRENCY_NAME` | | CONFIRMED |
| 3 | `landingpage` (`:56`) | `landingpage` 4881-4923 | `limit` (opt, default 10) | `{"them_json": {section_slug:{field_slug:value}}, "loyality_section": "on"\|"off", "reviews": [Testimonial rows + UserData{id,profile_image,name} + ProductData{id,name,cover_image_path}]}` + cart | `them_json` from `app_settings(page_name='main')`.`theme_json_api` else theme default; error `Theme not found.` if neither | CONFIRMED |
| 4 | `product_banner` (`:57`) | `product_banner` 4925-4961 | — | `{"them_json": {...}}`; default from `theme_json/product-banner.json`: `{"products-header-banner": {"products-header-banner-title-text": "Eiusmod ut iusto ani", "products-header-banner": "themes/stylique/assets/images/common-banner.png"}}` | per-theme `product-banner.json` does not exist in any theme dir → root default used unless customised | CONFIRMED |
| 5 | `category` (`:58`) | `category` 4963-4979 | — | `[ Category row + "product_count" + appends ]` (array, all levels) | no parent filter | CONFIRMED |
| 6 | `category-list` (`:59`) | `main_category` 4465-4490 | — | `[ Category rows ]` ordered `id desc`; top-level `max_price` = max(`products.price` where `product_type IS NULL`, `product_variants.price`) | message says "Tag list…" | CONFIRMED |
| 7 | `search`, `search-guest` (`:60-61`) | `search` 4492-4541 | `type` = `product_search` (needs `name`) or `product_filter` (`name`, `tag` CSV category ids, `rating` int, `min_price`+`max_price`) | paginator(10) of full `Product` rows (+appends) | unknown `type` → error `Product not found.` (`$Data` unset) | CONFIRMED |
| 8 | `categorys-product[-guest]` (`:63-64`) | `categorys_product[_guest]` 4543-4595 | `category_id` (opt) | paginator(10) of `Product` with explicit `select` (omits `brand_id`, `label_id`, `product_type`, `minimum/maximum_quantity`, timestamps) + appends; auth variant adds cart | | CONFIRMED |
| 9 | `product-detail` (`:65`) | `product_detail` 4597-4716 | `id` | see §5.1 | | CONFIRMED |
| 10 | `product-detail-guest` (`:66`) | `product_detail_guest` 4718-4802 | `id` | same as §5.1 minus cart; `variant` always `[]` and `product_varint` always `[]` (reads non-existent `variant_attribute`), `user_image` fixed placeholder | | CONFIRMED/INFERRED |
| 11 | `product-rating` (`:67`) | `product_rating` 4804-4861 | `id`, `user_id`, `rating_no`, `title`, `description` (all required) | `{"message":"Rating Add successfully."}` | one review per (`user_id`,`product_id`,store); recomputes `average_rating` | CONFIRMED |
| 12 | `random_review` (`:68`) | `random_review` 4863-4879 | `limit` (opt 10) | `[ Testimonial rows ]` raw | not random (`Testimonial::limit()`) | CONFIRMED |
| 13 | `add-review` (`:128`) | `add_review` 6696-6732 | `category_id`, `product_id`, `rating_no`, `title`, `description`, `status` (all required) | `{"message":"Review added successfully."}` | `average_rating` not recomputed | CONFIRMED |
| 14 | `wishlist` (`:74`) | `wishlist` 1707-1801 | `customer_id`, `product_id`, `wishlist_type` in `add\|remove`, `variant_id` (opt) | add: `{"message":"<name> added successfully.","count":<wishlist_count>}` + cart; duplicate → error `Product already added in Wishlist.`; remove: `{"message":"<name> removed successfully to wishlist.","count":n}` | unknown customer → 401 | CONFIRMED |
| 15 | `wishlist-list` (`:75`) | `wishlist_list` 1803-1837 | `customer_id` | paginator(10) of `Wishlist` rows + appends (`product_name, product_image, variant_name, original_price, final_price, demo_field`) + `product_data` (full Product) + cart | | CONFIRMED |
| 16 | `bestseller[-guest]` (`:76-77`) | `bestseller[_guest]` 5472-5522 | `category_id` (opt) | paginator(**6**) of `Product` (+appends) + cart | `product_type IS NULL`; **no sales ordering** (default order) | CONFIRMED |
| 17 | `tranding-category` (`:78`) | `tranding_category` 5524-5538 | — | `[ up to 4 Category rows where trending=1 ]` | | CONFIRMED |
| 18 | `tranding-category-product[-guest]` (`:79-80`) | 5540-5580 | `main_category_id` (opt) | paginator(10) of `Product` where `trending=1`, `product_type IS NULL` | | CONFIRMED |
| 19 | `home-category` (`:81`) | `home_category` 5582-5610 | — | paginator(**6**) of Category rows + aliases `category_id`, `image` (= image_path), `name` sanitised by SQL `REGEXP_REPLACE(name,'[^[:print:]]','')` + `children:[{id,name,image_path,icon_path,parent_id + appends}]` + cart | needs MySQL 8+/MariaDB 10.0.5+ for `REGEXP_REPLACE` (UNKNOWN DB version); no `parent_id=0` filter; **REGEXP strips non-ASCII-printable → may blank Arabic names on MySQL** (INFERRED, collation-dependent) | CONFIRMED/INFERRED |
| 20 | `sub-category` (`:82`) | `sub_category` 5612-5671 | `category_id` | if category exists: `{"product": [], "subcategory": [prepend rows…, Category rows]}`; else `{"product": paginator(10) of Product where category_id (product_type null), "subcategory": []}` | auth variant filters `parent_id = $maincategory->category_id` (nonexistent attr) → **returns only the synthetic rows** (INFERRED) | CONFIRMED/INFERRED |
| 21 | `sub-category-guest` (`:83`) | `sub_category_guest` 5673-5733 | `category_id` | same shape, children resolved by `parent_id = request.category_id`; prepend rows have empty `icon_path` | works | CONFIRMED |
| 22 | `featured-products[-guest]` (`:84-85`) | `featured_products` 860-885 | — | `[ first 3 Category rows of the store ]` (**categories, not products**) | misnamed | CONFIRMED |
| 23 | `check-variant-stock` (`:86`) | `check_variant_stock` 5735-5770 | `product_id`, `variant_sku` | `{"id":n,"variant":"Red-XL","stock":n,"original_price":"…","discount_price":"0.00","final_price":"…"}` | lookup by `sku`; not found → error with default message `fail` | CONFIRMED |
| 24 | `variant-list` (`:131`) | `variant_list` 7293-7441 | `product_id`, `variant`, `quantity`, `customer_id` | see §5.3 | non-variant product → always error `Variant not found.`; unknown customer → 401 | CONFIRMED |
| 25 | `recent-product[-guest]` (`:117-118`) | `recent_product` 6539-6554 | — | paginator(10) of newest `Product` (`id desc`, `product_type IS NULL`) | `limit(10)->paginate(10)` | CONFIRMED |
| 26 | `releted-product[-guest]` (`:119-120`) | `releted_product` 6556-6590 | `product_id` (required) | paginator(10) of same-category `Product` excl. self, `product_type IS NULL` | | CONFIRMED |
| 27 | `random-product` (`:122`) | `random_product` — **method does not exist** | — | — | INFERRED 500 (`BadMethodCallException`/"Method does not exist") | CONFIRMED missing |
| 28 | `discount-products` (`:127`) | `discountProducts` 6666-6694 | — | intended: paginator(10) of Product + `ProductData{id,name,image_path}` + cart | **BROKEN**: `with('CategoryctData:id,name')` → relation undefined on Product (INFERRED 500); `whereIn('id', <flash_sales.id>)` uses the wrong id set | CONFIRMED |

Routes present in the contract manifest for the same set: `tests/Support/ApiContract/manifests/server-api-routes.json:137-214` (CONFIRMED; the manifest only checks path existence, not shapes — `tests/Support/ApiContract/bin/check-contract.php:4-9`).

---

## 5. Response shapes quoted from code

### 5.1 `product-detail` `data` (CONFIRMED `ApiController.php:4610-4708`)

Only the response shape is kept; the query expressions behind it are omitted.

```php
$data['product_info']     = <Product row>;   // all columns + in_cart,in_whishlist,final_price,category_name
$data['product_image']    = <ProductImage rows>; // [] if none; rows carry image_path_full_url
$data['product_Review']   = [ [ 'product_image' => cover_image_path|'assets/img/image_placholder.png',
                               'title' => …, 'sub_title' => 'Very Good'|'Good'|'Average'|'Bad'|'Very bad'|'poor',
                               'rating' => rating_no, 'review' => description,
                               'user_image' => UserData.profile_image|'public/assets/img/user_profile.webp',
                               'user_name' => …, /* further fields omitted */ ], … ];        // key is the collection index
$data['variant']          = [ [ 'variant_name' => <attribute name>,
                               'variant_list_data' => [ ['id' => <option id>, 'name' => <option terms>], … ] ], … ]; // only when variant_product == 1
$data['releted_products'] = <Product rows>;   // up to 20, newest first, product_type NULL, excluding the product itself
$data['product_instruction'] = [];   // Product::instruction_array() always returns [] (Product.php:574)
```
Edge: when `variant_product == 1` but `product_attribute` is empty, `$option` is undefined → `data.variant` is `null` with an "undefined variable" warning (INFERRED: Laravel converts warnings to `ErrorException` → 500). `product_info.variant` option ids are ints.

### 5.2 `sub-category` synthetic rows (CONFIRMED `:5628-5652`, guest `:5689-5713`)

```php
["id" => 'trending', "name" => "Trending Products", "image_url" => "", "image_path" => "",
 "icon_path" => "storage/upload/trending.png", "status" => 1, "category_id" => <request.category_id>,
 "created_at" => "", "updated_at" => "", "icon_img_path" => "storage/upload/trending.png"]   // only if parent.trending == 1
["id" => 0, "name" => "All Products", … "icon_path" => "storage/upload/all_product.png", … ]
```
Note the mixed `id` types (`'trending'` string / `0` int / real ints) in one list.

### 5.3 `variant-list` `data` (CONFIRMED `:7405-7430`)

```php
// variant found & stock OK
$return = ['price' => SetNumber(original_price*qty), 'sale_price' => SetNumber(final_price*qty),
           'currency_name' => …, 'currency' => …, 'product_stock' => <int>,
           'stock_order_status' => ProductStock->stock_status ?: '-',          // note: stock_STATUS, not order status
           'description' => ProductStock->description ?: $product->descripion]; // typo → null
// insufficient stock & not_allow
$return = ['status' => 'error', 'variant_id' => <id>, 'message' => 'Product has been reached max quantity.'];
```
Where `original_price`/`final_price` come from the Product accessors with `variantName` set (`:7384`), i.e. `variation_price` / flash-sale-adjusted `price` of the matched variant (via `Product.php:479-569`).

### 5.4 `check-variant-stock` `data` (CONFIRMED `:5756-5763`) — see table row 23.

### 5.5 `landingpage` `data` (CONFIRMED `:4902-4916`)

```php
['them_json' => <array>, 'loyality_section' => 'on'|'off', 'reviews' => <Testimonial collection>]
```

### 5.6 `wishlist` add/remove `data` (CONFIRMED `:1757-1795`)

```php
['message' => '<product name> added successfully.', 'count' => <wishlist rows for customer in store>]
```

### 5.7 Product row as serialised by list endpoints (INFERRED composition from §2.1 + `Product.php:61`)

```json
{"id":1,"name":"…","slug":"…","tag_id":"1,2","category_id":3,"brand_id":null,"label_id":null,"tax_id":"1",
 "tax_status":"taxable","shipping_id":null,"preview_type":null,"preview_video":null,"preview_content":null,
 "trending":0,"status":1,"video_url":null,"track_stock":1,"stock_order_status":"not_allow","price":100,
 "sale_price":80,"product_type":null,"product_stock":10,"minimum_quantity":1,"maximum_quantity":1,
 "low_stock_threshold":0,"downloadable_product":null,"product_weight":null,"cover_image_path":"uploads/5/42_1700000000_x.png",
 "cover_image_url":"https://host/uploads/5/42_1700000000_x.png","stock_status":"in_stock","variant_product":0,
 "attribute_id":"0","product_attribute":"[]","custom_field_status":0,"custom_field":null,"description":"<p>…</p>",
 "detail":null,"specification":null,"average_rating":4,"store_id":5,"created_by":2,"is_active":null,
 "created_at":"…","updated_at":"…",
 "in_cart":false,"in_whishlist":false,"final_price":"100.00","category_name":"Skin care"}
```
(`categorys-product` omits `brand_id, label_id, product_type, minimum_quantity, maximum_quantity, created_by, is_active, created_at, updated_at` because of its explicit `select` at `:4556`.)

---

## 6. Payload observations specific to catalog

- Security observations for this surface are not recorded in this public file: details withheld from the public repository (D-023).
- `description`/`detail`/`specification` and `custom_field` are returned in list endpoints (payload weight). CONFIRMED.

---

## 7. Open questions / UNKNOWN

1. Which DB engine/version is deployed (`REGEXP_REPLACE` in `home-category`, `:5590`) and whether its `[[:print:]]` class strips Arabic — UNKNOWN; cannot run SQL here.
2. Whether `app_settings.theme_json_api` is populated for the target store (determines `landingpage.them_json` shape: customised vs theme default) — UNKNOWN (data).
3. Whether CartQuantityControl / DigitalProduct / PreOrder / WholesaleProduct migrations have actually run on the production DB (affects presence of `minimum_quantity` columns and `product_type='digital'` rows) — UNKNOWN (data); `module_is_active()` gating is plan-based (`helper.php:1277-1300`).
4. Whether any Store Syria consumer relies on `final_price` being the sale price — the traced logic says it is the regular price for customer tokens (finding 5); needs a runtime check against a real token before the Flutter mapping is finalised.
5. Admin-app routes `GET /api/admin/productlist`, `variantlist`, `viewproduct`, `categorylist` (`routes/api.php:181-183,253`) were **not** read (merchant API, different app); shapes UNKNOWN here.
6. Currency conversion (`app/Services/StoreCurrencyConversionService.php`, `/api/admin/get-currency-rates`) is not applied in the catalog methods read; whether the storefront/mobile expects converted prices is UNKNOWN.
7. No tests cover catalog response shapes (only route-existence manifest + `RouteShadowingTest`) — gaps are CONFIRMED by grep of `tests/`.
