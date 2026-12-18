<?php

namespace Tests\Unit\Tenancy;

use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P01-E1` RESIDUAL (1), READ HALF — WHY EVERY ONE OF THE 143 READS IS SAFE, PER SITE.
 * =====================================================================================
 *
 * `BareKeyProductResolutionCensusTest` declares the POPULATION: 148 bare-key product and variant
 * resolutions across 28 first-party files, as `file => count`, in both directions. Its own docblock
 * says in capitals that it **does not claim those sites are ownership-checked**, and the row's
 * `Next action` names the remainder: *"the MUTATION half of the per-site classification is done
 * (2026-12-13) and what remains is the READ half"*. The mutation half found FIVE sites and recorded
 * each in prose beside the code. This is the other 143.
 *
 * **WHY A MAP HERE WHEN THE MUTATION HALF CHOSE PROSE.** That bullet's reason was *"rather than a
 * second map a census would have to keep in step"*, and for five sites it is the right call. At 143
 * it inverts: prose at 143 sites is 143 places for a disposition to rot with nothing comparing them,
 * and the row's own `Gap` is *"No structural control — the per-handler census is the only control,
 * and a census is the failure mode this project has repeatedly hit."* A map that is asserted in both
 * directions IS the structural control the Gap asks for; prose is not. The cost is honest and stated:
 * this file must be edited whenever the population moves. That is the same standing cost
 * `ClaudeMdCachableModelClaimTest` imposes on `app/Models/`, and for the same reason.
 *
 * **THE KEY IS `file::method() -> statement`, NEVER A LINE.** `ScansPhpMethods::siteName()` builds it,
 * and both halves carry weight. The METHOD survives any insertion above it — `CLAUDE.md` §3 records a
 * `\Log::warning` that moved 82 lines and was reported as undocumented because *the key* rotted, not
 * the entry. The STATEMENT keeps the precision the line gave for free: `Product::find($this->product_id)`
 * and `Product::find($request->product_id)` are different keys, so rewriting an argument expression
 * into request input moves this map and cannot pass as the same site. A COUNT per key is required
 * because one statement text occurs up to ELEVEN times in a single method, and a bare key would
 * silently collapse eleven sites into one — the same reduction `CLAUDE.md` records a bare method key
 * making to the gateway table.
 *
 * **THE SAFE SET IS ENUMERATED, NOT THE DANGEROUS ONE.** `DISPOSITIONS` is closed. A site whose
 * disposition is not in it fails; a site with no disposition fails; a disposition with no site fails.
 * A list of dangerous spellings is always short by the one nobody thought of (`CLAUDE.md` §3: one
 * census reported one dynamic raw-SQL site where there were fifteen).
 *
 * **WHAT THIS RATCHET CAN BITE ON, AND WHAT RESTS ON A READING.** Stated plainly, because a reader
 * who believes the second group is machine-checked would be wrong:
 *
 *   BITES (a named control is asserted present in the site's own method, or a measured structural
 *   fact is asserted):  `GUARD_FOREIGN_BASKET_REFUSED`, `JUDGED_BY_FOREIGN_LINE_GUARD`,
 *   `BEHIND_FOREIGN_LINE_GUARD`, `CART_ROW_BOUND`, `HANDLER_STORE_PREDICATE`, `SEAM_REFUSES`,
 *   `UNREACHABLE_BRANCH`, `NULL_ONLY_ARGUMENT`, `NO_LIVE_CALLER`, `UNROUTED_DEAD_CODE`,
 *   `WRONG_KEY_SPACE_UNROUTED`, `FACADE_NOT_THE_MODEL`, `OWNED_PRODUCT_BOUND_VARIANT`,
 *   `OWNED_ORDER_LINE_SUPPLIED`.
 *
 *   RESTS ON A READING (the site and its verdict are pinned, the verdict itself is not re-derived):
 *   `SEAM_CALLER_DERIVED`, `ROW_OWN_COLUMN`, `ARGUMENT_OWN_ID`, `CALLER_SET_TRANSIENT`,
 *   `VIEW_ROW_SUPPLIED`, `SESSION_STORE_KEYED`, `RESULT_DISCARDED`, `LABEL_ONLY_NO_DECISION`,
 *   `VARIANT_NAME_ONLY`, `MUTATION_ALREADY_CLASSIFIED`. (`OWNED_ORDER_LINE_SUPPLIED` was in this
 *   group until this file's own review noticed that the single site it names is the one this
 *   change had just FIXED, and that nothing was holding the fix — so it moved up.)
 *   For those the ratchet still earns its place: the KEY carries the argument expression, so the
 *   reading cannot be quietly invalidated by re-pointing the read at request input.
 *
 * **THE INSTRUMENT'S OWN BLIND SPOT, MEASURED WHILE BUILDING THIS.** A first pass looked for the
 * text `->store_id !==` in each method and reported `DiscountStackPolicy::higherPriorityLayersFor()`,
 * `Product::ProductPrice()` and `Product::activeFlashSaleFor()` as having NO predicate. All three
 * refuse on a store mismatch; the first writes `(int) ($product->store_id ?? 0) !== (int) $storeId`,
 * and the `??` sits between the two halves of the spelling the scan was looking for. That is the
 * dangerous-spellings trap arriving inside the tool built to avoid it, which is why `CONTROLS` below
 * names a text that was READ at each site rather than one pattern applied to all of them.
 *
 * @see \Tests\Unit\Tenancy\BareKeyProductResolutionCensusTest  the population this classifies
 * @see \App\Http\Controllers\Concerns\GuardsGatewayReturn::basketHasForeignProduct()
 * @see \App\Support\Commerce\CartLineProduct::provablyForeign()
 */
class BareKeyProductReadClassificationTest extends TestCase
{
    use ScansPhpMethods;
    use StripsSourceComments;

    /** The four spellings, identical to the population census's — a fifth would be a different census. */
    private const SIGNALS = [
        'Product::find(',
        'Product::findOrFail(',
        'ProductVariant::find(',
        'ProductVariant::findOrFail(',
    ];

    /**
     * THE CLOSED VOCABULARY. Anything outside it is UNSAFE by default and fails.
     *
     * @var array<string,string>  disposition => what the reader must be able to check
     */
    private const DISPOSITIONS = [
        'MUTATION_ALREADY_CLASSIFIED' =>
            'classified by the 2026-12-13 mutation half and recorded in prose at the site; not re-judged here',
        'GUARD_FOREIGN_BASKET_REFUSED' =>
            'the enclosing handler asks GuardsGatewayReturn whether the basket names a foreign product and '
            . 'refuses the whole request before these reads',
        'JUDGED_BY_FOREIGN_LINE_GUARD' =>
            'the read is unscoped on purpose and its own result is handed straight to '
            . 'CartLineProduct::provablyForeign(), whose refusal drops the line',
        'BEHIND_FOREIGN_LINE_GUARD' =>
            'reached only for a line that guard admitted, keyed off the store-bound cart row',
        'CART_ROW_BOUND' =>
            'the request ids are validated against a basket row keyed on the principal and the store, and the '
            . 'handler refuses when no such row exists',
        'HANDLER_STORE_PREDICATE' =>
            "the handler compares the row's store_id with a store derived from the principal or the route, and refuses",
        'SEAM_REFUSES' =>
            'a shared seam that resolves the id and answers null on a store mismatch, logging it',
        'SEAM_CALLER_DERIVED' =>
            'a shared seam that authorises nothing by design; every caller was read and derives the id from the '
            . 'principal or the served storefront',
        'OWNED_PRODUCT_BOUND_VARIANT' =>
            'the variant was resolved by (id, product_id) against a product already proved store-owned in the '
            . 'same handler, and this read re-resolves that proven row',
        'OWNED_ORDER_LINE_SUPPLIED' =>
            "the key comes from a line of an order whose own store the route's guard already checked",
        'ROW_OWN_COLUMN' =>
            'the key is a column of the row the method is already on, never request input',
        'ARGUMENT_OWN_ID' =>
            "the key is the id of the model the method was handed, so the read cannot name a different row",
        'CALLER_SET_TRANSIENT' =>
            'the key is a transient attribute a caller set with setAttribute(), never read from the request here',
        'VIEW_ROW_SUPPLIED' =>
            'a display helper whose every call site takes the key from a row the surrounding screen resolved',
        'SESSION_STORE_KEYED' =>
            "the collection is read from a server-side session key that embeds the merchant's own getCurrentStore()",
        'RESULT_DISCARDED' =>
            'the resolved value is assigned and never used, or unconditionally overwritten on the next statement',
        'LABEL_ONLY_NO_DECISION' =>
            'the row supplies only a display or bill string; no money, stock or authorisation decision reads it',
        'VARIANT_NAME_ONLY' =>
            "only the variant's NAME crosses on, into the vendored wholesale engine as `varint`; residual stated",
        'NULL_ONLY_ARGUMENT' =>
            'the only branch that reaches the read constrains its argument to the falsy-zero set, so find() can '
            . 'answer nothing but null — measured, not reasoned',
        'UNREACHABLE_BRANCH' =>
            'the enclosing branch cannot be entered for any value of its predicate — measured, not reasoned',
        'NO_LIVE_CALLER' =>
            'the enclosing method has no live call site in app/, packages/workdo/ or routes/',
        'UNROUTED_DEAD_CODE' =>
            'the enclosing handler has no route and no caller',
        'WRONG_KEY_SPACE_UNROUTED' =>
            'a genuine wrong-key-space read, deliberately NOT fixed because the handler is unrouted and the '
            . 'statement feeds a price; the route absence is ratcheted instead',
        'FACADE_NOT_THE_MODEL' =>
            'the census matched a same-named facade import, not App\\Models\\Product',
    ];

    /**
     * EVERY SITE, with its count and its disposition.
     *
     * @var array<string,array{0:int,1:string}>
     */
    private const CLASSIFICATION = [
        'app/Exports/OrderExport.php::computed() -> return Product::find($order->product_id)?->name ?? \'\';' => [1, 'ROW_OWN_COLUMN'],
        'app/Http/Controllers/AccountProfileController.php::change_refund_cart() -> $product = Product::find($request->product_id);' => [1, 'WRONG_KEY_SPACE_UNROUTED'],
        'app/Http/Controllers/Api/ApiController.php::addtocart() -> $product_stock_data = ProductVariant::find( $product_stock_datas->id );' => [6, 'OWNED_PRODUCT_BOUND_VARIANT'],
        'app/Http/Controllers/Api/ApiController.php::addtocart() -> $product_stock_data = ProductVariant::find($product_stock_datas->id);' => [1, 'OWNED_PRODUCT_BOUND_VARIANT'],
        'app/Http/Controllers/Api/ApiController.php::addtocart() -> $product_stock_datas = ProductVariant::find($request->variant_id);' => [2, 'UNREACHABLE_BRANCH'],
        'app/Http/Controllers/Api/ApiController.php::cart_check() -> $product_data = Product::find($product->product_id);' => [2, 'BEHIND_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $ProductVariant = ProductVariant::find( $value->variant_id );' => [2, 'BEHIND_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $ProductVariant = ProductVariant::find($value->variant_id);' => [5, 'BEHIND_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $product_stock_data = ProductVariant::find( $product_stock_datas->id );' => [4, 'UNREACHABLE_BRANCH'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $product_stock_datas = ProductVariant::find($request->variant_id);' => [8, 'UNREACHABLE_BRANCH'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $ssLineProduct = Product::find($value->product_id);' => [1, 'JUDGED_BY_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::cart_list() -> $ssLineVariant = $ssLineVariantId > 0 ? ProductVariant::find($ssLineVariantId) : null;' => [1, 'JUDGED_BY_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::cart_qty() -> $ProductVariant = ProductVariant::find($request->variant_id);' => [1, 'CART_ROW_BOUND'],
        'app/Http/Controllers/Api/ApiController.php::cart_qty() -> $product = Product::find($request->product_id);' => [2, 'CART_ROW_BOUND'],
        'app/Http/Controllers/Api/ApiController.php::payment_list() -> $products_datas = Product::find($item->product_id);' => [1, 'BEHIND_FOREIGN_LINE_GUARD'],
        'app/Http/Controllers/Api/ApiController.php::place_order() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/Api/ApiController.php::place_order() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/Api/ApiController.php::productOfCartLineStore() -> $product = Product::find($productId);' => [1, 'SEAM_REFUSES'],
        'app/Http/Controllers/Api/ProductPriceExplanationApiController.php::show() -> $product = Product::find($productId);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/AuthorizeNetPaymnetController.php::getOrderPaymentStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/AuthorizeNetPaymnetController.php::getOrderPaymentStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/CartController.php::product_cartlist() -> $ProductVariant = ProductVariant::find($variant_id);' => [1, 'NULL_ONLY_ARGUMENT'],
        'app/Http/Controllers/CartController.php::product_cartlist() -> $product = Product::find($product_id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/CinetPayController.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/CinetPayController.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/CinetPayController.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/EasebuzzController.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/EasebuzzController.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/EasebuzzController.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/KhaltiPaymnetController.php::getOrderPaymentStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/KhaltiPaymnetController.php::getOrderPaymentStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/KhaltiPaymnetController.php::getOrderPaymentStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/NMIPayController.php::getNMIProductStatus() -> $product_data = Product::find($product[\'product_id\']);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/NMIPayController.php::getNMIProductStatus() -> $variant_data = ProductVariant::find($product[\'variant_id\'] ?? null);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/OrderRefundController.php::show() -> $product = Product::find($productRefundId);' => [1, 'OWNED_ORDER_LINE_SUPPLIED'],
        'app/Http/Controllers/PaiementProPaymentController.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaiementProPaymentController.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaiementProPaymentController.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PayUPaymentController.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'UNROUTED_DEAD_CODE'],
        'app/Http/Controllers/PayUPaymentController.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'UNROUTED_DEAD_CODE'],
        'app/Http/Controllers/PayUPaymentController.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'UNROUTED_DEAD_CODE'],
        'app/Http/Controllers/PaymentController.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaymentController.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaymentController.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaymentController.php::whatsapp() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaymentController.php::whatsapp() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PaymentController.php::whatsapp() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Http/Controllers/PosController.php::create() -> $product = Product::find($value[\'product_id\']);' => [1, 'SESSION_STORE_KEYED'],
        'app/Http/Controllers/PosController.php::printView() -> \'tax_id\' => \App\Models\Product::find($value[\'product_id\'] ?? 0)->tax_id ?? null,' => [1, 'SESSION_STORE_KEYED'],
        'app/Http/Controllers/ProductController.php::addToCart() -> $cartProduct = Product::find($id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::attribute_combination_data() -> $product = Product::find($request->id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::attribute_combination_edit() -> $product = Product::find($request->id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::destroy() -> $Product = Product::find($product->id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::file_delete() -> $owner = Product::find($product_img_id->product_id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::price_explanation() -> $product = Product::find($productId);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::product_preview() -> $product = Product::find($productId);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::store() -> $product_update = Product::find($product->id);' => [1, 'MUTATION_ALREADY_CLASSIFIED'],
        'app/Http/Controllers/ProductController.php::update() -> $product_update = Product::find($product->id);' => [2, 'MUTATION_ALREADY_CLASSIFIED'],
        'app/Http/Controllers/ProductController.php::variant_image_destroy() -> $owner = $variant ? Product::find($variant->product_id) : null;' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::variant_image_destroy() -> $variant = ProductVariant::find($request->variant_id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::variant_image_store() -> $owner = $variant ? Product::find($variant->product_id) : null;' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/ProductController.php::variant_image_store() -> $variant = ProductVariant::find($request->variant_id);' => [1, 'HANDLER_STORE_PREDICATE'],
        'app/Http/Controllers/WoocomProductController.php::edit() -> $jsonData = Product::find($id);' => [1, 'FACADE_NOT_THE_MODEL'],
        'app/Http/Controllers/WoocomProductController.php::edit() -> $product = \App\Models\Product::find($original_id);' => [1, 'MUTATION_ALREADY_CLASSIFIED'],
        'app/Http/Controllers/WoocomProductController.php::show() -> $jsonData = Product::find($id);' => [1, 'FACADE_NOT_THE_MODEL'],
        'app/Models/Cart.php::addtocart_cookie() -> $product = Product::find($product_id);' => [1, 'NO_LIVE_CALLER'],
        'app/Models/Cart.php::addtocart_cookie() -> $product_stock_data = ProductVariant::find($variant_id);' => [2, 'NO_LIVE_CALLER'],
        'app/Models/Cart.php::addtocart_cookie() -> $product_stock_datas = ProductVariant::find($variant_id);' => [2, 'NO_LIVE_CALLER'],
        'app/Models/Cart.php::cart_list_cookie() -> $ProductVariant = ProductVariant::find($cart_value->variant_id);' => [11, 'BEHIND_FOREIGN_LINE_GUARD'],
        'app/Models/Cart.php::cart_list_cookie() -> $ssLineProduct = Product::find($cart_value->product_id);' => [1, 'JUDGED_BY_FOREIGN_LINE_GUARD'],
        'app/Models/Cart.php::cart_list_cookie() -> $ssLineVariant = $ssLineVariantId > 0 ? ProductVariant::find($ssLineVariantId) : null;' => [1, 'JUDGED_BY_FOREIGN_LINE_GUARD'],
        'app/Models/Cart.php::cart_qty_cookie() -> $ProductVariant = ProductVariant::find($request->variant_id);' => [1, 'CART_ROW_BOUND'],
        'app/Models/Cart.php::cart_qty_cookie() -> $product = Product::find($request->product_id);' => [2, 'CART_ROW_BOUND'],
        'app/Models/Cart.php::cookie_to_cart() -> $ProductVariant = ProductVariant::find($product->variant_id);' => [1, 'NO_LIVE_CALLER'],
        'app/Models/Cart.php::cookie_to_cart() -> $productss = Product::find($product->product_id);' => [1, 'NO_LIVE_CALLER'],
        'app/Models/Cart.php::productOfStoreForShipping() -> $product = Product::find($productId);' => [1, 'SEAM_REFUSES'],
        'app/Models/Product.php::ProductPrice() -> $product = Product::find($productId);' => [1, 'SEAM_REFUSES'],
        'app/Models/Product.php::activeFlashSaleFor() -> $product = Product::find((int) $productId);' => [1, 'SEAM_REFUSES'],
        'app/Models/Product.php::getOriginalPriceAttribute() -> $ProductStock = ProductVariant::find($variant_id);' => [1, 'CALLER_SET_TRANSIENT'],
        'app/Models/Product.php::productImageDelete() -> $Product = Product::find($product->id);' => [2, 'ARGUMENT_OWN_ID'],
        'app/Models/ProductVariant.php::getDiscountPriceAttribute() -> $Product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/ProductVariant.php::getFinalPriceAttribute() -> $Product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/ProductVariant.php::variantlist() -> $ProductStock = ProductVariant::find($product_variant_id);' => [1, 'VIEW_ROW_SUPPLIED'],
        'app/Models/ProductVariant.php::variantlist() -> $product = Product::find($ProductStock->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Testimonial.php::AvregeRating() -> $Product = Product::find($product_id);' => [1, 'MUTATION_ALREADY_CLASSIFIED'],
        'app/Models/Utility.php::low_stock_threshold() -> $products = Product::find($product->product_id);' => [1, 'RESULT_DISCARDED'],
        'app/Models/Utility.php::out_of_stock() -> $products = Product::find($product->product_id);' => [1, 'RESULT_DISCARDED'],
        'app/Models/Utility.php::sendEmailTemplate() -> $product = Product::find(Crypt::decrypt($order));' => [1, 'RESULT_DISCARDED'],
        'app/Models/Utility.php::variant_low_stock_threshold() -> $products = Product::find($product->product_id);' => [1, 'RESULT_DISCARDED'],
        'app/Models/Utility.php::variant_out_of_stock() -> $products = Product::find($product->product_id);' => [1, 'RESULT_DISCARDED'],
        'app/Models/Wishlist.php::getFinalPriceAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getOriginalPriceAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getProductImageAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getProductNameAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getVariantIdAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getVariantNameAttribute() -> $ProductStock = ProductVariant::find($product->default_variant_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Models/Wishlist.php::getVariantNameAttribute() -> $product = Product::find($this->product_id);' => [1, 'ROW_OWN_COLUMN'],
        'app/Services/Commerce/PriceExplanation.php::explainWholesale() -> $variant = $variantId > 0 ? ProductVariant::find($variantId) : null;' => [1, 'VARIANT_NAME_ONLY'],
        'app/Services/Commerce/PriceExplanation.php::forProduct() -> $product = Product::find($productId);' => [1, 'SEAM_CALLER_DERIVED'],
        'app/Services/PaymentService.php::getProductStatus() -> $datas = Product::find($product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Services/PaymentService.php::getProductStatus() -> $product_data = Product::find($product->product_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Services/PaymentService.php::getProductStatus() -> $variant_data = ProductVariant::find($product->variant_id);' => [1, 'GUARD_FOREIGN_BASKET_REFUSED'],
        'app/Services/PaymentService.php::processBenefit() -> $products = Product::find($request->product[0][\'product_id\']);' => [1, 'LABEL_ONLY_NO_DECISION'],
        'app/Services/PaymentService.php::processSspay() -> $products = Product::find($request->cartlist[\'product_list\'][0]->product_id);' => [1, 'LABEL_ONLY_NO_DECISION'],
        'app/Services/PaymentService.php::processSspay() -> $products = Product::find($request->product[0][\'product_id\']);' => [1, 'LABEL_ONLY_NO_DECISION'],
        'app/Services/PaymentService.php::processToyyibPay() -> $products = Product::find($request->cartlist[\'product_list\'][0]->product_id);' => [1, 'LABEL_ONLY_NO_DECISION'],
        'app/Services/PaymentService.php::processToyyibPay() -> $products = Product::find($request->product[0][\'product_id\']);' => [1, 'LABEL_ONLY_NO_DECISION'],
        'app/Services/ProductMediaReclaimer.php::reclaim() -> $stored = Product::find($product->id);' => [1, 'ARGUMENT_OWN_ID'],
        'app/Support/Commerce/CartLineProduct.php::ofStore() -> $product = Product::find($productId);' => [1, 'SEAM_REFUSES'],
        'app/Support/Commerce/DiscountStackPolicy.php::higherPriorityLayersFor() -> $product = Product::find((int) $productId);' => [1, 'SEAM_REFUSES'],
        'app/Support/Commerce/WholesaleLinePrice.php::line() -> $priced = Product::find($data[\'product_id\'] ?? null);' => [1, 'SEAM_CALLER_DERIVED'],
    ];

    /**
     * The totals per disposition, declared separately so two compensating edits cannot cancel out —
     * the same reason the population census states its TOTAL apart from its map.
     *
     * @var array<string,int>
     */
    private const TOTALS = [
        'ARGUMENT_OWN_ID' => 3,
        'BEHIND_FOREIGN_LINE_GUARD' => 21,
        'CALLER_SET_TRANSIENT' => 1,
        'CART_ROW_BOUND' => 6,
        'FACADE_NOT_THE_MODEL' => 2,
        'GUARD_FOREIGN_BASKET_REFUSED' => 27,
        'HANDLER_STORE_PREDICATE' => 13,
        'JUDGED_BY_FOREIGN_LINE_GUARD' => 4,
        'LABEL_ONLY_NO_DECISION' => 5,
        'MUTATION_ALREADY_CLASSIFIED' => 5,
        'NO_LIVE_CALLER' => 7,
        'NULL_ONLY_ARGUMENT' => 1,
        'OWNED_ORDER_LINE_SUPPLIED' => 1,
        'OWNED_PRODUCT_BOUND_VARIANT' => 7,
        'RESULT_DISCARDED' => 5,
        'ROW_OWN_COLUMN' => 11,
        'SEAM_CALLER_DERIVED' => 2,
        'SEAM_REFUSES' => 6,
        'SESSION_STORE_KEYED' => 2,
        'UNREACHABLE_BRANCH' => 14,
        'UNROUTED_DEAD_CODE' => 3,
        'VARIANT_NAME_ONLY' => 1,
        'VIEW_ROW_SUPPLIED' => 1,
        'WRONG_KEY_SPACE_UNROUTED' => 1,
    ];

    /** The population census's own total, cross-checked here rather than restated.
        148 -> 149 [2026-12-17, PRICE-006]: ProductPriceExplanationApiController::show()'s one
        `Product::find($productId)`, guarded by a principal-derived store_id predicate (the admin
        twin of ProductController::price_explanation(), same HANDLER_STORE_PREDICATE disposition). */
    private const POPULATION = 149;

    /** The mutation half's five, so READ + MUTATION reconciles against the population. */
    private const MUTATION_SITES = 5;

    /**
     * THE CONTROL EACH BITING DISPOSITION DEPENDS ON, as a text that must still be in that method.
     *
     * Read at the site, one entry per method, never one pattern applied to all — see the docblock's
     * note on the `??` that hid three refusals from a single-pattern scan. Deleting a control
     * reddens this and the message names the sites that were resting on it.
     *
     * **WHAT THIS CHECKS IS PRESENCE IN THE METHOD, NOT PRECEDENCE OVER THE SITE, and that is
     * weaker than it sounds — said here rather than left for a reader to discover.** A guard moved
     * BELOW the read it guards would still satisfy this. The ordering was measured separately, by
     * printing the comment-stripped line number of every guard call and every site in the eight
     * gateway controllers: in all eight the guard precedes every site (`PaymentController` 5041 /
     * 6893 before 5100 / 6993, `PaiementPro` 846 before 900, `Khalti` 856 before 876, `Easebuzz`
     * 747 before 803, `CinetPay` 954 before 1009, `NMIPay` 274 before 1713, `AuthorizeNet` 660
     * before 1748, `PayU` 518 before 681). Those numbers are a MEASUREMENT AND NOT A KEY — they are
     * recorded as evidence in prose and nothing here asserts them, because a line citation in an
     * assertion is what `CLAUDE.md` §3 spends a page telling you not to write. Asserting the order
     * properly needs a statement-order walk, which is worth building when a second class of site
     * needs it; today the ordering risk is that somebody MOVES a guard, and a move that is not also
     * a deletion is caught by review rather than by this.
     *
     * @var array<string,list<string>>  `file::method()` => texts required in that method's body
     */
    private const CONTROLS = [
        // GUARD_FOREIGN_BASKET_REFUSED — the gateway and order-write family.
        'app/Http/Controllers/Api/ApiController.php::place_order()' => ['$this->foreignBasketLines('],
        'app/Http/Controllers/AuthorizeNetPaymnetController.php::getOrderPaymentStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/CinetPayController.php::getProductStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/EasebuzzController.php::getProductStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/KhaltiPaymnetController.php::getOrderPaymentStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/NMIPayController.php::getNMIProductStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/PaiementProPaymentController.php::getProductStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/PaymentController.php::getProductStatus()' => ['$this->basketHasForeignProduct('],
        'app/Http/Controllers/PaymentController.php::whatsapp()' => ['$this->basketHasForeignProduct('],
        'app/Services/PaymentService.php::getProductStatus()' => ['$this->basketHasForeignProduct('],

        // JUDGED_BY / BEHIND_FOREIGN_LINE_GUARD — the two basket readers and the two that consume them.
        'app/Http/Controllers/Api/ApiController.php::cart_list()' => [
            'CartLineProduct::provablyForeign(',
            'continue;',
        ],
        'app/Models/Cart.php::cart_list_cookie()' => [
            'CartLineProduct::provablyForeign(',
            'continue;',
        ],
        'app/Http/Controllers/Api/ApiController.php::cart_check()' => ['$this->cart_list($request, $slug)'],
        'app/Http/Controllers/Api/ApiController.php::payment_list()' => [
            'Cart::cart_list_cookie(',
            '$api->cart_list(',
        ],

        // CART_ROW_BOUND — the request ids are judged against a basket row, and no row refuses.
        'app/Http/Controllers/Api/ApiController.php::cart_qty()' => [
            '$this->resolveStoreCustomer(',
            "where('store_id'",
        ],
        'app/Models/Cart.php::cart_qty_cookie()' => [
            'Cart::forGuestCookie($Carts)',
            "where('product_id',\$request->product_id)",
        ],

        // HANDLER_STORE_PREDICATE — the handler's own comparison or shared predicate.
        'app/Http/Controllers/CartController.php::product_cartlist()' => [
            '(int) $product->store_id !== (int) $store->id',
        ],
        'app/Http/Controllers/ProductController.php::addToCart()' => ["where('store_id', \$store->id)"],
        'app/Http/Controllers/ProductController.php::attribute_combination_data()' => ['$this->productIsOutsideCurrentStore('],
        'app/Http/Controllers/ProductController.php::attribute_combination_edit()' => ['$this->productIsOutsideCurrentStore('],
        'app/Http/Controllers/ProductController.php::file_delete()' => ['$this->productIsOutsideCurrentStore('],
        'app/Http/Controllers/ProductController.php::variant_image_store()' => ['$this->productIsOutsideCurrentStore('],
        'app/Http/Controllers/ProductController.php::variant_image_destroy()' => ['$this->productIsOutsideCurrentStore('],
        'app/Http/Controllers/ProductController.php::destroy()' => ['(int) $product->store_id !== (int) $currentStore'],
        'app/Http/Controllers/ProductController.php::product_preview()' => ['(int) $product->store_id !== (int) $currentStore'],
        'app/Http/Controllers/ProductController.php::price_explanation()' => ['(int) $product->store_id !== (int) $currentStore'],

        /*
         * OWNED_ORDER_LINE_SUPPLIED — `GAP-366`'s second half, added after this file's own review
         * found that the one site it had just fixed was the one site with no control entry. The
         * product id comes from an order resolved with an explicit `store_id` predicate, and the
         * variant beside it is asked for with the PARENT and the STORE both in the predicate. All
         * four texts have to stay: dropping the `store_id` narrowing alone would restore exactly
         * the cross-store variant-name disclosure this change closed, and nothing else in the
         * suite would say so.
         */
        /*
         * THE VARIANT PREDICATES ARE ONE CHAIN NEEDLE AND NOT THREE PRESENCE CHECKS, AND THE
         * REASON IS A HOLE AN INDEPENDENT REVIEW FOUND IN THE THREE-CHECK VERSION (2026-12-16).
         * Every needle here is a substring test over a 765-line method body, so three needles
         * written as `->where('product_id', ...)`, `->where('store_id', ...)` and the subject ask
         * only whether those strings occur SOMEWHERE in `show()` — not whether they occur on the
         * SAME statement. `show()` already holds a sibling store predicate,
         * `Product::where('store_id', $orderModel->store_id)` for the exchange catalogue; today it
         * is spelled with `::` and the leading `->` keeps the needles apart by luck. Rewrite that
         * one line as `Product::query()->where('store_id', $orderModel->store_id)` — an ordinary,
         * behaviour-preserving tidy-up — and the store needle would be satisfied by the sibling
         * while the variant lookup's own `store_id` predicate could be DELETED with this ratchet
         * still green. That is this project's central hazard, a control that passes for the wrong
         * reason, arriving inside the control built to prevent it. Spelling the whole chain as one
         * needle closes it: the text can only be satisfied by the variant lookup itself, because
         * no other statement in the method is that statement. Proved by driving both halves —
         * deleting the store predicate from the chain reddens this, and so does deleting it AFTER
         * rewriting the sibling as `Product::query()->where(...)`, which is the case the three
         * separate needles missed.
         */
        'app/Http/Controllers/OrderRefundController.php::show()' => [
            '$this->findOrderInCurrentStore($order[\'id\'])',
            '$this->resolveVariantIdsFromOrder($orderModel)',
            'ProductVariant::where(\'id\', $variantId) ->where(\'product_id\', $product->id) ->where(\'store_id\', $orderModel->store_id) ->first()',
        ],

        // SEAM_REFUSES — each spelled as that seam really writes it.
        'app/Http/Controllers/Api/ApiController.php::productOfCartLineStore()' => ['(int) $product->store_id !== (int) $storeId'],
        'app/Models/Cart.php::productOfStoreForShipping()' => ['(int) $product->store_id !== (int) $storeId'],
        'app/Support/Commerce/CartLineProduct.php::ofStore()' => ['(int) $product->store_id !== (int) $storeId'],
        'app/Support/Commerce/DiscountStackPolicy.php::higherPriorityLayersFor()' => ['(int) ($product->store_id ?? 0) !== (int) $storeId'],
        'app/Models/Product.php::activeFlashSaleFor()' => ['(int) ($product->store_id ?? 0) !== $storeId'],
        'app/Models/Product.php::ProductPrice()' => ['CartLineProduct::provablyForeign('],

        // OWNED_PRODUCT_BOUND_VARIANT — the product proved owned, then the variant paired to it.
        'app/Http/Controllers/Api/ApiController.php::addtocart()' => [
            "where('store_id', \$store->id)",
            "where('product_id',\$request->product_id)",
        ],

        // UNREACHABLE_BRANCH / NULL_ONLY_ARGUMENT — the predicate whose arithmetic the verdict rests on.
        'app/Http/Controllers/CartController.php::product_cartlist()#branch' => [
            'if (!empty($variant_id) || $variant_id != 0)',
        ],
    ];

    /** @return list<string> every `.php` under a repository-relative directory */
    private function phpFilesUnder(string $directory): array
    {
        /* `ScansPhpMethods::repositoryRoot()`, not `dirname(__DIR__, 2)`: that idiom is correct in
           `tests/Support`, where the trait lives, and resolves to `tests/` from here — measured, as
           a red `assertDirectoryExists` on a directory that is plainly there. */
        $root = $this->repositoryRoot() . '/' . $directory;

        $this->assertDirectoryExists($root, 'the caller census names a directory that is not there: ' . $directory);

        $files = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        ) as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php' && ! str_ends_with($entry->getFilename(), '.blade.php')) {
                $files[] = $directory . str_replace('\\', '/', substr($entry->getPathname(), strlen($root)));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return array<string,int>  the measured population, keyed exactly as CLASSIFICATION is
     */
    private function measured(): array
    {
        $sites = [];

        foreach ($this->applicationFiles() as $relative) {
            $source = $this->sourceWithoutComments($relative);

            foreach (explode("\n", $source) as $index => $line) {
                $matched = false;

                foreach (self::SIGNALS as $signal) {
                    if (strpos($line, $signal) !== false) {
                        $matched = true;
                    }
                }

                if (! $matched) {
                    continue;
                }

                $key = $this->siteName($relative, $index + 1, $line);
                $sites[$key] = ($sites[$key] ?? 0) + 1;
            }
        }

        ksort($sites);

        return $sites;
    }

    /**
     * `ScansPhpMethods::methodsIn()` answers a LIST of `{name, body}`; this re-keys it by name.
     * Bodies of same-named methods are joined rather than overwritten, so an overload in a trait
     * cannot silently hide the body the control was read in.
     *
     * @return array<string,string> method name => its body, comments already stripped by the trait
     */
    private function bodies(string $relative): array
    {
        $keyed = [];

        foreach ($this->methodsIn($relative) as $method) {
            $keyed[$method['name']] = ($keyed[$method['name']] ?? '') . $method['body'];
        }

        return $keyed;
    }

    public function test_every_site_in_the_population_carries_exactly_one_declared_disposition(): void
    {
        $declared = [];

        foreach (self::CLASSIFICATION as $key => [$count, $disposition]) {
            $declared[$key] = $count;
        }

        ksort($declared);

        $this->assertSame($declared, $this->measured(),
            "P01-E1 residual (1), READ half. The per-site map no longer matches the code.\n\n"
            . "IF YOU ADDED A READ: declare it here with a disposition from DISPOSITIONS, and if that\n"
            . "disposition names a control, add the control's text to CONTROLS. A site with no disposition\n"
            . "is UNSAFE by default — that is the whole point of enumerating the safe set.\n"
            . "IF YOU CHANGED AN ARGUMENT EXPRESSION: the statement is part of the key on purpose. Re-pointing\n"
            . "a read at `\$request->...` moves this map, because the reading that classified it no longer\n"
            . "holds. Re-read the site; do not re-point the key.\n"
            . "IF YOU REMOVED ONE: delete its row in the same change.");
    }

    public function test_no_site_is_classified_outside_the_closed_vocabulary(): void
    {
        foreach (self::CLASSIFICATION as $key => [$count, $disposition]) {
            $this->assertArrayHasKey($disposition, self::DISPOSITIONS,
                "`$key` is classified `$disposition`, which is not in the closed vocabulary. A new reason for "
                . 'a read to be safe is a new entry in DISPOSITIONS with a sentence saying what the reader can '
                . 'check — never a free-text label, which is how a safe set stops being one.');

            $this->assertGreaterThan(0, $count, "`$key` declares a non-positive count.");
        }

        $used = array_unique(array_column(array_values(self::CLASSIFICATION), 1));
        sort($used);
        $vocabulary = array_keys(self::DISPOSITIONS);
        sort($vocabulary);

        $this->assertSame($vocabulary, $used,
            'The vocabulary and the dispositions actually used have diverged. An unused disposition is a '
            . 'reason nothing rests on any more: delete it, so the list stays a record of what was really '
            . 'read rather than a menu.');
    }

    public function test_the_read_half_and_the_mutation_half_reconcile_against_the_population(): void
    {
        $perDisposition = [];

        foreach (self::CLASSIFICATION as [$count, $disposition]) {
            $perDisposition[$disposition] = ($perDisposition[$disposition] ?? 0) + $count;
        }

        ksort($perDisposition);
        $declared = self::TOTALS;
        ksort($declared);

        $this->assertSame($declared, $perDisposition,
            'The per-disposition totals disagree with the map. They are declared separately so that two '
            . 'compensating edits in different files cannot leave the map wrong and the sum right.');

        $this->assertSame(self::POPULATION, array_sum(self::TOTALS),
            'The classification no longer covers the whole declared population.');

        $this->assertSame(self::MUTATION_SITES, self::TOTALS['MUTATION_ALREADY_CLASSIFIED'],
            'The mutation half classified exactly five sites (P01-E1, 2026-12-13: ProductController::store(), '
            . "::update() twice, WoocomProductController::edit()'s FQN read and Testimonial::AvregeRating()). "
            . 'If a sixth mutation has appeared, it belongs to that half and its bullet, not to this map.');

        $this->assertSame(144, self::POPULATION - self::MUTATION_SITES,
            'The READ half is 144 sites. If the population has moved, re-measure it rather than adjusting '
            . 'this subtraction.');
    }

    public function test_the_population_total_agrees_with_the_population_census(): void
    {
        // A CROSS-CHECK, not a restatement: this measures the tree, the other census measures the tree,
        // and the two instruments must agree. CLAUDE.md §3's rule is that arithmetic over a quoted base
        // is not a measurement — so this re-measures rather than reading the other class's constant.
        $this->assertSame(self::POPULATION, array_sum($this->measured()),
            'The measured population is no longer ' . self::POPULATION . ' sites. BareKeyProductResolutionCensusTest '
            . 'declares the same number as file => count; both must move in the same change, and if only one '
            . 'has, the other is the one to believe until re-measured.');
    }

    public function test_every_control_a_disposition_rests_on_is_still_present_in_its_own_method(): void
    {
        foreach (self::CONTROLS as $site => $required) {
            [$relative, $method] = explode('::', explode('#', $site)[0], 2);
            $method = rtrim($method, '()');

            $bodies = $this->bodies($relative);

            $this->assertArrayHasKey($method, $bodies,
                "CONTROLS names `$site`, and `$relative` has no method `$method` any more. A control whose "
                . 'method was renamed is a control nothing checks: re-read the site and re-key it.');

            $dependents = [];

            foreach (self::CLASSIFICATION as $key => [$count, $disposition]) {
                if (str_starts_with($key, $relative . '::' . $method . '() ->')) {
                    $dependents[] = $disposition . ' x' . $count . '  ' . $key;
                }
            }

            /*
             * THE BODY IS WHITESPACE-NORMALISED, AND SO IS EVERY NEEDLE, so that a control may be
             * written as the CHAIN it really is rather than as the separable fragments it happens
             * to be split across lines as. Without this a multi-line statement can only be pinned
             * one `->where()` at a time, and a per-fragment pin asks whether the text occurs
             * somewhere in the method rather than whether it occurs on the statement the
             * disposition rests on — see the `OrderRefundController::show()` entry above for the
             * hole that opened. Collapsing runs of whitespace on BOTH sides leaves every
             * single-line needle matching exactly as before (they contain no whitespace runs to
             * collapse) and makes a chain needle expressible at all.
             */
            $normalisedBody = (string) preg_replace('/\s+/', ' ', $bodies[$method]);

            foreach ($required as $text) {
                $text = (string) preg_replace('/\s+/', ' ', $text);

                /*
                 * `assertTrue(str_contains(...))` rather than `assertStringContainsString`, measured:
                 * the latter puts the whole 765-line method body in the diff and PHPUnit then prints
                 * that INSTEAD of the message below, so the sites resting on the control never reach
                 * the reader. A refusal that does not name its reason is this project's own rule
                 * arriving in a test's output.
                 */
                $this->assertTrue(str_contains($normalisedBody, $text),
                    "THE CONTROL IS GONE FROM `$relative::$method()`.\n\n"
                    . "Missing: " . $text . "\n\n"
                    . "These sites were classified safe BECAUSE of it:\n  "
                    . implode("\n  ", $dependents) . "\n\n"
                    . 'Either the control moved — re-key CONTROLS to the text it is written as now — or it was '
                    . 'deleted, in which case those sites are unclassified and `Product`/`ProductVariant` add no '
                    . 'tenant predicate for any principal to fall back on.');
            }
        }
    }

    public function test_the_two_unreachable_branches_are_unreachable_by_arithmetic_and_not_by_assumption(): void
    {
        /*
         * FOURTEEN of the 143 sit in a branch that cannot be entered, and that is a claim about PHP's
         * comparison rules rather than about this codebase — so it is measured here over the column's
         * whole domain plus the shapes a request can carry.
         *
         * (a) `if (!empty($v) || $v != 0) { ... } else { ← here, requiring $v == 1 }`
         *     The else needs `empty($v) && $v == 0`; the body then needs `$v == 1`. No value satisfies
         *     both, because `empty($v)` is `$v == false` and `false != 1`.
         * (b) the same else, reached with `$v` constrained to the falsy-zero set, feeding `find($v)`.
         */
        $domain = [0, 1, 0.0, 1.0, '0', '1', '', null, false, true, [], '00', '0.0', 'abc', '1abc', -1, '-0', '01'];

        $entersElse = [];

        foreach ($domain as $value) {
            if (! ((! empty($value)) || ($value != 0))) {
                $entersElse[] = $value;
            }
        }

        $this->assertNotSame([], $entersElse,
            'PREMISE: no value enters the else at all, so the measurement below would be vacuously true and '
            . 'would stop being evidence for anything.');

        foreach ($entersElse as $value) {
            $this->assertNotSame(1, $value == 1 ? 1 : 0,
                'A value both enters the `else` of `!empty($v) || $v != 0` AND satisfies the `$v == 1` the '
                . 'block then requires, so the twelve ApiController::cart_list() sites and the two in '
                . '::addtocart() are reachable after all. Re-classify them before this is merged: they read '
                . '`$request->variant_id` with no predicate.');

            $this->assertSame(0, (int) (is_array($value) ? 0 : $value),
                'A value reaching the SizeGuideline arm of CartController::product_cartlist() casts to a '
                . 'non-zero integer, so `ProductVariant::find($variant_id)` there can name a real row and '
                . 'NULL_ONLY_ARGUMENT is wrong. There are no rows with id 0, which is what that disposition '
                . 'rests on.');
        }
    }

    public function test_the_handlers_declared_unrouted_really_have_no_route(): void
    {
        /*
         * THREE sites are classified UNROUTED_DEAD_CODE and ONE WRONG_KEY_SPACE_UNROUTED — the second
         * being a real wrong-key-space read that is deliberately NOT fixed. Both verdicts are worth
         * exactly as much as the route absence, so the absence is asserted rather than described.
         *
         * `AccountProfileController::change_refund_cart()` reads
         * `ProductVariant::where('id', $product->id)` — a VARIANT looked up by a PRODUCT id, the same
         * wrong key space `OrderRefundController::show()` was corrected for — and the result feeds
         * `$final_price`. Routing it makes that live on a price, which is why this case exists.
         */
        $actions = [];

        foreach (app('router')->getRoutes() as $route) {
            $actions[] = (string) $route->getActionName();
        }

        $this->assertNotSame([], $actions,
            'PREMISE: the router resolved no routes at all, so the absences below prove nothing.');

        $this->assertContains('App\Http\Controllers\AccountProfileController@index', $actions,
            'PREMISE: AccountProfileController is not routed at all, so finding one of its methods unrouted '
            . 'says nothing about that method. A probe that credits none of a known surface should be '
            . 'suspected on that alone.');

        foreach ([
            'App\Http\Controllers\AccountProfileController@change_refund_cart',
            'App\Http\Controllers\PayUPaymentController@getProductStatus',
        ] as $handler) {
            $this->assertNotContains($handler, $actions,
                "`$handler` IS NOW ROUTED, and this classification said it was not.\n\n"
                . 'For change_refund_cart that means a variant is now resolved by a product id on a path that '
                . "computes a price, with no store predicate on either read. For PayU's handler it means an "
                . 'unguarded order writer with six unimported classes is reachable. Neither is a test to '
                . 'adjust: fix the handler, or do not route it.');
        }
    }

    public function test_the_methods_declared_to_have_no_live_caller_still_have_none(): void
    {
        /*
         * SEVEN sites sit in two `Cart` methods with no caller anywhere in first-party code — which is
         * the whole of their safety, since `Cart::addtocart_cookie()` takes `product_id` from a client
         * cookie with no store predicate at all. Two first-party docblocks already call it a dead
         * writer; this asserts it. The search strips comments, because those very docblocks name it.
         */
        $needles = ['addtocart_cookie', 'cookie_to_cart'];
        $callers = [];

        /*
         * ALL THREE ROOTS, because the disposition's own sentence says all three and an earlier
         * draft of this case searched `app/` alone -- a test whose docblock claims more than it
         * checks, which is the shape this project calls an exemption wearing a measurement's
         * costume. `packages/workdo/` is vendored and this lane may not edit it, but a vendored
         * caller would make the method live just as surely as a first-party one; `FrequentlyProduct`
         * declares its OWN `addtocart_cookie`, which the `Cart::` prefix correctly does not match.
         */
        $roots = array_merge(
            $this->applicationFiles(),
            $this->phpFilesUnder('routes'),
            $this->phpFilesUnder('packages/workdo')
        );

        $considered = 0;

        foreach ($roots as $relative) {
            if ($relative === 'app/Models/Cart.php') {
                continue;
            }

            /*
             * A RAW PRE-FILTER, AND IT IS SOUND RATHER THAN A SHORTCUT. Stripping comments can only
             * REMOVE matches, never add one, so a file whose raw bytes do not contain `Cart::` at
             * all cannot contain `Cart::addtocart_cookie` after stripping either. It also avoids a
             * measured obstacle: `packages/workdo/` holds at least one `.php` file that is entirely
             * comment, and `sourceWithoutComments()` refuses an empty strip by design -- it is
             * guarding against a stripper that eats a file, which is the right default and the
             * wrong thing to trip over here.
             */
            $raw = (string) file_get_contents($this->repositoryRoot() . '/' . $relative);

            if (strpos($raw, 'Cart::') === false) {
                continue;
            }

            $considered++;
            $source = $this->sourceWithoutComments($relative);

            foreach ($needles as $needle) {
                if (strpos($source, 'Cart::' . $needle) !== false) {
                    $callers[] = $relative . ' -> ' . $needle;
                }
            }
        }

        $this->assertGreaterThan(20, $considered,
            'PREMISE: fewer than 20 files anywhere name `Cart::` at all, so the absence below is the '
            . 'pre-filter failing rather than these two methods being uncalled. Measured: ' . $considered . '.');

        $this->assertGreaterThan(2000, count($roots),
            'PREMISE: fewer than 2,000 PHP files were walked across app/, routes/ and '
            . 'packages/workdo/, so the absence below is the walk failing rather than the methods '
            . 'being uncalled. Measured: ' . count($roots) . '.');

        $this->assertSame([], $callers,
            "A `Cart` method classified NO_LIVE_CALLER now has one:\n  " . implode("\n  ", $callers) . "\n\n"
            . '`addtocart_cookie()` resolves `Product::find($product_id)` and two variants with NO store '
            . 'predicate in the method, from values a client cookie carries. `cookie_to_cart()` is the same '
            . 'shape on the login-time merge. Giving either a caller needs the product derived from the '
            . 'slug-resolved store first.');
    }

    public function test_the_two_woocommerce_sites_really_are_the_facade_and_not_the_model(): void
    {
        /*
         * `WoocomProductController` imports `Codexshaper\WooCommerce\Facades\Product`, so two of its three
         * census sites are REST calls to WooCommerce and resolve no local row at all. The third writes the
         * fully-qualified `\App\Models\Product::find()` and IS a catalogue read — it belongs to the mutation
         * half. The population census counts all three correctly AS TEXT; this records which is which, so a
         * reader does not go looking for a tenant predicate on a facade call.
         */
        $source = $this->sourceWithoutComments('app/Http/Controllers/WoocomProductController.php');

        $this->assertStringContainsString('use Codexshaper\WooCommerce\Facades\Product;', $source,
            'The WooCommerce facade import is gone from WoocomProductController, so `Product::find($id)` in '
            . '`show()` and `edit()` now resolves `App\Models\Product` — a real cross-tenant catalogue read '
            . 'on an id from the request. Re-classify both sites; they are no longer FACADE_NOT_THE_MODEL.');

        $this->assertTrue(class_exists('Codexshaper\WooCommerce\Facades\Product'),
            'PREMISE: the WooCommerce facade class does not exist, so the import above resolves to nothing '
            . 'and the two sites cannot be what this case says they are.');
    }

    public function test_the_premise_that_makes_this_classification_necessary_still_holds(): void
    {
        // If `Product` were ever scoped, every disposition here would be belt-and-braces rather than the
        // only control — and the P01-E1 decision that declined to scope it would have been reversed. The
        // population census asserts the same premise; both say so rather than going quietly out of date.
        $scoped = array_map(
            static fn (string $class): string => ltrim($class, '\\'),
            config('tenancy.scoped_models', [])
        );

        $this->assertNotContains(\App\Models\Product::class, $scoped,
            '`Product` is now in scoped_models — the P01-E1 decision has been reversed. This classification '
            . 'was written on the premise that it is not, so re-read it rather than editing this line.');

        $this->assertNotContains(\App\Models\ProductVariant::class, $scoped,
            '`ProductVariant` is now in scoped_models. Every variant disposition here was written on the '
            . 'premise that it is not: "scoping the product does not scope the variant" is this '
            . "requirement's own wording, and the variant half was always the unscoped one.");
    }
}
