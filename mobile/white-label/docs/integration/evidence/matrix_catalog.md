# Catalog domain - API contract matrix (Flutter customer app vs Store Syria)

- Written: 2026-10-21 by the `catalog` matrix agent. Read-only analysis; nothing was executed, no backend was called, `.env` was not opened, no secret value appears here.
- Flutter repo A: `/home/user/app-unlock` @ `9b4206c0d2fded6249a7e23be4da537e27e04d8e` (paths below are relative to `lib/` unless stated).
- Store Syria repo B (SS): `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (paths relative to repo root). Read-only; vendor/ is not installed, so framework behaviour (paginator JSON, 405 on wrong verb, exception to HTTP mapping) is INFERRED.
- Inputs: reader reports `api_surface_auth.md`, `tenancy_store_identity.md`, `catalog.md`, `commerce.md`, `customers_auth.md`, `engagement.md`, `platform_theme_settings.md`, `existing_docs_digest.md` (same folder), then re-verified against `routes/api.php`, `app/Http/Controllers/Api/ApiController.php`, `app/Http/Controllers/HomeController.php`, `routes/customer.php`, the models and migrations named below. Where a reader claim could not be re-verified it is marked.
- Evidence tags: **[C]** CONFIRMED = read in code at the commits above (path:line), **[I]** INFERRED = deduced from code or framework semantics, **[U]** UNKNOWN = not decidable from the repositories.
- Status vocabulary: `EXISTS_COMPATIBLE` | `EXISTS_DIFFERENT_SHAPE` (same purpose, data obtainable, representation differs) | `EXISTS_DIFFERENT_SEMANTICS` (endpoint exists but means something else) | `PARTIAL` (part of the capability exists, key elements missing or the route is broken) | `MISSING` | `WEB_ONLY` (storefront web route only, no JSON API) | `UNKNOWN`.
- No Flutter change is proposed anywhere in this file. The `required Store Syria development` entries are backend-side only and are candidates for `docs/integration/BACKEND-GAP-REGISTER.md`. Request-field lists give the contract an adapter needs; fields that belong to withheld items are not listed (D-023).

## 1. Scope: constants included

Selection rule: every `AppConstants` constant in `utill/app_constants.dart` whose path starts with `/api/v1/categories`, `/api/v1/brands`, `/api/v1/products/`, `/api/v1/flash-deals`, `/api/v1/deals/`, `/api/v1/dealsoftheday`, `/api/v1/attributes`, `/api/v1/banners` - **40 constants**, one matrix row each. Of the ~160 lines of the file that mention `/api/v1`, these are the 40 constants that match; their callers were located with `grep AppConstants.<name>` over `lib/`.

- **A. Categories and brands** (8): `categoriesUri`, `categoryPageHeaderUri`, `brandUri`, `brandProductUri`, `categoryProductUri`, `sellerWiseCategoryList`, `sellerWiseBrandList`, `findWhatYouNeed`
- **B. Product lists, search** (17): `latestProductUri`, `newArrivalProductUri`, `topProductUri`, `bestSellingProductUri`, `discountedProductUri`, `featuredProductUri`, `homeCategoryProductUri`, `justForYou`, `mostSearching`, `mostDemandedProduct`, `clearanceAllProductUri`, `shopAgainFromRecentStore`, `relatedProductUri`, `searchUri`, `getSuggestionProductName`, `getDigitalAuthorList`, `getDigitalPublishingHouse`
- **C. Product detail** (4): `productDetailsUri`, `counterUri`, `socialLinkUri`, `shippingUri`
- **D. Reviews** (5): `productReviewUri`, `submitReviewUri`, `getOrderWiseReview`, `updateOrderWiseReview`, `deleteOrderWiseReviewImage`
- **E. Deals** (4): `flashDealUri`, `flashDealProductUri`, `featuredDealUri`, `dealOfTheDay`
- **F. Banners, attributes** (2): `getBannerList`, `attributeUri`

Judgement calls (path prefix not in the brief but the same domain): none were added. Judged **out of this domain** and left to their own matrices:

- `/api/v1/seller/...` product lists (`sellerProductUri`, `sellerWiseBestSellingProduct` = `seller-best-selling-products|seller-featured-product|seller-recommended-products`, `clearanceShopProductUri`, `clearanceShopSearchProductUri`; callers `features/product/domain/repositories/seller_product_repository.dart:29-65`, `features/shop/domain/repositories/shop_repository.dart:72-91`): the seller/shop domain. SS has no seller entity other than the Store itself, so they reduce to the same store-wide endpoints analysed here.
- `/api/v1/customer/wish-list/*`, `/api/v1/customer/compare/*`, `/api/v1/cart/product-restock-request`, `/api/v1/customer/restock-requests/*` (engagement/commerce); `/api/v1/theme/home|version|sections` (platform theme - a possible carrier for banners, see getBannerList); `/api/v1/customer/order/deliveryman-review*` (orders).
- `shippingUri` (`/api/v1/products/shipping-methods`) IS included because of its prefix, but it has no caller in `lib/`.

## 2. Result

| Status | Rows |
|---|---|
| `EXISTS_COMPATIBLE` | 0 |
| `EXISTS_DIFFERENT_SHAPE` | 6 |
| `EXISTS_DIFFERENT_SEMANTICS` | 4 |
| `PARTIAL` | 9 |
| `MISSING` | 17 |
| `WEB_ONLY` | 3 |
| `UNKNOWN` | 1 |
| **Total** | **40** |

Headline conclusions (all CONFIRMED unless tagged):

1. **No catalog constant is `EXISTS_COMPATIBLE`.** The best case (6 rows) is a Store Syria endpoint with the same purpose but a different transport, envelope, pagination, field set and image contract; 17 rows have no Store Syria endpoint at all and 3 exist only as server-rendered web views.
2. **Guest browsing is impossible against SS.** Every catalog route, including every `*-guest` twin, carries `custom.auth` and answers 401 without a Sanctum bearer (`routes/api.php:56-131`; `app/Http/Middleware/CustomAuth.php:56-58`). The Flutter app, signed out, sends `Authorization: Bearer null` and `guest_id=1` (`data/datasource/remote/dio/dio_client.dart` `_headers`). A customer token can be minted only by `POST {slug}/register` or the forgot-password OTP flow; `{slug}/login` is not routed (`routes/api.php:46-54`; `customers_auth.md`/`api_surface_auth.md` §0.1). This blocks every row with a route, independently of the shape differences.
3. **Every success body is wrapped, every business error is HTTP 200.** `{status,message,data,max_price}` (`app/Traits/ApiResponser.php:26-67`); Flutter parses the bare body and treats `statusCode == 200` as success, so an SS error would be parsed as data.
4. **Product lists cannot be parsed by the existing models as-is**: `ProductModel.fromJson` does `int.parse(json['limit'].toString())` and `offset` (`features/product/domain/models/product_model.dart:33-34`) and SS paginators carry neither key; `ProductDetailsModel.fromJson` calls `.toDouble()` / `.cast<int>()` on fields SS never sends (`features/product_details/domain/models/product_details_model.dart:452,490-515`).
5. **Several SS routes are advertised but broken or misleading**: `discount-products` (wrong id set; a further implementation item is withheld, D-023 - `ApiController.php:6666-6694`), `random-product` (controller method does not exist - `routes/api.php:122`), `featured-products` (returns 3 categories, `ApiController.php:860-885`), `bestseller` (no sales ordering, `:5472-5499`), `sub-category` auth variant (never matches children, `:5612-5671`), `product-detail` (returns success for an unknown id, `:4697-4709`).
6. **Whole concepts are absent from SS**: brands API, banners entity, flash-deal/featured-deal/deal-of-the-day endpoints, clearance sale, most-demanded, most-searching, just-for-you, top-rated list, attributes dictionary API, authors/publishers, product counters, order-bound reviews and review attachments.
7. **Catalog list contents** (authorization): details withheld from the public repository (D-023).
8. **Further catalog-path items** are tracked outside the public repository: details withheld from the public repository (D-023).

## 3. Cross-cutting contract differences (apply to the rows; evidence once, here)

### 3.1 Transport, verb, store identity

- Flutter: `GET` (a few `POST`) to `AppConstants.baseUrl + /api/v1/<resource>`; JSON headers `Content-Type: application/json; charset=UTF-8`, `Accept`, `X-Platform`, `X-App-Version`, `X-Client-Id`, `lang` (`dio_client.dart` `_headers`, `_language`) [C].
- SS: `POST /api/{slug}/<action>` for **every** catalog route, even pure reads; no `/v1`; no `lang` handling (nothing in the API path calls `App::setLocale`, `api_surface_auth.md` §0.6) [C]. A wrong verb is a 405 from Laravel [I].
- Store identity is the **slug in the path**: `getStore($slug)` = `Store::where('slug', ...)->first()` (`app/Helper/helper.php:2406-2409`); `stores.slug` is renameable (`database/migrations/2023_12_14_090259_create_stores_table.php:19`; `tenancy_store_identity.md` §0.3) [C] (store-identity integrity findings: details withheld from the public repository (D-023)). The immutable key is `stores.id`, which no customer route accepts (`grep store_id routes/api.php` = 0 hits) [C].

### 3.2 Authentication

- `custom.auth` = Sanctum personal-access-token check (`CustomAuth.php:60-88`) [C]. No bearer -> 401 `{status:0,message:'Unauthenticated.',data:{message:'Unauthenticated.'}}` (`:51-58,98-105`) [C].
- Flutter signed-out state sends `Bearer null` (the header is built as `'Bearer $token'` with `token` possibly null, `dio_client.dart` `_headers`) and the legacy API accepted `guest_id=1` [C]. `ApiChecker.checkApi` clears local session data on the 401 text (`helper/api_checker.dart:20-22`) [C].
- Further authentication-related items: details withheld from the public repository (D-023).

### 3.3 Envelope and error semantics

- SS success: `{"status":1,"message":"...","data":<payload>,"max_price":0}` with an optional leading `count` (cart badge) - `max_price` is always emitted because `isset($max_price)` is always true (`ApiResponser.php:26-44`) [C]; real `max_price` only from `category-list` (`ApiController.php:4465-4490`) [C].
- SS error: `{"status":0,"message":...,"data":{"message":...}}` with HTTP **200** by default; 401 only for authentication (`ApiResponser.php:54-67`) [C]. Empty *arrays* are reported as errors in `category`/`category-list` (`!empty([])`), while empty *paginators* are successes (objects are never empty) [C].
- Flutter reads the bare body: lists as `data.forEach(...)` (e.g. `category_controller.dart:157,181`, `product_controller.dart:288`), objects through `fromJson(response.data)`; success = `statusCode == 200` [C]. Wrapped data would put `status/message/data/max_price` keys where the models expect fields.

### 3.4 Pagination

- Flutter: `limit` + `offset`, where `offset` is a **1-based page number** (`product_repository.dart:90,93,160,174`; `flash_deal_repository.dart:25-27` comments 'offset is the page number'); responses `{total_size, limit, offset, <items>}` [C].
- SS: `paginate(N)` with N hard-coded per route (10 default; 6 for `bestseller` and `home-category`), page from `page`; `limit`, `offset`, `guest_id` are ignored; `data` is the paginator object (`ApiController.php:4502,4562,5486,5594`) [C]; serialisation shape INFERRED from Laravel [I]. With `offset` ignored a Flutter infinite list would re-request page 1 [I].

### 3.5 Product and image model

SS list/detail endpoints serialise the raw `Product` Eloquent row plus `in_cart`, `in_whishlist`, `final_price`, `category_name` (`app/Models/Product.php:61`) [C]. Observed gaps against what `Product.fromJson` / `ProductDetailsModel.fromJson` read (observations, not a mapping proposal):

| Flutter field (model) | Nearest SS source | Gap |
|---|---|---|
| `unit_price`, `discount`, `discount_type`, `tax*` | `price`, `sale_price`, `final_price` (string), `tax_id`, `tax_status` | no discount amount/type; `final_price` is the REGULAR price for customer tokens [I]; prices numeric (raw) vs `"12.00"` strings (`SetNumber`, `helper.php:129-138`) |
| `thumbnail` / `thumbnail_full_url{key,path,status}` | `cover_image_path` (relative), `cover_image_url` (host fixed at upload time, `ProductController.php:240-241`) | no URL object; `status` key absent -> Flutter blanks the path (`image_full_url.dart:10-16`) |
| `images_full_url[]` | `product_image[]` rows with `image_path_full_url` (detail only) | not in list endpoints |
| `category_ids[{id,position}]` | single `category_id` | multi-level category membership absent |
| `current_stock` | `product_stock`, `track_stock`, `stock_status`, `stock_order_status`, variant `stock` | semantics differ (variant stock authoritative only when `manage_stock`; `ProductController.php:790-800`) |
| `variation[{type,price,sku,qty}]`, `choice_options[{name,title,options}]`, `colors_formatted` | `product_variants` rows (not returned), `product_attribute` JSON -> `variant[{variant_name,variant_list_data}]` on detail only | no price/stock matrix in any catalog response; priced via `variant-list` per selection |
| `rating[]`, `reviews_count`, `reviews_avg_rating` | `average_rating` (integer-rounded) | no count, no distribution |
| `details` | `description`/`detail`/`specification` (raw HTML) | three fields |
| `brand{name}` | `brand_id` only | brand not eager-loaded anywhere |
| `product_type` physical/digital | `product_type` NULL/`digital`/`auction` | different vocabulary (Flutter compares to `'physical'`, `cart_service.dart:80`, `cart_screen.dart:139`) |
| `added_by`, `user_id`, `seller`, `shipping_cost`, `request_status`, `purchase_price`, `clearance_sale`, `wish_list_count` | none | absent |

### 3.6 Pricing and time

- `final_price` accessor (`Product.php:501-569`) starts from `$this->price`, resolves flash sales through `getCurrentStore()` (`helper.php:386-413`, default `web` guard) and falls back to non-existent `discount_type/discount_amount` columns; a Customer token logs into guard `customers` only (`CustomAuth.php:78-79`), so no store resolves and no flash sale applies: for API consumers `final_price` ~ `price` and `sale_price` is the only sale signal [I] (traced, not executed; catalog.md headline 5).
- Flash-sale windows are evaluated after `date_default_timezone_set('Asia/Kolkata')` (`app/Models/FlashSale.php:52`, `Product.php:197,271,325,511`) [C].
- Currency is a separate call (`POST {slug}/currency`, `ApiController.php:4451-4463`); catalog prices carry no currency [C]. Flutter hard-codes `currency: 'SYP'` in its Meta event (`product_details_controller.dart:70-75`) [C].

### 3.7 Tenancy and list contents of catalog queries

- Authorization: details withheld from the public repository (D-023).
- List contents of catalog endpoints: details withheld from the public repository (D-023).
- Models use `GeneaLabs\LaravelModelCaching\Traits\Cachable` (`Product.php:5,16`, `Category.php:5,14`), so results may be served from the model cache after admin edits [I].

### 3.8 Localisation

- Flutter sends `lang: ar|en` and its caches are keyed per language (`dio_client.dart` `_language`, `data/reposotories/data_sync_repo.dart:_getLangAwareUri`) [C]. SS catalog tables hold a single `name`/`description` per row (no translation columns in the migrations read) and the API never sets the locale [C/I]. Arabic matching in `search` (`LIKE`) and the `REGEXP_REPLACE(name,'[^[:print:]]','')` in `home-category` depend on DB engine/collation [U].

## 4. Matrix (summary)

`Flutter call` shows the effective request after `DataSyncService`/repository string building. `SS endpoint` is under `/api/{slug}/` unless stated.

| # | Flutter constant | Flutter call | Store Syria endpoint | Status | Backend implementation | Reusable service |
|---|---|---|---|---|---|---|
| | **A. Categories and brands** | | | | | |
| 1 | `categoriesUri` | GET /api/v1/categories?guest_id=1 | POST /api/{slug}/category (alt: POST /api/{slug}/category-list) | `EXISTS_DIFFERENT_SHAPE` | Api\ApiController@category (app/Http/Controllers/Api/ApiController.php:4963-4979); alt @main_category (:4465-4490, adds top-level max_price, orders id desc, message 'Tag list get successfully.') | App\Models\Category (children()/parent_category() tree Category.php:111-119, product_details() :43-45, total_product accessor :51-54); get_file() URL builder (helper.php:141-205); web HomeController@showCategory (HomeController.php:1675) shows categories are consumed by the storefront already |
| 2 | `categoryPageHeaderUri` | GET /api/v1/categories/page-header/{categoryId}?guest_id={guestToken\|1} | POST /api/{slug}/sub-category-guest (auth twin POST /api/{slug}/sub-category is broken for children) | `PARTIAL` | ApiController@sub_category_guest (:5673-5733); @sub_category (:5612-5671, auth variant) | App\Models\Category::children() (Category.php:116-119); categories.image_path could serve as a hero image [I] |
| 3 | `brandUri` | GET /api/v1/brands?guest_id=1&limit=24&offset={page} | NONE for the customer API. Web only: GET /{storeSlug}/brand/{list} (HTML). Merchant-only JSON CRUD under /api/admin/addproductbrand\|updateproductbrand\|deleteproductbrand\|product-brand-status\|product-brand-popular | `WEB_ONLY` | No customer API method. Web: HomeController@product_page (HomeController.php:595-640) loads ProductBrand::where(status,1)->where(store_id) into the Blade view. | App\Models\ProductBrand (app/Models/ProductBrand.php); Product::brand() (Product.php:105-108); products.brand_id (2024_03_21_071117:15 [C]); admin API DashboardController@AddProductBrand etc. show the CRUD logic |
| 4 | `brandProductUri` | GET /api/v1/brands/products/{brandId}?guest_id=1&limit=10&offset={page}&search={q} | NONE (JSON). Web only: GET /{storeSlug}/product-filter?product_brand={ids} -> JSON {product_count,status,html} with server-rendered HTML | `WEB_ONLY` | HomeController@product_page_filter (app/Http/Controllers/HomeController.php:642-733); no Api\ApiController method | The query in product_page_filter (store_id, status=1, product_type null, category_id/brand_id whereIn, price between, sort switch trending\|title\|price\|created) is the closest reusable filter logic (HomeController.php:668-713 [C]) |
| 5 | `categoryProductUri` | GET /api/v1/categories/products/{categoryId}?guest_id=1&search={q}&limit=10&offset={page} | POST /api/{slug}/categorys-product (and POST /api/{slug}/categorys-product-guest) | `EXISTS_DIFFERENT_SHAPE` | ApiController@categorys_product (:4543-4569), @categorys_product_guest (:4571-4595) | App\Models\Product query + Product appends (Product.php:61); web HomeController@product_page_filter for the richer filter set (HomeController.php:642-733) |
| 6 | `sellerWiseCategoryList` | GET /api/v1/categories?shop_slug={shopSlug}&guest_id=1 | POST /api/{slug}/category (store-wide; no per-seller dimension) | `EXISTS_DIFFERENT_SEMANTICS` | ApiController@category (:4963-4979) | App\Models\Category::product_details() / total_product to hide empty categories |
| 7 | `sellerWiseBrandList` | GET /api/v1/brands?shop_slug={shopSlug}&guest_id=1 | NONE (see brandUri) | `WEB_ONLY` | None (see brandUri). | App\Models\ProductBrand; Product.brand_id |
| 8 | `findWhatYouNeed` | GET /api/v1/categories/find-what-you-need?guest_id=1 | POST /api/{slug}/tranding-category (closest curated-category list; semantics not equal) | `EXISTS_DIFFERENT_SEMANTICS` | ApiController@tranding_category (:5524-5538) | categories.trending flag (migration 2023_12_25_093024:22 [C]); Category model |
| | **B. Product lists, search** | | | | | |
| 9 | `latestProductUri` | GET /api/v1/products/latest?guest_id=1&limit=10&offset={page} | POST /api/{slug}/recent-product (alias POST /api/{slug}/recent-product-guest; same handler) | `EXISTS_DIFFERENT_SHAPE` | ApiController@recent_product (:6539-6554); written as limit(10)->paginate(10) | App\Models\Product; Product::bestseller_guest-style model helpers (Product.php:135-153) show the pattern used by the web theme |
| 10 | `newArrivalProductUri` | GET /api/v1/products/new-arrival?guest_id=1&limit=10&offset={page} | POST /api/{slug}/recent-product (same endpoint as latest) | `EXISTS_DIFFERENT_SHAPE` | ApiController@recent_product (:6539-6554) | products.created_at (migration 2023_12_26_092822) for an N-day window if desired [C] |
| 11 | `topProductUri` | GET /api/v1/products/top-rated?guest_id=1&limit=10&offset={page} | NONE | `MISSING` | None. products.average_rating exists (double, integer-rounded by Testimonial::AvregeRating, Testimonial.php:39-54 [C]) but no endpoint orders by it. | Product.average_rating column; Testimonial::AvregeRating (store-agnostic recompute, Testimonial.php:39-54) |
| 12 | `bestSellingProductUri` | GET /api/v1/products/best-sellings?guest_id=1&limit=10&offset={page} | POST /api/{slug}/bestseller (and POST /api/{slug}/bestseller-guest) | `EXISTS_DIFFERENT_SEMANTICS` | ApiController@bestseller (:5472-5499), @bestseller_guest (:5501-5522); model helper Product::bestseller_guest (Product.php:135-153) is a separate web/theme helper | orders.product_json snapshots (ApiController.php:3218 [C]) are the only sales record; Product::bestseller_guest (Product.php:135-153) |
| 13 | `discountedProductUri` | GET /api/v1/products/discounted-product?guest_id=1&limit=10&offset={page} | POST /api/{slug}/discount-products (route exists but is broken) | `PARTIAL` | ApiController@discountProducts (:6666-6694) | FlashSale model + FlashSale::saleDiscount (FlashSale.php:49-120); products.sale_price; Product::ProductPrice (Product.php:305-435) |
| 14 | `featuredProductUri` | GET /api/v1/products/featured?guest_id=1&limit=10&offset={page} | POST /api/{slug}/featured-products (and -guest). Closest product list: POST /api/{slug}/tranding-category-product | `EXISTS_DIFFERENT_SEMANTICS` | ApiController@featured_products (:860-885, shared by both routes); @tranding_category_product (:5540-5580) | products.trending (migration 2023_12_26_092822) ; Product model |
| 15 | `homeCategoryProductUri` | GET /api/v1/products/home-categories?guest_id=1 | POST /api/{slug}/home-category | `PARTIAL` | ApiController@home_category (:5582-5610) | Category::children() + Product query per category (categorys_product logic) ; web theme sections homepage-category/homepage-products (themes/*/theme_json/homepage.json [C]) |
| 16 | `justForYou` | GET /api/v1/products/just-for-you?guest_id=1&limit={n}&offset={page} | NONE | `MISSING` | None. packages/workdo/RecentlyViewedProducts has web-only routes and a dead api.php stub (src/routes/web.php:17-25; src/routes/api.php:16 -> auth:api, guard undefined [C]). | RecentlyViewedProducts addon tables/model (web), orders.product_json history; recent-product for a non-personalised fallback |
| 17 | `mostSearching` | GET /api/v1/products/most-searching?guest_id=1&limit=10&offset={page} | NONE | `MISSING` | None. | None identified. |
| 18 | `mostDemandedProduct` | GET /api/v1/products/most-demanded-product?guest_id=1 | NONE | `MISSING` | None. | wishlists table (wishlists.product_id), orders.product_json, testimonials for counters |
| 19 | `clearanceAllProductUri` | GET /api/v1/products/clearance-sale?guest_id=1&limit=10&offset={page} | NONE | `MISSING` | None. | products.sale_price + FlashSale windows could express a clearance flag if the business decides so |
| 20 | `shopAgainFromRecentStore` | GET /api/v1/products/shop-again-product | NONE | `MISSING` | None. Order history endpoints belong to the commerce domain (order-list, order-detail). | orders.product_json (ApiController.php:3218,7130 [C]); RecentOrders addon (web only) |
| 21 | `relatedProductUri` | GET /api/v1/products/related-products/{productSlug}?guest_id=1 | POST /api/{slug}/releted-product (alias -guest); also data.releted_products inside POST /api/{slug}/product-detail | `EXISTS_DIFFERENT_SHAPE` | ApiController@releted_product (:6556-6590) | Product query by category_id; Product::ProductData relation |
| 22 | `searchUri` | POST /api/v1/products/filter | POST /api/{slug}/search (alias POST /api/{slug}/search-guest; same handler) | `PARTIAL` | ApiController@search (:4492-4541) | Web HomeController@product_page_filter (category/brand/price/sort/trending, status=1; HomeController.php:642-733) and @search_products (name+url JSON, HomeController.php:925-962) [C] |
| 23 | `getSuggestionProductName` | GET /api/v1/products/suggestion-product?guest_id=1&name={q}&limit=10&offset=1 | POST /api/{slug}/search with type=product_search (no dedicated suggestion endpoint). Web-only light alternative: GET /{storeSlug}/search-product?product={q} | `EXISTS_DIFFERENT_SHAPE` | ApiController@search (:4492-4505); web HomeController@search_products (:925-962) | Product LIKE query; HomeController@search_products |
| 24 | `getDigitalAuthorList` | GET /api/v1/products/digital-author-list?guest_id=1&slug={shopSlug\|null} | NONE | `MISSING` | None. DigitalProduct addon stores product_type='digital' + downloadable_product only (DigitalProductController.php:35,135 [C]). | DigitalProduct addon (digital_product_images table) |
| 25 | `getDigitalPublishingHouse` | GET /api/v1/products/digital-publishing-house-list?guest_id=1&slug={shopSlug\|null} | NONE | `MISSING` | None. | None. |
| | **C. Product detail** | | | | | |
| 26 | `productDetailsUri` | GET /api/v1/products/details/{productSlug}?guest_id=1 | POST /api/{slug}/product-detail (guest twin POST /api/{slug}/product-detail-guest) | `PARTIAL` | ApiController@product_detail (:4597-4716), @product_detail_guest (:4718-4802) | Product::ProductPrice (Product.php:305-435), ProductVariant accessors original_price/final_price (ProductVariant.php:24-101), Utility::ProductAttribute (Utility.php:2617-2622), ProductAttributeOption, ProductImage (ProductImage.php:19-29), Testimonial |
| 27 | `counterUri` | GET /api/v1/products/counter/{productSlug} | NONE | `MISSING` | None. | App\Models\Wishlist (store_id, product_id), orders.product_json |
| 28 | `socialLinkUri` | GET /api/v1/products/social-share-link/{productSlug} | NONE (API). The canonical link is the web product page GET /{storeSlug}/product/{product_slug} | `MISSING` | None. | Route name page.product (routes/customer.php:53 [C]); Store::slug; Product::slug |
| 29 | `shippingUri` | NONE - constant unreferenced in lib/ (GET /api/v1/products/shipping-methods was never called; checked with grep) | UNKNOWN (checkout domain: POST /api/{slug}/delivery-list\|shipping returns ShippingMethod[] of the first zone) | `UNKNOWN` | N/A (see commerce matrix for delivery-list). | N/A. |
| | **D. Reviews** | | | | | |
| 30 | `productReviewUri` | GET /api/v1/products/reviews/{productSlug}?limit=10&offset={page} | NONE standalone. Reviews are embedded in POST /api/{slug}/product-detail -> data.product_Review (also POST /api/{slug}/landingpage -> data.reviews; POST /api/{slug}/random_review) | `PARTIAL` | ApiController@product_detail (:4625-4658); landingpage (:4881-4923); random_review (:4863-4879) | App\Models\Testimonial (+ AvregeRating), the testimonials table (2023_12_26_095726 + 2024_03_19_104643 [C]) |
| 31 | `submitReviewUri` | POST /api/v1/products/reviews/submit (multipart/form-data; Bearer user token) | POST /api/{slug}/product-rating (preferred) ; POST /api/{slug}/add-review (alternative) | `PARTIAL` | ApiController@product_rating (:4804-4861), @add_review (:6696-6732) | Testimonial::AvregeRating (recompute average, Testimonial.php:39-54) |
| 32 | `getOrderWiseReview` | GET /api/v1/products/review/{productId}/{orderId} | NONE | `MISSING` | None. | Testimonial; ReviewReminder addon order_reviews (web) |
| 33 | `updateOrderWiseReview` | POST /api/v1/products/review/update (multipart, _method=put; fields id, order_id, product_id, comment, rating) | NONE | `MISSING` | None for customers (Api\DashboardController@UpdateReview is merchant). | Testimonial model |
| 34 | `deleteOrderWiseReviewImage` | POST /api/v1/products/review/delete-image (JSON {id, name, _method:'delete'}) | NONE | `MISSING` | None. | None. |
| | **E. Deals** | | | | | |
| 35 | `flashDealUri` | GET /api/v1/flash-deals | NONE (customer API). FlashSale model/table exists (admin web); POST /api/{slug}/discount-products is the only flash-sale-related route and it is broken | `MISSING` | None. FlashSale::saleDiscount (FlashSale.php:49-120) applies sales inside pricing code. | App\Models\FlashSale + FlashSale::saleDiscount; Product::ProductPrice (Product.php:305-435) |
| 36 | `flashDealProductUri` | GET /api/v1/flash-deals/products/{dealId}?limit=100&offset=1 | POST /api/{slug}/discount-products (broken; see discountedProductUri) | `PARTIAL` | ApiController@discountProducts (:6666-6694) | FlashSale.sale_product JSON list -> Product::whereIn('id', ...) |
| 37 | `featuredDealUri` | GET /api/v1/deals/featured | NONE | `MISSING` | None. | FlashSale + Product (could be composed) |
| 38 | `dealOfTheDay` | GET /api/v1/dealsoftheday/deal-of-the-day | NONE | `MISSING` | None. | products.trending / FlashSale |
| | **F. Banners, attributes** | | | | | |
| 39 | `getBannerList` | GET /api/v1/banners | POST /api/{slug}/landingpage (data.them_json['homepage-banner'] single hero) ; POST /api/{slug}/product_banner (product-page header banner) | `PARTIAL` | ApiController@landingpage (:4881-4923), @product_banner (:4925-4961) | AppSetting.theme_json_api (AppSetting.php:14-19), AppSettingController builder (:224-247), per-theme homepage.json (3 themes), web theme_customizes |
| 40 | `attributeUri` | GET /api/v1/attributes | NONE (customer API). Dictionary exists as ProductAttribute/ProductAttributeOption tables; merchant web CRUD only (routes/web.php:878-895) | `MISSING` | None. | App\Models\ProductAttribute (+attributeOptions()), Utility::ProductAttribute (Utility.php:2617-2622); ProductCompare addon (web only, api.php stub with auth:sanctum returns $request->user()) |

## 5. Row detail

Fields per row: auth, request, response/envelope, pagination, error semantics, risks, required Store Syria development, evidence.

### A. Categories and brands

#### 1. `categoriesUri` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/categories?guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/category (alt: POST /api/{slug}/category-list)
- **Authentication:** SS `custom.auth` (routes/api.php:58-59 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: GET, no body, query guest_id=1 (features/category/domain/repositories/category_repo.dart:62-64 [C]; a bare GET also exists at :22 but the controller uses the guest_id variant [C]). SS: POST, reads no input (ApiController.php:4963-4979 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter expects a bare list of CategoryModel {id,name,slug,icon,parent_id,position,created_at,updated_at,childes[{...,childes[]}] (sub and sub-sub), icon_full_url/mobile_icon_full_url/banner_full_url {key,path,status}, product_count} (category_model.dart:378-420, category_controller.dart:157 [C]). SS returns [wrapped envelope vs bare body, see 3.3]: data = flat list of every level, each Category row: id,name,slug,image_path,icon_path,parent_id (0 = root),trending,status,store_id,timestamps + appends demo_field,total_product,image_path_full_url,icon_path_full_url (string, or [] when empty) + product_count subquery; image_url hidden (Category.php:28-32,65-79; ApiController.php:4963-4979 [C]). No childes, no position, no icon, no {key,path,status} image object.
- **Pagination:** None on both sides (SS returns the whole store catalogue).
- **Error semantics:** Empty category set -> {status:0,message:'Category not found.'} HTTP 200 because !empty([]) is false (ApiController.php:4974-4978 [C]); unknown slug -> {status:0,'Store not found.'} HTTP 200 (:4966-4968 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** Api\ApiController@category (app/Http/Controllers/Api/ApiController.php:4963-4979); alt @main_category (:4465-4490, adds top-level max_price, orders id desc, message 'Tag list get successfully.')
- **Reusable service:** App\Models\Category (children()/parent_category() tree Category.php:111-119, product_details() :43-45, total_product accessor :51-54); get_file() URL builder (helper.php:141-205); web HomeController@showCategory (HomeController.php:1675) shows categories are consumed by the storefront already
- **Compatibility risks:** Flat list of all levels (list contents: see 3.7); Flutter must otherwise build the tree client-side; no ordering/position column (category-list orders id desc :4472 [C]); per-row appends run COUNT queries (N+1) [I]; image type varies string|array (Category.php:65-79 [C]); products carry a single category_id so Flutter's multi-level category_ids semantics have no data source; [image object mismatch, see 3.5]; [slug-addressed store, see 3.1]
- **Required Store Syria development:** Customer-safe category list: filter status=1 (+ optional parent_id), nested children (>=2 levels) with product counts, an explicit sort/position, [] as a success for an empty store, a documented image object, and a stable GET/versioned path or documented POST contract.
- **Evidence:** Flutter: utill/app_constants.dart:38; features/category/domain/repositories/category_repo.dart:22,62-64; features/category/controllers/category_controller.dart:150-160; features/category/domain/models/category_model.dart:378-420. SS: routes/api.php:58-59; ApiController.php:4465-4490,4963-4979; Category.php:28-32,43-79,111-119; 2023_12_25_093024_create_categories_table.php:15-25; catalog.md §2.3,§4 rows 5-6.

#### 2. `categoryPageHeaderUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/categories/page-header/{categoryId}?guest_id={guestToken|1}
- **Store Syria endpoint:** POST /api/{slug}/sub-category-guest (auth twin POST /api/{slug}/sub-category is broken for children)
- **Authentication:** SS `custom.auth` (routes/api.php:82-83 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: category id in the path (category_repo.dart:78 [C]). SS: body field category_id (ApiController.php:5673-5733 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter expects {banner: BannerModel{photo_full_url,mobile_photo_full_url,title,sub_title,button_text,action,...}, sub_categories:[SubCategory{id,name,icon,sub_category_product_count|products_count}]} (category_controller.dart:80-110 [C]). SS data = {product:[], subcategory:[ synthetic 'Trending Products' (id 'trending', only when parent.trending==1), synthetic 'All Products' (id 0), real child Category rows ]}; when category_id does not exist it instead returns {product: paginator(10) of products, subcategory: []} (ApiController.php:5673-5733 [C]). Mixed id types (string/int) in one list; no banner at all. [wrapped envelope vs bare body, see 3.3]
- **Pagination:** None for subcategory; the unknown-category fallback is paginate(10) products.
- **Error semantics:** Unknown category_id silently turns into a product listing instead of an error (:5718-5726 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@sub_category_guest (:5673-5733); @sub_category (:5612-5671, auth variant)
- **Reusable service:** App\Models\Category::children() (Category.php:116-119); categories.image_path could serve as a hero image [I]
- **Compatibility risks:** Auth variant filters parent_id = $maincategory->category_id, an attribute Category does not have -> WHERE parent_id IS NULL -> returns only the synthetic rows [I] (:5622-5627); synthetic rows have id types that break a typed model; no children counts; no banner column in categories (2023_12_25_093024:15-25 [C]).
- **Required Store Syria development:** Dedicated category-header endpoint: hero banner (reuse image_path or add a banner column), children with counts, no synthetic rows (or flagged), fix the auth variant.
- **Evidence:** Flutter: app_constants.dart:39; category_repo.dart:68-86; category_controller.dart:52-130. SS: routes/api.php:82-83; ApiController.php:5612-5733; catalog.md §5.2.

#### 3. `brandUri` - `WEB_ONLY`

- **Flutter call:** GET /api/v1/brands?guest_id=1&limit=24&offset={page}
- **Store Syria endpoint:** NONE for the customer API. Web only: GET /{storeSlug}/brand/{list} (HTML). Merchant-only JSON CRUD under /api/admin/addproductbrand|updateproductbrand|deleteproductbrand|product-brand-status|product-brand-popular
- **Authentication:** Web storefront route runs only ActiveTheme+themelanguage middleware (routes/customer.php:49,92 [C]) -> anonymous HTML. Admin brand API is custom.auth + merchant semantics (routes/api.php:367-377 [C]); not a customer surface.
- **Request format:** Flutter: GET with limit=24, offset=page (brand_repository.dart:16-19 [C]). Web: {list} path segment = brand slug matched with LIKE (HomeController.php:595-640 [C]).
- **Response / envelope:** Flutter expects {total_size,limit,offset,brands:[{id,name,image,status,brand_products_count,image_full_url,mobile_image_full_url}]} (brand_model.dart:11-18,85-101 [C]). SS has no JSON; ProductBrand columns are id,name,slug,logo (longtext path),status (1),is_popular (0),store_id,created_by (2024_03_21_051038:15-26 [C]) - no product-count column, logo is a stored path not a URL.
- **Pagination:** Flutter limit/offset (offset = page); SS none (web view loads all active brands: HomeController.php:618 [C]).
- **Error semantics:** N/A (no endpoint). Web returns redirect/abort(404) for unknown store (HomeController.php:598-600 [C]).
- **Backend implementation:** No customer API method. Web: HomeController@product_page (HomeController.php:595-640) loads ProductBrand::where(status,1)->where(store_id) into the Blade view.
- **Reusable service:** App\Models\ProductBrand (app/Models/ProductBrand.php); Product::brand() (Product.php:105-108); products.brand_id (2024_03_21_071117:15 [C]); admin API DashboardController@AddProductBrand etc. show the CRUD logic
- **Compatibility risks:** Product rows only carry brand_id; no catalog endpoint eager-loads brand or filters by it (categorys_product even omits brand_id from its select, ApiController.php:4556 [C]); whether stores have brand rows at all is data-dependent [U].
- **Required Store Syria development:** Add a customer brand-list endpoint: store-scoped, status=1, logo full URL, product count, pagination, is_popular ordering.
- **Evidence:** Flutter: app_constants.dart:40; brand_repository.dart:15-27; brand_controller.dart:34-60. SS: routes/customer.php:49,92; HomeController.php:595-640; ProductBrand.php; routes/api.php:367-377; catalog.md §2.4.

#### 4. `brandProductUri` - `WEB_ONLY`

- **Flutter call:** GET /api/v1/brands/products/{brandId}?guest_id=1&limit=10&offset={page}&search={q}
- **Store Syria endpoint:** NONE (JSON). Web only: GET /{storeSlug}/product-filter?product_brand={ids} -> JSON {product_count,status,html} with server-rendered HTML
- **Authentication:** Web route (routes/customer.php:52 [C]) is anonymous; no customer API route exists.
- **Request format:** Flutter: brand id in path + query search/limit/offset (product_repository.dart:88-90 [C]). Web: product_tag, product_brand (CSV ids), min_price, max_price, filter_product, page (HomeController.php:642-733 [C]).
- **Response / envelope:** Flutter ProductModel {total_size,limit,offset,products[]}. Web returns {product_count,status,html} where html is a rendered Blade fragment (HomeController.php:724-731 [C]) - not machine-usable.
- **Pagination:** Flutter limit/offset; web paginate(12) + page (HomeController.php:713 [C]).
- **Error semantics:** Web: unknown store -> {product_count:0,status:false,html:''} (HomeController.php:644-649 [C]).
- **Backend implementation:** HomeController@product_page_filter (app/Http/Controllers/HomeController.php:642-733); no Api\ApiController method
- **Reusable service:** The query in product_page_filter (store_id, status=1, product_type null, category_id/brand_id whereIn, price between, sort switch trending|title|price|created) is the closest reusable filter logic (HomeController.php:668-713 [C])
- **Compatibility risks:** Brand filter exists only inside the HTML route; products carry brand_id but the API never filters on it; no search param in the web filter.
- **Required Store Syria development:** Add {slug}/brand-products (or a brand filter on a product-list endpoint) returning JSON with pagination, search and status=1.
- **Evidence:** Flutter: app_constants.dart:42; product_repository.dart:82-102. SS: routes/customer.php:52; HomeController.php:642-733.

#### 5. `categoryProductUri` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/categories/products/{categoryId}?guest_id=1&search={q}&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/categorys-product (and POST /api/{slug}/categorys-product-guest)
- **Authentication:** SS `custom.auth` (routes/api.php:63-64 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: category id in path, query search, limit, offset (product_repository.dart:92-94 [C]). SS: body category_id (optional; absent = all products); no search, limit or sort (ApiController.php:4543-4595 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductModel {total_size,limit,offset,products[]} ([Flutter limit/offset contract, see 3.4]). SS data = paginator(10) of Product rows from an explicit select() that omits brand_id,label_id,product_type,minimum/maximum_quantity,created_by,is_active,timestamps (:4556) + appends in_cart,in_whishlist,final_price,category_name; envelope 'count' = cart row count on the auth variant only. [wrapped envelope vs bare body, see 3.3]
- **Pagination:** [pagination mismatch, see 3.4]
- **Error semantics:** Always success with an (possibly empty) paginator because !empty(paginator) is true (:4563-4568 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@categorys_product (:4543-4569), @categorys_product_guest (:4571-4595)
- **Reusable service:** App\Models\Product query + Product appends (Product.php:61); web HomeController@product_page_filter for the richer filter set (HomeController.php:642-733)
- **Compatibility risks:** Exact category_id match only: products have a single category_id, no descendant roll-up (:4559-4561 [C]); list contents (see 3.7); [final_price quirk, see 3.6]; [image object mismatch, see 3.5]; search param unsupported so Flutter's in-category search returns the unfiltered page; offset ignored -> infinite scroll would refetch page 1 [C/I].
- **Required Store Syria development:** Add search, limit/page-size, sort, status=1, include descendant categories; a product JSON shape with price/discount/thumbnail objects; GET or documented POST.
- **Evidence:** Flutter: app_constants.dart:43; product_repository.dart:82-102. SS: routes/api.php:63-64; ApiController.php:4543-4595; Product.php:61,501-569; catalog.md §4 row 8.

#### 6. `sellerWiseCategoryList` - `EXISTS_DIFFERENT_SEMANTICS`

- **Flutter call:** GET /api/v1/categories?shop_slug={shopSlug}&guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/category (store-wide; no per-seller dimension)
- **Authentication:** SS `custom.auth` (routes/api.php:58 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query shop_slug (category_repo.dart:31-34 [C]). SS: no seller parameter; the store itself is the tenant (path {slug}) [C].
- **Response / envelope:** Flutter bare list of CategoryModel (category_controller.dart:181 [C]); SS as for categoriesUri: [wrapped envelope vs bare body, see 3.3], flat store-wide list including categories with zero products.
- **Pagination:** None.
- **Error semantics:** [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@category (:4963-4979)
- **Reusable service:** App\Models\Category::product_details() / total_product to hide empty categories
- **Compatibility risks:** Store Syria has one merchant per store (no seller/shop entity other than Store), so 'categories that this shop sells in' = all store categories incl. empty ones; shop_slug has no counterpart (Store.slug is the tenant key, renameable).
- **Required Store Syria development:** If a per-shop view is ever needed: a filter returning only categories with products; otherwise reuse the store-wide list.
- **Evidence:** Flutter: app_constants.dart:185; category_repo.dart:28-40; category_controller.dart:172-190. SS: ApiController.php:4963-4979; app/Models/Store.php (tenant root, no seller model).

#### 7. `sellerWiseBrandList` - `WEB_ONLY`

- **Flutter call:** GET /api/v1/brands?shop_slug={shopSlug}&guest_id=1
- **Store Syria endpoint:** NONE (see brandUri)
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: query shop_slug (brand_repository.dart:22-26 [C]).
- **Response / envelope:** Flutter expects Brand{total_size,limit,offset,brands[]} (brand_controller.dart:68-72 [C]). SS: no JSON; brands only in web views.
- **Pagination:** None in this call.
- **Error semantics:** N/A.
- **Backend implementation:** None (see brandUri).
- **Reusable service:** App\Models\ProductBrand; Product.brand_id
- **Compatibility risks:** Same as brandUri; the seller dimension does not exist in Store Syria (one merchant per store).
- **Required Store Syria development:** Covered by the brand-list endpoint (brandUri); no seller filter needed for a single-store app.
- **Evidence:** Flutter: app_constants.dart:186; brand_repository.dart:22-27. SS: ProductBrand.php; HomeController.php:595-640.

#### 8. `findWhatYouNeed` - `EXISTS_DIFFERENT_SEMANTICS`

- **Flutter call:** GET /api/v1/categories/find-what-you-need?guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/tranding-category (closest curated-category list; semantics not equal)
- **Authentication:** SS `custom.auth` (routes/api.php:78 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: GET, query guest_id (product_repository.dart:141 [C]). SS: no params (ApiController.php:5524-5538 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter FindWhatYouNeedModel{find_what_you_need:[{id,name,slug,icon,icon_full_url,banner_full_url,parent_id,position,home_status,priority,product_count,childes[]}]} (find_what_you_need.dart:5-50, product_controller.dart:434 [C]). SS data = list of up to 4 Category rows where trending=1 (limit(4)), no key wrapper (ApiController.php:5524-5538 [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** None; SS hard limit 4.
- **Error semantics:** An empty Eloquent Collection is still a non-empty PHP object, so zero trending categories returns success with data:[] (ApiController.php:5530-5537 [C/I]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@tranding_category (:5524-5538)
- **Reusable service:** categories.trending flag (migration 2023_12_25_093024:22 [C]); Category model
- **Compatibility risks:** 'trending' is a merchant flag on categories, not a 'find what you need' curation (no priority/home_status columns [C]); wrapper key and child nesting differ; hard limit 4; list contents (see 3.7).
- **Required Store Syria development:** Decide the curation flag (home_status/priority on categories or a settings list); return nested children and product counts under the expected key; status=1 filter.
- **Evidence:** Flutter: app_constants.dart:227; product_repository.dart:138-142; find_what_you_need.dart. SS: routes/api.php:78; ApiController.php:5524-5538; catalog.md §4 row 17.

### B. Product lists, search

#### 9. `latestProductUri` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/products/latest?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/recent-product (alias POST /api/{slug}/recent-product-guest; same handler)
- **Authentication:** SS `custom.auth` (routes/api.php:117-118 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:55-58,118 [C]). SS: no inputs read (ApiController.php:6539-6554 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductModel ([Flutter limit/offset contract, see 3.4]). SS data = paginator(10) of Product rows ordered id desc, product_type IS NULL, store-scoped. [wrapped envelope vs bare body, see 3.3]
- **Pagination:** [pagination mismatch, see 3.4]
- **Error semantics:** Always success (paginator object is never empty) (:6547-6553 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@recent_product (:6539-6554); written as limit(10)->paginate(10)
- **Reusable service:** App\Models\Product; Product::bestseller_guest-style model helpers (Product.php:135-153) show the pattern used by the web theme
- **Compatibility risks:** [final_price quirk, see 3.6]; list contents (see 3.7); [image object mismatch, see 3.5]; offset ignored -> always page 1 [C/I]; [slug-addressed store, see 3.1]
- **Required Store Syria development:** Product list endpoint with page/limit parameters, status=1, a stable product JSON (price, sale price, discount, thumbnail/gallery objects, rating), and GET or a documented POST contract.
- **Evidence:** Flutter: app_constants.dart:70-71; product_repository.dart:49-77,112-123. SS: routes/api.php:117-118; ApiController.php:6539-6554; catalog.md §4 row 25.

#### 10. `newArrivalProductUri` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/products/new-arrival?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/recent-product (same endpoint as latest)
- **Authentication:** SS `custom.auth` (routes/api.php:117-118 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:27,55-56 [C]). SS as latestProductUri.
- **Response / envelope:** As latestProductUri. Legacy distinguishes 'latest' and 'new arrival'; SS has one newest-first list and no time-window definition of 'new'. [wrapped envelope vs bare body, see 3.3]
- **Pagination:** [pagination mismatch, see 3.4]
- **Error semantics:** As latestProductUri. [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@recent_product (:6539-6554)
- **Reusable service:** products.created_at (migration 2023_12_26_092822) for an N-day window if desired [C]
- **Compatibility risks:** Same as latestProductUri; the two Flutter constants would hit the same data.
- **Required Store Syria development:** As latestProductUri; optionally a 'since' window parameter if new-arrival must differ from latest.
- **Evidence:** Flutter: app_constants.dart:72-73; product_repository.dart:25-27,55-56. SS: ApiController.php:6539-6554.

#### 11. `topProductUri` - `MISSING`

- **Flutter call:** GET /api/v1/products/top-rated?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:29-30,63-64 [C]).
- **Response / envelope:** Flutter ProductModel. SS has no top-rated ordering anywhere in the customer API (grep of routes/api.php [C]).
- **Pagination:** [Flutter limit/offset contract, see 3.4]
- **Error semantics:** N/A.
- **Backend implementation:** None. products.average_rating exists (double, integer-rounded by Testimonial::AvregeRating, Testimonial.php:39-54 [C]) but no endpoint orders by it.
- **Reusable service:** Product.average_rating column; Testimonial::AvregeRating (store-agnostic recompute, Testimonial.php:39-54)
- **Compatibility risks:** average_rating is rounded to an integer (number_format(avg,0)) so ties are common; add-review does not recompute it (ApiController.php:6696-6731 [C]); ratings come from the testimonials table (not the ProductReview addon).
- **Required Store Syria development:** New endpoint ordering by average_rating desc (+ rating count), store-scoped, status=1, paginated.
- **Evidence:** Flutter: app_constants.dart:74-75; product_repository.dart:29-30. SS: Testimonial.php:39-54; catalog.md §2.1,§2.7.

#### 12. `bestSellingProductUri` - `EXISTS_DIFFERENT_SEMANTICS`

- **Flutter call:** GET /api/v1/products/best-sellings?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/bestseller (and POST /api/{slug}/bestseller-guest)
- **Authentication:** SS `custom.auth` (routes/api.php:76-77 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:25-26,66-67 [C]). SS: optional body category_id (ApiController.php:5472-5522 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductModel. SS data = paginator(6) of Product rows, product_type IS NULL, store-scoped; envelope count = cart rows (auth variant). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** [SS paginator, see 3.4] (page size 6); [Flutter limit/offset contract, see 3.4]
- **Error semantics:** Always success with an object paginator (:5495-5499 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@bestseller (:5472-5499), @bestseller_guest (:5501-5522); model helper Product::bestseller_guest (Product.php:135-153) is a separate web/theme helper
- **Reusable service:** orders.product_json snapshots (ApiController.php:3218 [C]) are the only sales record; Product::bestseller_guest (Product.php:135-153)
- **Compatibility risks:** No sales ordering at all: the query has no orderBy (default id order), so 'bestseller' is just the oldest 6 products [C]; there is no order-items table or sold counter (database/migrations listing: only orders.product_json [C]); [final_price quirk, see 3.6]; list contents (see 3.7)
- **Required Store Syria development:** Aggregate sold quantity per product (order items or a denormalised counter) and order by it; page size parameter; status=1.
- **Evidence:** Flutter: app_constants.dart:76-77; product_repository.dart:24-26,66-67. SS: routes/api.php:76-77; ApiController.php:5472-5522; Product.php:135-153; catalog.md §4 row 16.

#### 13. `discountedProductUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/products/discounted-product?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/discount-products (route exists but is broken)
- **Authentication:** SS `custom.auth` (routes/api.php:127 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:31-32,69-70 [C]). SS: no inputs (ApiController.php:6666-6694 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductModel with per-product discount fields. SS intends paginator(10) of Product + ProductData{id,name,image_path}; it filters PRODUCT ids by FLASH-SALE ids, so the id set is wrong [C]; a further implementation defect on this route (availability): details withheld from the public repository (D-023).
- **Pagination:** [SS paginator, see 3.4] (intended paginate(10)).
- **Error semantics:** INFERRED: an empty HTTP 200 or an error depending on store data (details withheld from the public repository, D-023). Wrong id set in both cases. [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@discountProducts (:6666-6694)
- **Reusable service:** FlashSale model + FlashSale::saleDiscount (FlashSale.php:49-120); products.sale_price; Product::ProductPrice (Product.php:305-435)
- **Compatibility risks:** 'Discounted' has two sources in SS (products.sale_price > 0 and active flash sales applied by time window in Asia/Kolkata via date_default_timezone_set, Product.php:325, FlashSale.php:52 [C]); the endpoint uses neither source correctly; flash windows are evaluated in IST regardless of store timezone.
- **Required Store Syria development:** Repair discountProducts (product ids from FlashSale.sale_product JSON) and/or add a sale_price>0 branch; return discount amount/type.
- **Evidence:** Flutter: app_constants.dart:78-79; product_repository.dart:31-32. SS: routes/api.php:127; ApiController.php:6666-6694; FlashSale.php; catalog.md headline 3.

#### 14. `featuredProductUri` - `EXISTS_DIFFERENT_SEMANTICS`

- **Flutter call:** GET /api/v1/products/featured?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** POST /api/{slug}/featured-products (and -guest). Closest product list: POST /api/{slug}/tranding-category-product
- **Authentication:** SS `custom.auth` (routes/api.php:84-85 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: query limit=10, offset=page (product_repository.dart:60-61 [C]). SS featured-products reads nothing (ApiController.php:860-885 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductModel. SS featured-products returns the first 3 Category rows of the store (Category::where(store_id)->limit(3)), NOT products (ApiController.php:860-885 [C]). The only curated product flag is products.trending, served by tranding-category-product (paginate(10), trending=1, product_type IS NULL; :5540-5580 [C]).
- **Pagination:** featured-products: none (limit 3). tranding-category-product: paginate(10).
- **Error semantics:** Always success. [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@featured_products (:860-885, shared by both routes); @tranding_category_product (:5540-5580)
- **Reusable service:** products.trending (migration 2023_12_26_092822) ; Product model
- **Compatibility risks:** Misnamed endpoint: a mapping to featured-products would render categories as products; 'trending' vs 'featured' is a product decision, no featured_status column exists in products [C].
- **Required Store Syria development:** Decide the featured flag (reuse trending or add featured) and expose a paginated product endpoint under a truthful name.
- **Evidence:** Flutter: app_constants.dart:80-81; product_repository.dart:60-61. SS: routes/api.php:79-80,84-85; ApiController.php:860-885,5540-5580; catalog.md §4 rows 18,22.

#### 15. `homeCategoryProductUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/products/home-categories?guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/home-category
- **Authentication:** SS `custom.auth` (routes/api.php:81 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: GET, query guest_id (product_repository.dart:165-168 [C]). SS: no params; page via ?page (ApiController.php:5582-5610 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter expects a bare list of HomeCategoryProduct{id,name,slug,icon,parent_id,position,banner_full_url,products[Product...],translations} (home_category_product_model.dart:30-60, product_controller.dart:400 [C]). SS data = paginator(6) of Category rows (select * + category_id/image aliases, name sanitised with REGEXP_REPLACE) each with children[{id,name,image_path,icon_path,parent_id + appends}] and NO products (ApiController.php:5582-5610 [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** SS paginate(6) ; Flutter expects an unpaginated list.
- **Error semantics:** Always success with an object paginator (:5604-5609 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@home_category (:5582-5610)
- **Reusable service:** Category::children() + Product query per category (categorys_product logic) ; web theme sections homepage-category/homepage-products (themes/*/theme_json/homepage.json [C])
- **Compatibility risks:** No 'show on home' selection and no per-category products: Flutter's N-category x M-product home block would need N extra calls; REGEXP_REPLACE(name,'[^[:print:]]','') needs MySQL 8+/MariaDB and may strip Arabic characters depending on engine [U] (ApiController.php:5591 [C]); all levels returned; list contents (see 3.7); only 6 per page.
- **Required Store Syria development:** Endpoint returning home-flagged categories with their top products embedded (store-scoped, status=1, configurable counts); remove the ASCII-only name sanitiser.
- **Evidence:** Flutter: app_constants.dart:82-83; product_repository.dart:163-168. SS: routes/api.php:81; ApiController.php:5582-5610; themes/greentic/theme_json/homepage.json; catalog.md §4 row 19.

#### 16. `justForYou` - `MISSING`

- **Flutter call:** GET /api/v1/products/just-for-you?guest_id=1&limit={n}&offset={page}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: limit (default 10), offset=page (product_repository.dart:145-152 [C]).
- **Response / envelope:** Flutter ProductModel (product_controller.dart:469 [C]). SS has no personalisation data model (no view/click/recommendation tables found in database/migrations [C by listing]).
- **Pagination:** [Flutter limit/offset contract, see 3.4]
- **Error semantics:** N/A.
- **Backend implementation:** None. packages/workdo/RecentlyViewedProducts has web-only routes and a dead api.php stub (src/routes/web.php:17-25; src/routes/api.php:16 -> auth:api, guard undefined [C]).
- **Reusable service:** RecentlyViewedProducts addon tables/model (web), orders.product_json history; recent-product for a non-personalised fallback
- **Compatibility risks:** Any mapping to recent-product would silently change meaning (not personalised); the addon is plan-gated via PlanModuleCheck (module_is_active, helper.php:1277-1300 [C]).
- **Required Store Syria development:** Recommendation/recently-viewed API (store-scoped, bearer customer) or an explicit decision to drop the block server-side.
- **Evidence:** Flutter: app_constants.dart:234; product_repository.dart:145-152. SS: packages/workdo/RecentlyViewedProducts/src/routes/web.php:17-25, api.php:16.

#### 17. `mostSearching` - `MISSING`

- **Flutter call:** GET /api/v1/products/most-searching?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: limit=10, offset=page (product_repository.dart:155-162 [C]).
- **Response / envelope:** Flutter ProductModel (product_controller.dart:521 [C]). SS stores no search terms or search counters (no search/keyword migration found [C by listing]).
- **Pagination:** [Flutter limit/offset contract, see 3.4]
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** None identified.
- **Compatibility risks:** Needs search-term capture first; privacy implications of storing queries.
- **Required Store Syria development:** Search-event capture + aggregated endpoint, or server-side curated list.
- **Evidence:** Flutter: app_constants.dart:235; product_repository.dart:155-162. SS: database/migrations listing (no search tables).

#### 18. `mostDemandedProduct` - `MISSING`

- **Flutter call:** GET /api/v1/products/most-demanded-product?guest_id=1
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET, query guest_id (product_repository.dart:133-136 [C]).
- **Response / envelope:** Flutter MostDemandedProductModel{id,banner,banner_full_url,product_id,status,slug,review_count,order_count,delivery_count,wishlist_count} - a single featured product with counters (most_demanded_product_model.dart:31-50, product_controller.dart:416 [C]). SS has no such concept (grep most_demanded|mostdemanded over app/packages/routes/database = 0 hits [C]).
- **Pagination:** None.
- **Error semantics:** N/A (Flutter swallows parse errors into null, product_controller.dart:414-420 [C]).
- **Backend implementation:** None.
- **Reusable service:** wishlists table (wishlists.product_id), orders.product_json, testimonials for counters
- **Compatibility risks:** Counters would need aggregation across orders JSON; banner concept absent.
- **Required Store Syria development:** Admin-curated 'demanded product' setting + counters, or drop server-side.
- **Evidence:** Flutter: app_constants.dart:223-224; product_repository.dart:133-136. SS: grep results; Wishlist.php.

#### 19. `clearanceAllProductUri` - `MISSING`

- **Flutter call:** GET /api/v1/products/clearance-sale?guest_id=1&limit=10&offset={page}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: limit=10, offset=page (product_repository.dart:172-176 [C]); the clearance SEARCH variant is POST /api/v1/products/filter with offer_type='clearance_sale' (product_repository.dart:193-207 [C]).
- **Response / envelope:** Flutter ProductModel with product.clearance_sale{discount_type,discount_amount,...} (product_model.dart:660-674 [C]). SS has no clearance concept (grep 'clearance' over app/packages/routes/database = 0 files [C]).
- **Pagination:** [Flutter limit/offset contract, see 3.4]
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** products.sale_price + FlashSale windows could express a clearance flag if the business decides so
- **Compatibility risks:** No data model; the clearance-search flow (offer_type) also has no SS counterpart.
- **Required Store Syria development:** Define clearance (flag on products or reuse FlashSale) and add list + search filter.
- **Evidence:** Flutter: app_constants.dart:200-201; product_repository.dart:172-208. SS: grep results.

#### 20. `shopAgainFromRecentStore` - `MISSING`

- **Flutter call:** GET /api/v1/products/shop-again-product
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET without params (seller_product_repository.dart:73-76 [C]); personalised by the bearer token on the legacy side.
- **Response / envelope:** Flutter expects a product list built from the customer's recently purchased shops. SS orders keep only orders.product_json snapshots; single-store tenant, so 'recent store' has no meaning.
- **Pagination:** None in the call.
- **Error semantics:** N/A.
- **Backend implementation:** None. Order history endpoints belong to the commerce domain (order-list, order-detail).
- **Reusable service:** orders.product_json (ApiController.php:3218,7130 [C]); RecentOrders addon (web only)
- **Compatibility risks:** Needs order history from the commerce domain; 'recent store' has no meaning on a single-store backend.
- **Required Store Syria development:** Customer-scoped 'buy again' endpoint derived from order lines (token-bound), or drop.
- **Evidence:** Flutter: app_constants.dart:225-226; seller_product_repository.dart:73-76. SS: commerce.md §0/§5.

#### 21. `relatedProductUri` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/products/related-products/{productSlug}?guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/releted-product (alias -guest); also data.releted_products inside POST /api/{slug}/product-detail
- **Authentication:** SS `custom.auth` (routes/api.php:119-120 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: product SLUG in the path (product_details_screen.dart:87-88 passes widget.slug [C]). SS: body product_id (required, numeric id) (ApiController.php:6556-6590 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter expects a bare list (product_controller.dart:288-289 data.forEach -> Product.fromJson [C]). SS data = paginator(10) of same-category Product rows excluding the product, product_type IS NULL, id desc; the detail endpoint instead embeds up to 20 un-paginated rows. [wrapped envelope vs bare body, see 3.3] - Flutter's data.forEach on a paginator Map would throw a type error [I].
- **Pagination:** SS paginate(10) vs Flutter unpaginated list.
- **Error semantics:** Unknown product -> {status:0,'Related products not found.'} HTTP 200 (:6584-6587 [C]); missing product_id -> validator message, HTTP 200. [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@releted_product (:6556-6590)
- **Reusable service:** Product query by category_id; Product::ProductData relation
- **Compatibility risks:** Slug-vs-id mismatch; [final_price quirk, see 3.6]; list contents (see 3.7)
- **Required Store Syria development:** Accept slug or id, return a plain bounded list with the standard product JSON.
- **Evidence:** Flutter: app_constants.dart:103; product_repository.dart:104-109; product_controller.dart:282-293. SS: routes/api.php:119-120; ApiController.php:6556-6590,4697-4709.

#### 22. `searchUri` - `PARTIAL`

- **Flutter call:** POST /api/v1/products/filter
- **Store Syria endpoint:** POST /api/{slug}/search (alias POST /api/{slug}/search-guest; same handler)
- **Authentication:** SS `custom.auth` (routes/api.php:60-61 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter JSON body: search=base64(utf8(query)), category='[ids]' JSON-array string, brand, product_authors, publishing_houses (JSON-array strings), sort_by in default|latest|a-z|z-a|low-high|high-low, price_min, price_max, limit '20', offset (page), guest_id '1', product_type all|physical|digital, plus offer_type='clearance_sale' on the clearance variant (features/search_product/domain/repositories/search_product_repository.dart:30-44; search_product_controller.dart:105-116; product_repository.dart:193-207 [C]). SS reads type ('product_search' needs name | 'product_filter'), name (LIKE %name% on products.name), tag (CSV category ids) and min_price+max_price (ApiController.php:4492-4541 [C]). No brand, sort, authors, publishers, product_type, offer_type or limit; the query is NOT base64.
- **Response / envelope:** Flutter ProductModel{total_size,limit,offset,min_price,max_price,products[]} (search_product_controller.dart:187-215 [C]). SS data = paginator(10) of full Product rows; the top-level max_price is always 0 (only category-list computes it, :4465-4490 [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** [pagination mismatch, see 3.4]
- **Error semantics:** Missing/unknown type or empty name on product_search leaves $Data unset -> {status:0,'Product not found.'} HTTP 200 (:4531-4540 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@search (:4492-4541)
- **Reusable service:** Web HomeController@product_page_filter (category/brand/price/sort/trending, status=1; HomeController.php:642-733) and @search_products (name+url JSON, HomeController.php:925-962) [C]
- **Compatibility risks:** Further items on this route: details withheld from the public repository (D-023); price filter is silently skipped when no product falls in the range [C]; no sort -> default id order; no brand/product_type/offer filters; list contents (see 3.7); Arabic text matching depends on DB collation [U].
- **Required Store Syria development:** Brand/sort/product_type/offer filters, limit param, min/max price in the response, correct price filter, accept plain-text query. Security-related requirements: details withheld (D-023).
- **Evidence:** Flutter: app_constants.dart:86; search_product_repository.dart:15-48; search_product_controller.dart:140-230; product_repository.dart:178-208. SS: routes/api.php:60-61; ApiController.php:4492-4541; HomeController.php:642-733.

#### 23. `getSuggestionProductName` - `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/products/suggestion-product?guest_id=1&name={q}&limit=10&offset=1
- **Store Syria endpoint:** POST /api/{slug}/search with type=product_search (no dedicated suggestion endpoint). Web-only light alternative: GET /{storeSlug}/search-product?product={q}
- **Authentication:** SS `custom.auth` (routes/api.php:60-61 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2); the web alternative (routes/customer.php:87 [C]) is anonymous but not an API
- **Request format:** Flutter: name in the query string, URL-encoded (search_product_repository.dart:51-55 [C]). SS: body type='product_search', name (ApiController.php:4497-4502 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter SuggestionModel{products:[{id,name}]} (suggestion_product_model.dart:1-30; search_product_controller.dart:256 [C]). SS data = paginator(10) of FULL Product rows (heavy payload for autocomplete). The web route returns [{name,url}] with no id and no limit (HomeController.php:925-962 [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** SS paginate(10); web route unbounded get().
- **Error semantics:** Empty name -> $Data unset -> {status:0,'Product not found.'} (:4531-4540 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@search (:4492-4505); web HomeController@search_products (:925-962)
- **Reusable service:** Product LIKE query; HomeController@search_products
- **Compatibility risks:** Full rows (descriptions, custom_field) per keystroke; LIKE '%...%' unindexed; Flutter's compare flow (setSelectedProductId) needs product ids.
- **Required Store Syria development:** Light suggestion endpoint returning {id,name} with a limit param, store-scoped, status=1.
- **Evidence:** Flutter: app_constants.dart:87-88; search_product_repository.dart:50-60; search_product_controller.dart:245-262. SS: ApiController.php:4492-4505; HomeController.php:925-962; routes/customer.php:87.

#### 24. `getDigitalAuthorList` - `MISSING`

- **Flutter call:** GET /api/v1/products/digital-author-list?guest_id=1&slug={shopSlug|null}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: query slug (search_product_repository.dart:118-124 [C]).
- **Response / envelope:** Flutter bare list of AuthorModel{id,name,created_at,updated_at} (author_model.dart:1-20; search_product_controller.dart:323-330 [C]). SS has no author/publisher concept (grep publishing_house|digital_author|product_author over app/packages/routes/database = 0 files [C]).
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None. DigitalProduct addon stores product_type='digital' + downloadable_product only (DigitalProductController.php:35,135 [C]).
- **Reusable service:** DigitalProduct addon (digital_product_images table)
- **Compatibility risks:** Feature is book-oriented (6Valley digital products); no equivalent metadata in SS.
- **Required Store Syria development:** Author/publisher metadata + list endpoints, or leave the filter unused.
- **Evidence:** Flutter: app_constants.dart:187-188; search_product_repository.dart:117-126. SS: catalog.md §2.11 (DigitalProduct).

#### 25. `getDigitalPublishingHouse` - `MISSING`

- **Flutter call:** GET /api/v1/products/digital-publishing-house-list?guest_id=1&slug={shopSlug|null}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: query slug (search_product_repository.dart:129-136 [C]).
- **Response / envelope:** Flutter bare list of AuthorModel (search_product_controller.dart:344-350 [C]). SS: no publisher concept [C].
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** None.
- **Compatibility risks:** As getDigitalAuthorList.
- **Required Store Syria development:** As getDigitalAuthorList.
- **Evidence:** Flutter: app_constants.dart:189-190; search_product_repository.dart:128-137. SS: catalog.md §2.11.

### C. Product detail

#### 26. `productDetailsUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/products/details/{productSlug}?guest_id=1
- **Store Syria endpoint:** POST /api/{slug}/product-detail (guest twin POST /api/{slug}/product-detail-guest)
- **Authentication:** SS `custom.auth` (routes/api.php:65-66 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: product SLUG in the path (product_details_screen.dart:78-79 passes widget.slug [C]). SS: body id = numeric product id (ApiController.php:4597-4716 [C]); only the web route resolves by (slug, store_id) (HomeController.php:744 [C]). Product.slug is nullable with no DB unique index (2023_12_26_092822_create_products_table.php:17 [C]); Product::slugs() makes slugs unique across the whole table at creation (Product.php:69-98 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter ProductDetailsModel is the flat product: unit_price,purchase_price,discount,discount_type,current_stock,choice_options[],variation[{type,price,sku,qty}],colors_formatted,images_full_url,thumbnail_full_url,reviews[],reviews_count,average_review,seller{shop},request_status,shipping_cost,digital_* (product_details_model.dart:401-560 [C]). SS data = {product_info: raw Product(+appends), product_image:[ProductImage rows with image_path_full_url], product_Review:[{product_image,title,sub_title,rating,review,user_image,user_name}], variant:[{variant_name,variant_list_data:[{id,name}]}] (only when variant_product==1; the guest twin returns variant:[] and product_varint:[]), releted_products: Product[<=20], product_instruction: []} (ApiController.php:4610-4708,4718-4802 [C]). No variation price/stock/sku matrix (variants priced only via POST variant-list / check-variant-stock), no seller, no colors, no choice_options. [wrapped envelope vs bare body, see 3.3]
- **Pagination:** None (reviews and related are unpaginated embeds).
- **Error semantics:** Unknown or missing id still returns SUCCESS with {releted_products:[],product_instruction:[]} because product_instruction is always set so !empty($data) is true (ApiController.php:4697-4709 [C]); a further error-handling defect on this route (availability): details withheld from the public repository (D-023). Flutter hard-crashes on this body: json['attributes'].cast<int>() (product_details_model.dart:452), json['unit_price'|'purchase_price'|'discount'|'shipping_cost'].toDouble() (:490-515), int.parse(json['request_status'].toString()) (:513). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@product_detail (:4597-4716), @product_detail_guest (:4718-4802)
- **Reusable service:** Product::ProductPrice (Product.php:305-435), ProductVariant accessors original_price/final_price (ProductVariant.php:24-101), Utility::ProductAttribute (Utility.php:2617-2622), ProductAttributeOption, ProductImage (ProductImage.php:19-29), Testimonial
- **Compatibility risks:** Details withheld from the public repository (D-023); [final_price quirk, see 3.6]; [image object mismatch, see 3.5]; reviewer user_* fields come from the merchant users table (Testimonial::UserData = hasOne(User), Testimonial.php:28-31 [C]), so customer reviewers resolve to blank/wrong names [I].
- **Required Store Syria development:** Slug-or-id lookup; one response carrying variant matrix (option, price, sale price, stock, sku), gallery/thumbnail URL objects, real not-found error, paginated reviews with totals.
- **Evidence:** Flutter: app_constants.dart:84; product_details_repository.dart:14-23; product_details_controller.dart:53-64; product_details_model.dart:401-560. SS: routes/api.php:65-66; ApiController.php:4597-4802; Product.php:61,305-435; catalog.md §5.1.

#### 27. `counterUri` - `MISSING`

- **Flutter call:** GET /api/v1/products/counter/{productSlug}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: slug in the path (product_details_repository.dart:25-30 [C]).
- **Response / envelope:** Flutter reads data['order_count'] and data['wishlist_count'] (product_details_controller.dart:127-128 [C]). SS has wishlist rows (wishlists.product_id) but no counter endpoint and no per-product order count.
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** App\Models\Wishlist (store_id, product_id), orders.product_json
- **Compatibility risks:** Order count requires JSON aggregation; wishlist count is cheap.
- **Required Store Syria development:** Product counters endpoint (or fields on product-detail).
- **Evidence:** Flutter: app_constants.dart:129; product_details_repository.dart:25-35; product_details_controller.dart:122-132. SS: Wishlist.php; database/migrations 2024_01_22_040531.

#### 28. `socialLinkUri` - `MISSING`

- **Flutter call:** GET /api/v1/products/social-share-link/{productSlug}
- **Store Syria endpoint:** NONE (API). The canonical link is the web product page GET /{storeSlug}/product/{product_slug}
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: slug in the path (product_details_repository.dart:36-41 [C]).
- **Response / envelope:** Flutter stores response.data as a string link (product_details_controller.dart:140 [C]). SS builds the same URL in web code: url($store->slug.'/product/'.$product->slug) (HomeController.php:946 [C]) but exposes no API.
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** Route name page.product (routes/customer.php:53 [C]); Store::slug; Product::slug
- **Compatibility risks:** Link host/path depends on the store slug (renameable) and on custom domains settings (helper.php:2647-2663 [C]); product.slug nullable.
- **Required Store Syria development:** Share-link field in product-detail, built from domain/subdomain/slug settings.
- **Evidence:** Flutter: app_constants.dart:130; product_details_repository.dart:36-45. SS: routes/customer.php:53; HomeController.php:946; helper.php:2647-2663.

#### 29. `shippingUri` - `UNKNOWN`

- **Flutter call:** NONE - constant unreferenced in lib/ (GET /api/v1/products/shipping-methods was never called; checked with grep)
- **Store Syria endpoint:** UNKNOWN (checkout domain: POST /api/{slug}/delivery-list|shipping returns ShippingMethod[] of the first zone)
- **Authentication:** N/A (no Flutter call).
- **Request format:** No caller found in lib/ (grep 'shippingUri' = only the definition at app_constants.dart:131 [C]).
- **Response / envelope:** Unknown expected shape.
- **Pagination:** N/A.
- **Error semantics:** N/A.
- **Backend implementation:** N/A (see commerce matrix for delivery-list).
- **Reusable service:** N/A.
- **Compatibility risks:** Dead constant; do not treat as a requirement.
- **Required Store Syria development:** None for catalog.
- **Evidence:** Flutter: app_constants.dart:131 (definition only).

### D. Reviews

#### 30. `productReviewUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/products/reviews/{productSlug}?limit=10&offset={page}
- **Store Syria endpoint:** NONE standalone. Reviews are embedded in POST /api/{slug}/product-detail -> data.product_Review (also POST /api/{slug}/landingpage -> data.reviews; POST /api/{slug}/random_review)
- **Authentication:** SS `custom.auth` (routes/api.php:65,56,68 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: slug in path, limit/offset (review_repository.dart:20-30 [C]). SS: product-detail body id.
- **Response / envelope:** Flutter ReviewResponseModel{total_size,average_rating,group-wise-rating[{rating,total}],reviews[ReviewModel{id,product_id,customer_id,comment,rating,status,created_at,customer{f_name,l_name,image},reply,attachment_full_url}]} (review_response_model.dart:16-36; review_model.dart:58-84; review_controller.dart:74-92 [C]). SS embeds an unpaginated array [{product_image,title,sub_title,rating,review,user_image,user_name}] - no id, created_at, customer_id, attachments, totals or distribution (ApiController.php:4625-4658 [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** None in SS; Flutter limit/offset.
- **Error semantics:** Flutter sorts with DateTime.parse(b.createdAt!) (review_controller.dart:90 [C]) -> null crash on SS rows. [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@product_detail (:4625-4658); landingpage (:4881-4923); random_review (:4863-4879)
- **Reusable service:** App\Models\Testimonial (+ AvregeRating), the testimonials table (2023_12_26_095726 + 2024_03_19_104643 [C])
- **Compatibility risks:** Reviews are keyed to the testimonials table, not the ProductReview addon (web only) [C]; reviewer identity resolved against the merchant users table [I]; average_rating is integer-rounded.
- **Required Store Syria development:** Paginated per-product review endpoint with totals, rating distribution, ids, timestamps, customer names, status=1 and store scope.
- **Evidence:** Flutter: app_constants.dart:85; review_repository.dart:19-30; review_controller.dart:55-97. SS: ApiController.php:4625-4658,4863-4923; Testimonial.php; engagement.md §9.1.

#### 31. `submitReviewUri` - `PARTIAL`

- **Flutter call:** POST /api/v1/products/reviews/submit (multipart/form-data; Bearer user token)
- **Store Syria endpoint:** POST /api/{slug}/product-rating (preferred) ; POST /api/{slug}/add-review (alternative)
- **Authentication:** SS `custom.auth` (routes/api.php:67,128 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: multipart fields order_id (blank if unknown), product_id, comment, rating (string), files fileUpload[i] (review_repository.dart:33-79 [C]). SS product-rating: id (product), rating_no, title, description (required) (ApiController.php:4804-4861 [C]); add-review: category_id, product_id, rating_no, title, description (:6696-6732 [C]). No files, no order_id, title required.
- **Response / envelope:** Flutter only checks response.statusCode==200 (review_controller.dart:103-121 [C]). SS data = {message:'Rating Add successfully.'} (product_rating).
- **Pagination:** N/A.
- **Error semantics:** Duplicate -> {status:0,'Rating already added.'} but HTTP 200, so Flutter reports success on a rejected review (ApiController.php:4836-4841 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@product_rating (:4804-4861), @add_review (:6696-6732)
- **Reusable service:** Testimonial::AvregeRating (recompute average, Testimonial.php:39-54)
- **Compatibility risks:** Details withheld from the public repository (D-023); add-review does not recompute average_rating; no attachments; one review per (reviewer, product, store) only on product-rating; reviewer FK resolves against users, not customers.
- **Required Store Syria development:** Customer review endpoint with order eligibility, optional images, title optional, real error codes.
- **Evidence:** Flutter: app_constants.dart:121; review_repository.dart:33-79; review_controller.dart:100-124. SS: routes/api.php:67,128; ApiController.php:4804-4861,6696-6732; engagement.md §9.1.

#### 32. `getOrderWiseReview` - `MISSING`

- **Flutter call:** GET /api/v1/products/review/{productId}/{orderId}
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: product and order ids in the path (review_repository.dart:80-90 [C]).
- **Response / envelope:** Flutter ReviewModel (review_controller.dart:130-140 [C]); SS has no order-bound review lookup (testimonials have no order_id column; order_reviews belongs to the ReviewReminder addon, web only - engagement.md §9.1).
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** Testimonial; ReviewReminder addon order_reviews (web)
- **Compatibility risks:** Review eligibility needs an order-aware rule (see Required).
- **Required Store Syria development:** Order-aware review lookup/eligibility endpoint.
- **Evidence:** Flutter: app_constants.dart:122; review_repository.dart:80-90. SS: engagement.md §9.1.

#### 33. `updateOrderWiseReview` - `MISSING`

- **Flutter call:** POST /api/v1/products/review/update (multipart, _method=put; fields id, order_id, product_id, comment, rating)
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: multipart with _method=put (review_repository.dart:35-70 [C]).
- **Response / envelope:** Flutter checks statusCode==200 only. SS exposes no review update for customers; the admin API has updatereview, which is merchant-side.
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None for customers (Api\DashboardController@UpdateReview is merchant).
- **Reusable service:** Testimonial model
- **Compatibility risks:** No customer edit endpoint exists; the merchant-side review routes are a different surface. Further items: details withheld from the public repository (D-023).
- **Required Store Syria development:** Customer-owned review edit endpoint (token-bound).
- **Evidence:** Flutter: app_constants.dart:123; review_repository.dart:33-79. SS: the admin review routes in routes/api.php (merchant surface).

#### 34. `deleteOrderWiseReviewImage` - `MISSING`

- **Flutter call:** POST /api/v1/products/review/delete-image (JSON {id, name, _method:'delete'})
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter JSON {id,name,_method:'delete'} (review_repository.dart:92-103 [C]).
- **Response / envelope:** Flutter checks the dio response only. SS reviews carry no image attachments (testimonials columns: avatar, username only [C]).
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** None.
- **Compatibility risks:** Feature depends on review attachments which SS does not model.
- **Required Store Syria development:** Review attachments model + delete endpoint, or leave feature unsupported.
- **Evidence:** Flutter: app_constants.dart:124-125; review_repository.dart:92-103. SS: 2023_12_26_095726 testimonials columns.

### E. Deals

#### 35. `flashDealUri` - `MISSING`

- **Flutter call:** GET /api/v1/flash-deals
- **Store Syria endpoint:** NONE (customer API). FlashSale model/table exists (admin web); POST /api/{slug}/discount-products is the only flash-sale-related route and it is broken
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET without params (flash_deal_repository.dart:12-20 [C]).
- **Response / envelope:** Flutter expects ONE deal object or a bare null: FlashDealModel{id,title,start_date,end_date,background_color,text_color,banner,slug,product_id,deal_type} (flash_deal_model.dart:55-68; flash_deal_controller.dart:40,104 [C]); countdown ends at end_date + 1 day. SS FlashSale rows: id,name,start_date,end_date,start_time,end_time,sale_product (JSON array of product ids),discount_type percentage|flat,discount_amount,is_active,store_id (FlashSale.php:13-24 [C]) - many concurrent sales possible, no title/banner/colors.
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None. FlashSale::saleDiscount (FlashSale.php:49-120) applies sales inside pricing code.
- **Reusable service:** App\Models\FlashSale + FlashSale::saleDiscount; Product::ProductPrice (Product.php:305-435)
- **Compatibility risks:** Sales are evaluated in Asia/Kolkata (date_default_timezone_set at FlashSale.php:52, Product.php:325 [C]); sale_product is a JSON string(255) so a large product list can exceed 255 chars (2023_12_25_093243_create_flash_sales_table.php:21 [C]; truncation behaviour [I]); banner/colour theming of the deal has no source.
- **Required Store Syria development:** Active-flash-sale endpoint returning the current sale (id, name, window with timezone, discount type/amount, banner) plus its product ids.
- **Evidence:** Flutter: app_constants.dart:126; flash_deal_repository.dart:10-19; flash_deal_controller.dart:30-130. SS: FlashSale.php; catalog.md §2.9.

#### 36. `flashDealProductUri` - `PARTIAL`

- **Flutter call:** GET /api/v1/flash-deals/products/{dealId}?limit=100&offset=1
- **Store Syria endpoint:** POST /api/{slug}/discount-products (broken; see discountedProductUri)
- **Authentication:** SS `custom.auth` (routes/api.php:127 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: deal id in path, limit=100, offset=1 (flash_deal_repository.dart:22-31 [C]). SS: no inputs, no deal id (ApiController.php:6666-6694 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter accepts {total_size, products:[Product...]} or a bare list (flash_deal_controller.dart:158-166 [C]). SS intends paginator(10) of Product but filters product ids by flash-sale ids, so the id set is wrong [C] (further availability item: details withheld from the public repository, D-023).
- **Pagination:** [SS paginator, see 3.4]; Flutter asks for 100 per page.
- **Error semantics:** INFERRED: an empty HTTP 200 or an error depending on store data (details withheld, D-023). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@discountProducts (:6666-6694)
- **Reusable service:** FlashSale.sale_product JSON list -> Product::whereIn('id', ...)
- **Compatibility risks:** Cannot target a specific deal; wrong id set; limit ignored.
- **Required Store Syria development:** Fix and parameterise by sale id; return discounted price per product.
- **Evidence:** Flutter: app_constants.dart:128; flash_deal_repository.dart:22-31. SS: routes/api.php:127; ApiController.php:6666-6694.

#### 37. `featuredDealUri` - `MISSING`

- **Flutter call:** GET /api/v1/deals/featured
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET (featured_deal_repository.dart:14-18 [C]).
- **Response / envelope:** Flutter expects a bare list of Product JSON (featured_deal_controller.dart:25 [C]). SS has no featured-deal concept (grep for deals/featured = none [C]).
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** FlashSale + Product (could be composed)
- **Compatibility risks:** Concept absent.
- **Required Store Syria development:** Define featured deals server-side (flag on FlashSale or products) and expose.
- **Evidence:** Flutter: app_constants.dart:127; featured_deal_repository.dart; featured_deal_controller.dart. SS: routes/api.php (no deal routes).

#### 38. `dealOfTheDay` - `MISSING`

- **Flutter call:** GET /api/v1/dealsoftheday/deal-of-the-day
- **Store Syria endpoint:** NONE
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET (product_repository.dart:126-130 [C]).
- **Response / envelope:** Flutter expects a single Product map, [] or a map without id for 'no deal today' (product_controller.dart:370-380 [C]). SS has no such concept [C].
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** products.trending / FlashSale
- **Compatibility risks:** Concept absent.
- **Required Store Syria development:** Daily-deal selection setting + endpoint.
- **Evidence:** Flutter: app_constants.dart:164; product_repository.dart:126-130; product_controller.dart:362-385. SS: grep results.

### F. Banners, attributes

#### 39. `getBannerList` - `PARTIAL`

- **Flutter call:** GET /api/v1/banners
- **Store Syria endpoint:** POST /api/{slug}/landingpage (data.them_json['homepage-banner'] single hero) ; POST /api/{slug}/product_banner (product-page header banner)
- **Authentication:** SS `custom.auth` (routes/api.php:56-57 [C]): Sanctum bearer required, 401 otherwise, '-guest' twins not anonymous; Flutter signed-out sends `Bearer null` + guest_id=1 (see 3.2)
- **Request format:** Flutter: GET, no params (banner_repository.dart:15-18 [C]). SS: optional limit (reviews only) (ApiController.php:4881-4923 [C]). [POST-only vs GET, see 3.1]
- **Response / envelope:** Flutter expects a bare list of BannerModel{id,photo,banner_type (Main Banner|Promo Banner Middle Top|...|Footer Banner|Main Section Banner),published,url,resource_type,resource_id,title,sub_title,button_text,background_color,photo_full_url,mobile_photo_full_url,action{...},product} (banner_model.dart:60-84; banner_controller.dart:48-80 [C]). SS landingpage returns {them_json:{section_slug:{field_slug:text/path}}, loyality_section, reviews[]}; the only banner is homepage-banner-* (bg-img path, label, title-text, sub-text, btn-text) - a single hero, no type taxonomy, no link target/resource, no list (ApiController.php:4881-4923; themes/*/theme_json/homepage.json [C]). [wrapped envelope vs bare body, see 3.3]
- **Pagination:** None.
- **Error semantics:** No customised and no default theme JSON -> {status:0,'Theme not found.'} (:4916-4921 [C]). [HTTP-200 errors vs Flutter status check, see 3.3]
- **Backend implementation:** ApiController@landingpage (:4881-4923), @product_banner (:4925-4961)
- **Reusable service:** AppSetting.theme_json_api (AppSetting.php:14-19), AppSettingController builder (:224-247), per-theme homepage.json (3 themes), web theme_customizes
- **Compatibility risks:** Image values are repo-relative paths (themes/greentic/assets/images/common-banner.png) not URLs; text fields only; the deployed content depends on app_settings data [U]; no tap target so Flutter's BannerController.openBanner (banner_controller.dart:100+) has nothing to navigate to; the dynamic-theme endpoint (/api/v1/theme/home) is a separate domain.
- **Required Store Syria development:** Real banner entity (type, image/mobile image, link target resource, schedule) with list endpoint, or map banners into the theme contract.
- **Evidence:** Flutter: app_constants.dart:102; banner_repository.dart:15-18; banner_controller.dart:41-80; banner_model.dart. SS: routes/api.php:56-57; ApiController.php:4881-4961; themes/*/theme_json/homepage.json; platform_theme_settings.md.

#### 40. `attributeUri` - `MISSING`

- **Flutter call:** GET /api/v1/attributes
- **Store Syria endpoint:** NONE (customer API). Dictionary exists as ProductAttribute/ProductAttributeOption tables; merchant web CRUD only (routes/web.php:878-895)
- **Authentication:** N/A: no SS customer endpoint. Legacy Flutter call is guest-capable (Bearer null + guest_id=1). Any future SS endpoint would inherit custom.auth (bearer required, CustomAuth.php:56-58 [C]) unless an anonymous/guest-token mechanism is added (none exists: no guest-token issuer, customers_auth.md headline 2 [C])
- **Request format:** Flutter: GET without params (compare_repository.dart:57-66 [C]); used only by the compare feature.
- **Response / envelope:** Flutter bare list of AttributeModel{id,name,created_at,updated_at} (attribute_model.dart:1-20; compare_controller.dart:82-90 [C]). SS: product_attributes(name,slug,terms,store_id) + product_attribute_options(attribute_id,terms,order,store_id) (ProductAttribute.php; ProductAttributeOption.php [C]); product-detail exposes attribute names and option ids only inside data.variant (ApiController.php:4659-4694 [C]).
- **Pagination:** None.
- **Error semantics:** N/A.
- **Backend implementation:** None.
- **Reusable service:** App\Models\ProductAttribute (+attributeOptions()), Utility::ProductAttribute (Utility.php:2617-2622); ProductCompare addon (web only, api.php stub with auth:sanctum returns $request->user())
- **Compatibility risks:** The compare feature itself has no customer API (engagement domain).
- **Required Store Syria development:** Attribute dictionary endpoint (if compare is to be supported) with store scope.
- **Evidence:** Flutter: app_constants.dart:237; compare_repository.dart:57-66. SS: ProductAttribute.php; routes/web.php:878-895; packages/workdo/ProductCompare/src/routes/api.php:17-18.

## 6. Store Syria catalog routes with no catalog constant on the Flutter side

Listed so a future adapter author sees the full catalog surface (`routes/api.php`, handler in `ApiController` unless noted):

| SS route | Handler | Note |
|---|---|---|
| `POST {slug}/` | `base_url` (`:4443`) | returns `base_url`, `image_url` (APP_URL prefix for relative image paths), `payment_url` [C] |
| `POST {slug}/currency` | `currency` (`:4451`) | `{currency, currency_name}` from settings `CURRENCY`/`CURRENCY_NAME` [C] |
| `POST {slug}/check-variant-stock` | `check_variant_stock` (`:5735`) | variant by `product_id` + `variant_sku`; returns stock and prices [C] |
| `POST {slug}/variant-list` | `variant_list` (`:7293`) | price/stock for a chosen option set; error `Variant not found.` for non-variant products [C per catalog.md §5.3] |
| `POST {slug}/tranding-category-product[-guest]` | `tranding_category_product` (`:5540`) | trending=1 products, paginate(10) [C] |
| `POST {slug}/random_review` | `random_review` (`:4863`) | not random [C] |
| `POST {slug}/product_banner` | `product_banner` (`:4925`) | theme JSON for the product page header [C] |
| `POST {slug}/navigation` | `navigation` (`:6323`) | flat categories with always-empty `sub_category` [C per api_surface_auth.md] |
| `POST {slug}/random-product` | **missing method** | route `routes/api.php:122` -> `ApiController::random_product` is not defined (grep `function random_product` over app/packages/routes = 0) [C]; the route is unusable |
| `GET /{storeSlug}/product-filter`, `/brand/{list}`, `/collections[/{list}]`, `/product-list`, `/product/{product_slug}`, `/search-product` | `HomeController` web | HTML/JSON-with-HTML storefront routes (`routes/customer.php:49-97`), anonymous; reusable query logic, not an API [C] |

## 7. Candidate backend gap-register entries (catalog)

Ordered by how many rows each unblocks. Candidates only; nothing here has been done in Repo B.

1. Anonymous or token-bootstrap path for browsing (guest token or token-free catalog routes). Blocks every row that has an SS route (19 of 40).
2. A documented, versioned customer catalog contract: HTTP verb, unwrapped or consistently wrapped bodies, HTTP status codes for errors, `limit`/`page` parameters, `{total, per_page, page}` meta.
3. A stable product JSON: sale/regular price + discount, image/gallery URL objects, stock summary, rating count, variants matrix, brand, category ids; filters applied once, in a shared query service.
4. Category tree endpoint (children, counts, order, status filter, optional banner).
5. New or repaired list endpoints: brands, banners, top-rated, real best-sellers, discounted/flash-sale (repair `discount-products`), featured (decide flag), home categories with products, suggestions (light), counters, share link.
6. Deals data model: expose `FlashSale` (title/banner/window/timezone), optional featured deal and deal of the day.
7. Reviews: submit/update, order eligibility, attachments, paginated list with totals.
8. Further catalog-path work items: details withheld from the public repository (D-023).
9. Concepts to decide before any build (may stay unsupported): clearance, most-demanded, most-searching, just-for-you, shop-again, authors/publishers, attributes dictionary for compare.

## 8. UNKNOWN and not verified

- **[C]** No guest/anonymous token issuance exists (`customers_auth.md` headline 2; `api_surface_auth.md` §4); **[U]** whether the backend owner intends to add one (`existing_docs_digest.md` §10 open question 1).
- **[U]** Deployed DB engine/version and collation (`REGEXP_REPLACE` in `home-category`, Arabic `LIKE`), and whether addon migrations (CartQuantityControl, DigitalProduct, PreOrder, WholesaleProduct) ran on the target DB - affects presence of `minimum_quantity` columns and `product_type='digital'` rows.
- **[U]** Whether `app_settings.theme_json_api` is populated for a target store (shapes `landingpage.them_json`).
- **[I]** All Laravel behaviours that live in `vendor/` (paginator JSON, 405 for wrong verb, 500 on an undefined relation, model cache invalidation). Nothing was executed; no test covers catalog response shapes (`tests/Support/ApiContract/manifests/server-api-routes.json` checks route existence only; `catalog.md` §7).
- **[I]** `final_price` ~ regular price for customer tokens: traced through `helper.php:386-413`, `CustomAuth.php:78-79`, `Product.php:501-569`; needs a runtime check with a real customer token before any mapping is trusted.
- Not read: admin/merchant catalog routes (`/api/admin/productlist`, `variantlist`, `viewproduct`, `categorylist`, `routes/api.php:181-183,253`), addon web controllers (BundleProduct, WholesaleProduct, PreOrder, AuctionProduct), `StoreCurrencyConversionService`.


## Skeptic review (independent)

- Reviewer: independent skeptic pass, 2026-10-21. Method: read-only grep/read of `/home/user/syriastore98` (HEAD confirmed `1eebc721463c85aaf527ff7f669371e9fa1d050f` with `git rev-parse HEAD`) and of `/home/user/app-unlock` (the harness reports that directory as not a git repository, so the Flutter commit `9b4206c0` was NOT independently confirmed; every Flutter line cite below was checked against file content directly). Nothing was edited or executed in either repo; `.env` was not opened; no secret value appears here. Laravel framework behaviour is [I] because `vendor/` is absent.
- Tags: [C] read in code, [I] inferred, [U] unknown.
- **Verdict: MINOR_CORRECTIONS.** I tried to refute the matrix on routes, verbs, middleware, response shapes, Flutter calls, reusable class names, the status counts and the MISSING rows. Every row I re-verified held on its status label. I found one factual error with consequences (rows 13 and 36, C1), one wrong description of a "reusable service" (C2), one handler mix-up (C3), a handful of line-number drifts (C4), and several omissions, two of them security-relevant (A3, C6).
- Scope of the independent check: 30 of the 40 rows (1, 2, 3, 4, 5, 6, 8, 9, 10, 11, 12, 13, 14, 15, 16, 21, 22, 23, 26, 30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40; of these, all 10 EXISTS_* rows, 9 PARTIAL, 2 WEB_ONLY and 9 MISSING) plus the cross-cutting sections 3.1-3.7, 6 and the count table in section 2. About 130 discrete assertions were checked.

### S1. What was re-verified and held (CONFIRMED)

| Check | Result | Evidence |
|---|---|---|
| Every catalog route exists as POST under `{slug}/...` with `custom.auth` + `APILog` (including every `-guest` twin) | CONFIRMED | `routes/api.php:56-61,63-68,76-86,111,117-120,122,127-128,131` (grep output; `product-detail` lists the middleware in the other order, `:65`) |
| No bearer gives 401 with `{status:0,message,data:{message}}` | CONFIRMED | `app/Http/Middleware/CustomAuth.php:51-58,70-86,98-105`; `app/Traits/ApiResponser.php:54-67` |
| Customer token issuance is limited to the register and forgot-password routes; `{slug}/login` is not routed | CONFIRMED | `routes/api.php:46-54` (the only `login` strings in that file are `adminlogin :47,:134` and `delivery-login :333`) |
| Success envelope `{max_price,[count],status,message,data}`, `max_price` always emitted | CONFIRMED | `ApiResponser.php:26-44` |
| Count table in section 2 (6/4/9/17/3/1 = 40) matches the 40 row statuses | CONFIRMED | recounted row by row in section 4 |
| Scope rule yields exactly 40 constants | CONFIRMED | `grep -c` of the eight prefixes in `lib/utill/app_constants.dart` = 40 (lines 38-43, 71-131, 164, 185-190, 201, 224-237) |
| `GET` for every Flutter call except `searchUri` (POST JSON) and `submitReviewUri`/`updateOrderWiseReview` (multipart POST) and `deleteOrderWiseReviewImage` (JSON POST) | CONFIRMED | `category_repo.dart:22,32-33,63-64,77-79`; `product_repository.dart:34,49,86-96,104-108,117,129,135,141,148-149,159-161,173-175,193-207`; `brand_repository.dart:17-18,24-25`; `search_product_repository.dart:30-43,53-54,121-122,132-133`; `product_details_repository.dart:16-17,27-28,38-39`; `review_repository.dart:23-24,34-38,83-84,95-97`; `flash_deal_repository.dart:14,26-27`; `featured_deal_repository.dart:17`; `banner_repository.dart:17`; `compare_repository.dart` (attribute call, `dioClient!.get(AppConstants.attributeUri)`); `seller_product_repository.dart` (shop-again, `fetchData(AppConstants.shopAgainFromRecentStore)`); `data_sync_repo.dart:24` (`fetchData` -> `dioClient.get`) |
| Flutter bare-body parsing and `statusCode == 200` success test | CONFIRMED | `category_controller.dart:157,181`; `product_controller.dart:282-293` (`data.forEach` at `:288`); `review_controller.dart:100-121` |
| Signed-out header is `Bearer null`; `guest_id=1` is in the URLs, not in `_headers` | CONFIRMED (minor attribution fix in C4) | `dio_client.dart:18,27,62-70` (`String? token` read from prefs; `'Bearer $token'`); repositories above |
| Flutter hard-crash claims | CONFIRMED | `product_model.dart:33-34` (`int.parse(json['limit'|'offset'].toString())`); `product_details_model.dart:452` (`json['attributes'].cast<int>()`), `:490,491,495,515` (`.toDouble()`), `:513` (`int.parse(request_status)`); `review_controller.dart:89-90` (`DateTime.parse(createdAt!)`) |
| `ImageFullUrl` blanks the path unless `status == 200` | CONFIRMED | `lib/data/model/image_full_url.dart:8-15` |
| Category page-header parse is null-safe (empty header, not a crash) when `banner`/`sub_categories` are absent | CONFIRMED (extra detail for row 2) | `category_controller.dart:77-113` (inside `try`, both keys null-checked) |
| Store-identity integrity (authorization): withheld (D-023) | CONFIRMED | withheld (D-023) |
| Tenant isolation (authorization): withheld (D-023) | CONFIRMED | withheld (D-023) |
| `final_price` is `price`-based, ignores `sale_price`, resolves flash sales via `getCurrentStore()` (default `web` guard) | CONFIRMED [C] for the code path, [I] for the runtime outcome | `app/Models/Product.php:501-569` (`:508` starts at `$this->price`, `:509-510` reads columns that do not exist, `:513` `getCurrentStore()`); `app/Helper/helper.php:386-411` (`auth()->user()`; returns nothing for a customers-guard login); no `discount_type`/`discount_amount` column on products (only `flash_sales`, `coupons`, order tables: `grep -rln` over `database/migrations`) |
| `product_json` on orders is the only sales record; no order-items table | CONFIRMED | `ApiController.php:3218,7130`; `ls database/migrations \| grep order` shows only `orders`, `order_billing_details`, `order_tax_details`, `order_notes`, `order_refunds`, `order_refund_settings`, `order_coupon_details`, `plan_orders` |
| `random-product` route points to a missing method | CONFIRMED | `routes/api.php:122`; `grep -rn "function random_product"` over the whole repo = 0 |
| No `ProductBrand`/banner/top-rated/author/publisher/clearance/most-demanded/deal-of-the-day/search-log code | CONFIRMED | negative greps over `app packages routes database config themes` for `publishing_house, digital_author, product_author, most_demanded, clearance, deal_of_the_day` = 0 files; `orderBy('average_rating` = 0; the only `search_term` hit is an echo field in an admin handler (`DashboardController.php:8055,8097`) |
| WorkDo modules expose no real customer API | CONFIRMED | every `packages/workdo/*/src/routes/api.php` (and `LandingPage/src/Routes/api.php`) is a stub: `auth:api` closure or `auth:sanctum` `fn (Request $request) => $request->user()` (grep listing of all `Route::` lines); `config/auth.php:38-51` defines only guards `web`, `customers`, `deliveryboy`, so `auth:api` has no guard |
| API locale is never set from the `lang` header | CONFIRMED | `bootstrap/app.php:36` appends `SetLocate` to the `web` group only; `setLocale` call sites listed by grep are web/admin paths |
| Reusable class and method names are real | CONFIRMED | `Category` (`Category.php:43,51,111,116`), `Product::ProductPrice` (`Product.php:305`), `Product::instruction_array` (`:571`), `ProductBrand`, `Testimonial::AvregeRating` (`Testimonial.php:39-54`), `FlashSale::saleDiscount` (`FlashSale.php:49`), `ProductVariant::getOriginalPriceAttribute/getFinalPriceAttribute` (`ProductVariant.php:24,41`), `ProductImage` (`ProductImage.php:19-29`), `AppSetting.theme_json_api` (`AppSetting.php:13-19`), `Wishlist`, `ProductAttribute::attributeOptions` (`ProductAttribute.php:51`), `ProductAttributeOption`, `Utility::ProductAttribute` (`Utility.php:2617`), `get_file` (`helper.php:141`), `SetNumber` (`helper.php:129`), `module_is_active` (`helper.php:1277`), `PlanModuleCheck`/`APILog` middleware, `StoreCurrencyConversionService` (`app/Services/StoreCurrencyConversionService.php`, existence only), `HomeController` methods (`:595,642,734,925,1675`), `RecentOrdersController`, `DigitalProductController.php:35` |
| Web alternatives are real and anonymous | CONFIRMED | `routes/customer.php:49` (group `ActiveTheme` + `themelanguage`), `:52,:53,:87,:91,:92,:97`; `HomeController.php:642-732` returns `{product_count,status,html}`; `:925-964` returns `[{name,url}]` |

### S2. Corrections to the matrix text (original text left in place above, except where noted)

**C1. Rows 13 and 36: the earlier error-semantics wording was overstated, and "the endpoint ignores both correctly" was wrong. [C]/[I]**

- The earlier wording claimed a definite runtime outcome for every call. The outcome depends on the store's data [I, framework source not present] (error-handling defect, availability: details withheld from the public repository, D-023). Either way the answer is wrong (flash-sale ids are used as product ids), so `PARTIAL` stays correct. Rows 13 and 36 now carry the corrected wording: "INFERRED: an empty HTTP 200 or an error depending on store data (details withheld, D-023). Wrong id set in both cases."
- "Ignores both correctly" (row 13, Compatibility risks): the handler does use the flash-sale date window (computed in the app timezone, not IST as in `FlashSale.php:52`/`Product.php:325,511`) but ignores `start_time`/`end_time`, the `sale_product` list, and `products.sale_price`. Row 13 now says the endpoint uses neither source correctly.

**C2. Rows 9 and 12 (and the "reusable service" column): `Product::bestseller_guest` (`Product.php:135-153`) is described as "a separate web/theme helper" and "the pattern used by the web theme". It has no caller anywhere. [C]**

- `grep -rIn bestseller_guest` over the repo (excluding `docs/`) returns the definition (`Product.php:135`), the unrelated controller method `ApiController::bestseller_guest` (`:5501`) and its route (`routes/api.php:77`). No view, theme, package or controller calls the model helper.
- Even as a template it is not a sales ranking: it filters `status = 1` (`:137`) and for `$destination == 'web'` uses `inRandomOrder()` (`:142`), otherwise a plain `paginate($per_page)` (`:144`). So "bestseller" has no sales semantics in either the API or the helper; the matrix conclusion for row 12 (no sales ordering, `:5482-5486`) stands, but the helper should be listed as "dead code, `status=1` plus random order, shows the intended filter" rather than as an in-use web pattern.

**C3. Section 6, row `POST {slug}/tranding-category-product[-guest]`: the `-guest` route has its own handler. [C]**

- `routes/api.php:80` maps `tranding-category-product-guest` to `ApiController::tranding_category_product_guest` (`ApiController.php:5561-5580`), a byte-for-byte copy of `tranding_category_product` (`:5540-5559`). The matrix says one handler `tranding_category_product (:5540)`. Row 14 inherits the same simplification. No behavioural difference.

**C4. Line-number and attribution drifts (all minor, claims themselves hold). [C]**

| Where | Matrix cite | Actual |
|---|---|---|
| Row 23 request format | `ApiController.php:4497-4502` | `:4499-4503` (the `product_search` block; function starts `:4492`) |
| Row 2 fallback to product list | `:5718-5726` | guest twin `:5724-5727`; auth twin `:5662-5665` |
| Row 21 unknown product | `:6584-6587` | the product-not-found branch is `:6587-6589`; `:6582-6586` is the unreachable empty-paginator branch (a paginator object is never empty) |
| Row 12 error semantics | `:5495-5499` | `:5494-5498` |
| Section 3.2 | "`Bearer null` and `guest_id=1` (`dio_client.dart` `_headers`)" | `Bearer null` is in `_headers` (`dio_client.dart:64`); `guest_id=1` is appended in repository URL strings and the search body (`search_product_repository.dart:41`, `product_repository.dart:204`), not in `_headers` |
| Row 3 `{list}` | "path segment = brand slug matched with LIKE" | `HomeController.php:607-613`: the segment is matched against categories first (slug or name LIKE), and only if no category matches against brand slug; the same handler also serves `collections/{list}` (`routes/customer.php:91-92`) |

**C5. Severity ranking inside headline 8 and section 3.7. [C]**

- Details withheld from the public repository (D-023).

**C6. Rows 26, 30, 31: reviewer identity. [C] for the code, [I] for the data effect**

- Reviewer identity is resolved against the merchant `users` table (`Testimonial.php:28-31`), a functional mismatch already noted in rows 26 and 30.

### S3. Omissions worth adding to the matrix

**A1. Rows 35, 37, 38 (and the banner row 39): a WorkDo data model with title/image/start time exists and was not mentioned. [C]**

- `Workdo\CountDownTimer` (`packages/workdo/CountDownTimer/src/database/migrations/2024_09_16_101802_create_count_down_timers_table.php:16-24`): per store `title`, `start_date`, `start_time`, `status` (`off` default), `sale_image`, `image`, `theme_layout`, `description`; model `src/app/Models/CountDownTimer.php`. It has no end column. It is admin-web only and plan-gated (`src/routes/web.php:11-16`, `auth` + `PlanModuleCheck:CountDownTimer`); `src/routes/api.php` is a stub. It is the closest existing source for a deal title and banner image (the matrix says "no title/banner/colors" for `FlashSale`, which stays true for `FlashSale` itself). Candidate reusable asset only; no endpoint exposes it. The status of rows 35, 37, 38 (`MISSING`) does not change.

**A2. Rate limit on every catalog call. [C]** `bootstrap/app.php` applies a rate limiter to the whole `api` group (value withheld, D-023). Not in the matrix; relevant to a home screen that fans out several catalog calls plus per-product detail/related/review calls.

**A3. Logging/privacy. [C]/[I] SECURITY_SENSITIVE** Details withheld from the public repository (D-023).

**A4. Cross-cutting product identity mismatch should be stated once in section 3.** Flutter addresses products by slug in rows 21, 26, 27, 28, 30 (`product_details_screen.dart:77-79,83-84,87-92`), while every SS catalog API reads a numeric id (`ApiController.php:4610` `id`, `:4727` `id`, `:4813` `id`, `:6575` `product_id`). No SS API route resolves a slug; the only slug lookup is the web route (`HomeController.php:744`). An adapter must carry the numeric id from list rows (list rows contain both `id` and `slug`: select at `:4556`).

**A5. Query amplification beyond Category (section 3.5/row 1 mention only COUNT queries). [C] code, [I] cost.** Each serialised `Product` evaluates four appended accessors (`Product.php:61`): `in_cart` (`:187-191`), `in_whishlist` (`:177-185`), `final_price` (`:501-505,513`, with a `ProductVariant` and a `FlashSale` query), `category_name` (`:64-67`, lazy relation). Each `Category` row evaluates `total_product` (`Category.php:51-54`) plus two `get_file()` calls (`:65-79`), and `get_file()` itself runs a `User` query and a `Setting` query before the empty-path check (`helper.php:141-146`). Model caching (`Cachable`) may absorb some of it [I]. Page size is 10 (6 for two routes), so lists are bounded; `category` and `category-list` are unpaginated (`ApiController.php:4971-4972,:4472`).

**A6. Row 10 ("no time-window definition of new"). [C] with [U] semantics** `Workdo\ProductBadgeManagement` stores a per-store `badge_settings.newerthan` integer (`src/database/migrations/2024_05_15_061100_create_badge_settings_table.php:23`, `src/app/Models/BadgeSetting.php:24`). The only occurrences in the repository are that migration and the `$fillable` entry, so nothing reads it today and its unit (days?) is UNKNOWN. Mention it as a candidate only.

**A7. Admin catalog reads exist and were not read by the matrix author (section 8) nor by me. [U]** `GET /api/admin/categorylist`, `productlist`, `viewproduct`, `categoryproduct`, `reviewlist`, `createproduct` (`routes/api.php:181-182,251,253,260,299`) are `custom.auth` + `AdminApiLog` and use `resolveOwnedStore` style merchant checks (`DashboardController.php:4800-4830` for the brand pattern). They are a merchant surface, not a customer one.

### S4. Things I tried to refute and could not (safe to rely on)

1. "Guest browsing impossible": no catalog route lacks `custom.auth`; the only routes outside it are the registration and forgot-password entry points (headline 2) and `POST {slug}/` (`base_url`).
2. "No EXISTS_COMPATIBLE row": for every EXISTS_* row at least one of verb (POST vs GET), envelope, pagination keys (`limit`/`offset` ignored, e.g. `ApiController.php:4502,4562,5486,5594`), identifier type (id vs slug) or field set differs.
3. "MISSING" rows: no hidden route in `routes/api.php`, `routes/customer.php`, `routes/web.php` customer part, any module `api.php`, or `Api\DashboardController` customer path covers brands, banners, top-rated, authors/publishers, clearance, most-searching, most-demanded, deal-of-the-day, share-link, counters, order-bound reviews or review images. The WorkDo `ProductReview` model has no attachment or order column (`packages/workdo/ProductReview/src/app/Models/ProductReview.php:14`), and `ReviewReminder.order_reviews` is name/email/rating/description/order_id (`2024_05_08_034246_create_order_reviews_table.php:17-23`), web only.
4. Row 29 (`shippingUri` UNKNOWN): the constant has exactly one occurrence in `lib/` (`app_constants.dart:131`).
5. Row 39: `homepage-banner` section with `homepage-banner-bg-img`, `homepage-banner`, `-title-text`, `-sub-text`, `-btn-text` exists in all three themes' `homepage.json`; `product_banner` falls back to the repo-root `theme_json/product-banner.json` because no theme ships one (`ApiController.php:4938-4948`; `ls themes/*/theme_json` shows no `product-banner.json`).
6. Further catalog-path items: details withheld from the public repository (D-023).

### S5. Residual UNKNOWN (unchanged from section 8, plus)

- [U] Whether the model cache hides the A5 query volume.
- [U] Runtime behaviour of `discount-products` for a store whose product ids collide with flash-sale ids (C1) was traced, not executed.
- [U] Arabic `LIKE`/`REGEXP_REPLACE` behaviour (unchanged).
- [U] Flutter repo commit identity (see the header of this section).
