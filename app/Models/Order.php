<?php

namespace App\Models;

use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use App\Events\OrderPaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Order extends Model
{
    use HasFactory, Cachable;

    protected $fillable = [
        /* E13 requirement D. Without the $fillable entry Laravel silently discards the value --
           the mistake this very array already records for `created_by`. */
        'replaced_order_id',
        'product_order_id',
        'order_date',
        'customer_id',
        'is_guest',
        'product_json',
        'product_id',
        'product_price',
        'coupon_price',
        'delivery_price',
        
                'currency_code',
                'currency_symbol',
        'tax_price',
        'final_price',
        'return_price',
        'payment_comment',
        'payment_type',
        'payment_status',
        'product_order_status',
        'lottery_code',
        'delivery_id',
        'delivery_comment',
        'delivered_status',
        'delivery_date',
        'return_status',
        'return_date',
        'cancel_date',
        'reward_points',
        'additional_note',
        'deliveryboy_id',
        'store_id',
        'order_source',   // P2-04-11. REQUIRED here: both `Order::create([...])` writers pass
                          // it by key, and Laravel silently DISCARDS an unfillable key -- the
                          // exact trap `created_by` fell into below.
        'created_by',   // orders.created_by added by the schema work; without this
                        // entry Laravel silently discards the value that
                        // OrderController.php:161 passes to Order::create().

    ];

    /**
     * P2-04-11 / WS E8 -- THE `order_source` VOCABULARY: which path created this order.
     *
     * Recorded BY THE WRITER, never inferred afterwards. Three columns look as though they
     * already answer this and none of them does -- `payment_type` is a payment method and is
     * written through the translator by POS, `created_by` is NULL for every row older than
     * 2026-10-12 and for two of the three merchant paths, and `is_guest` answers a different
     * question. The migration's docblock carries that measurement in full.
     *
     * THERE IS DELIBERATELY NO `SOURCE_UNKNOWN`. An order with no source has NULL, and NULL is
     * the ABSENCE of a record, not a fourth category: it means the order predates the column.
     * Giving that absence a name would let it be stored, compared and filtered as though
     * somebody had established it, which is the fabrication the owner's approval forbids.
     */
    public const SOURCE_POS = 'pos';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_STOREFRONT = 'storefront';

    /**
     * `DATA-007` — A HISTORICAL ORDER CARRIED IN FROM ANOTHER SYSTEM.
     *
     * «عدم احتساب الطلبات التاريخية كمبيعات جديدة.» *Historical orders must NOT count as new
     * sales.* A row with this source is a RECORD of a sale that already happened somewhere else,
     * so it belongs in the merchant's order history and must never enter a sales figure as demand
     * the store just received.
     *
     * It is a member of the vocabulary like any other -- filterable, labelled, visible -- and it
     * is in `NON_SALE_SOURCES`, which is where the money rule reads it from. The provenance exists
     * BEFORE any importer does, deliberately: the `order_source` migration records why an
     * unstamped writer silently claims a provenance nobody established, and the same argument says
     * a figure that cannot exclude an import must not be handed one to count.
     */
    public const SOURCE_IMPORT = 'import';

    /**
     * `ORD-007` — THE TWO CHANNELS THE PLAN NAMES AND THE COLUMN COULD NOT TELL APART.
     *
     * Plan text, verbatim from `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md` §04-C:
     *
     *     ORD-007  الطلبات اليدوية من الهاتف والدردشة ونقطة البيع.
     *              MANUAL ORDERS from THE PHONE, CHAT and POINT OF SALE
     *
     * Three channels are named and the vocabulary held two. Point of sale was always separate
     * (`PosController` writes `SOURCE_POS`), but a phone order and a chat order both landed on
     * `manual` — so a merchant could see that an order was typed and never which conversation it
     * came out of. In this market that is not a cosmetic distinction: chat commerce is a primary
     * channel, and "how many of these came from WhatsApp rather than a phone call" is a question
     * about where to put staff.
     *
     * ADDITIVE AND SAFE BY CONSTRUCTION. Every reader of this column already reads it THROUGH
     * `SOURCES` or `orderSourceLabel()` — the DataTable's filter ("a value added to `Order::SOURCES`
     * cannot become filterable in one place and not the other"), `TableFilterMemory`'s receipt, and
     * both analytics `groupBy('order_source')` figures, which name an unrecognised key as an
     * absence WITH ITS REASON. So two new values propagate to all of them, and the one place that
     * needed a decision rather than a constant is the badge variant.
     */
    public const SOURCE_PHONE = 'phone';
    public const SOURCE_CHAT = 'chat';

    /**
     * `CHAN-004` / `P04-CH-01` — AN ORDER THAT WAS PLACED ON A SALES CHANNEL AND IMPORTED HERE.
     *
     * Plan text, §04-G's fourth obligation: *«استيراد الطلبات الخارجية دون تكرار»* — importing
     * external orders without duplication. Written only by `ChannelOrderImporter::writeOrder()`,
     * from a payload a channel supplied, after the order has been claimed in
     * `channel_order_imports`.
     *
     * **IT IS A SALE, AND IT IS NOT `SOURCE_IMPORT`.** The two look alike and the money rule
     * treats them as opposites, so the distinction is the whole reason this value exists rather
     * than reusing that one:
     *
     *   `import` is a HISTORICAL order carried in from a system the merchant used BEFORE. The sale
     *   already happened somewhere else, possibly years ago, and `DATA-007` says it must never
     *   enter a sales figure as demand the store just received. It is in `NON_SALE_SOURCES`.
     *   `channel` is a LIVE order the store received through one of its own selling surfaces, minutes
     *   ago, for goods this store is about to pick and ship and whose stock this import decrements.
     *   A shopper bought from this merchant on Shopify instead of on their storefront, and the
     *   channel is the counter it came over. **Excluding it from revenue would delete real trade
     *   from the merchant's own sales figures**, which is the error `SALE_SOURCES`' docblock warns
     *   runs the other way round — and it would get worse the better the channel sells.
     *
     * So the test for this partition is not "did the platform observe the checkout" but "is this
     * demand the store just received". It is, which is also why it is NOT in `MANUAL_CHANNELS`: a
     * merchant typing an order must not be able to claim it arrived from a channel, for the same
     * reason the manual form may not post `storefront` or `pos`.
     *
     * WHICH channel is NOT in this column, deliberately. One value answers "which path created
     * this order", and the channel's identity, its shop and the external order's own id live on the
     * `channel_order_imports` row that links to this order — a per-channel breakdown reads them
     * from there rather than from a vocabulary that would have to grow by one value per provider.
     */
    public const SOURCE_CHANNEL = 'channel';

    /** The whole vocabulary, in the order the filter offers it. */
    public const SOURCES = [
        self::SOURCE_POS,
        self::SOURCE_MANUAL,
        self::SOURCE_PHONE,
        self::SOURCE_CHAT,
        self::SOURCE_STOREFRONT,
        self::SOURCE_CHANNEL,
        self::SOURCE_IMPORT,
    ];

    /**
     * THE PARTITION THAT CARRIES THE MONEY RULE: which sources are sales, and which are not.
     *
     * `DATA-007`. Every member of `SOURCES` is in exactly one of these two lists, and
     * `SalesFiguresExcludeOrdersThatAreNotNewSalesTest` asserts that partition rather than either
     * list's contents -- so a vocabulary widened without deciding whether the new value is a sale
     * fails a test instead of silently moving a money figure. `Phase 04 has "channels" in scope`,
     * which is the migration's own reason for expecting the vocabulary to grow.
     *
     * NULL IS IN NEITHER LIST AND IS A SALE. `order_source` is NULL on every row written before
     * the column existed; the migration is explicit that NULL is the ABSENCE of a record rather
     * than a fourth category. Excluding it would erase the platform's whole pre-column sales
     * history, which is a far larger error than the one this partition prevents.
     */
    public const SALE_SOURCES = [
        self::SOURCE_POS,
        self::SOURCE_MANUAL,
        /* `ORD-007` x `DATA-007`, classified in the merge that brought the two rules together
           (2026-12-05) and classified DELIBERATELY, because the partition ratchet in
           `HistoricalOrderImportSalesExclusionTest` refuses a source that is in neither set.
           A phone order and a chat order ARE new sales: a merchant took an order from a customer
           who had not bought yet, which is demand this store just received. They are new SPELLINGS
           of what this column previously recorded as `manual`, not a new kind of row, and that is
           the whole argument -- an order that used to count must not stop counting because the
           merchant can now say which conversation it came out of.
           NO SALES FIGURE MOVES EITHER WAY, AND THAT WAS MEASURED, NOT ASSUMED. `onlyNewSales()`
           is written as `orWhereNotIn(NON_SALE_SOURCES)` rather than as `whereIn(SALE_SOURCES)`,
           so an unclassified source is COUNTED, and nothing queries this constant at all -- its
           two readers are `@see` references. The fail-safe runs the right way round: a source
           somebody forgets to classify keeps appearing in revenue instead of silently vanishing
           from it, and the ratchet is what makes the omission visible rather than the money. */
        self::SOURCE_PHONE,
        self::SOURCE_CHAT,
        self::SOURCE_STOREFRONT,
        /* `CHAN-004`, classified deliberately rather than by omission -- and the fail-safe would
           have counted it anyway, which is exactly why the decision is written down instead of
           left to the default. An order placed on a sales channel is demand this store just
           received: the goods are picked here, the stock is decremented here and the shopper is
           this merchant's customer. The channel is the counter it came over, not a different
           shop's sale. It is the ONE place `SOURCE_IMPORT`'s neighbour reading would be wrong:
           see that constant's docblock for the historical-versus-live argument in full. */
        self::SOURCE_CHANNEL,
    ];

    /** @see self::SALE_SOURCES */
    public const NON_SALE_SOURCES = [
        self::SOURCE_IMPORT,
    ];

    /**
     * `ORD-007` — WHAT A MERCHANT TYPING AN ORDER MAY CLAIM IT CAME FROM.
     *
     * **A STRICT SUBSET OF `SOURCES`, AND THAT IS THE WHOLE POINT.** `storefront` and `pos` are
     * written by their own paths — `PaymentService`, the gateway return handlers, `PosController` —
     * and each of those writes is a record of something the platform OBSERVED. Letting the manual
     * form post either would let a merchant label a typed order as a shopper's own checkout or as
     * a till sale, which is a fabrication of provenance in the one column built to answer
     * "which path created this order". `order_source`'s own docblock makes the same argument about
     * NULL: an absence must not become a category somebody can store.
     *
     * `manual` stays FIRST and stays the default, so a merchant who does not answer records what
     * they recorded before this existed: a typed order, channel unstated. That is honest, and it
     * is why this is not a required field.
     */
    public const MANUAL_CHANNELS = [
        self::SOURCE_MANUAL,
        self::SOURCE_PHONE,
        self::SOURCE_CHAT,
    ];

    /**
     * The merchant-facing name of a source, or NULL when the order carries none.
     *
     * NULL IN, NULL OUT -- and every caller must render that absence as an absence. Returning a
     * label here for an unrecorded source is the one thing this method must not do: the list
     * and the detail page both have a test asserting that a legacy order is not presented as a
     * storefront order, and this `default` arm is what those tests are really pinning.
     */
    public static function orderSourceLabel($source): ?string
    {
        return match ((string) $source) {
            self::SOURCE_POS => __('Point of sale'),
            self::SOURCE_MANUAL => __('Entered manually'),
            /* `ORD-007`: the merchant's own words for the two conversations. "Taken by phone" and
               "Taken in chat" rather than "Phone" and "Chat", because the cell sits beside
               "Entered manually" and the parallel reading is what makes the three a set. */
            self::SOURCE_PHONE => __('Taken by phone'),
            self::SOURCE_CHAT => __('Taken in chat'),
            self::SOURCE_STOREFRONT => __('Storefront'),
            /* `CHAN-004`. "Sales channel" rather than a provider's name, because this column holds
               one value for every channel -- the provider is on the import row. Reading as a
               SURFACE puts it beside "Storefront" and "Point of sale", which is the set a merchant
               is comparing when they ask where their orders come from. */
            self::SOURCE_CHANNEL => __('Sales channel'),
            /* `DATA-007`. Named as what it is, so a merchant reading the list or the channel
               breakdown can see that these rows are history rather than this period's demand --
               which is also why it is not called a channel. */
            self::SOURCE_IMPORT => __('Imported history'),
            default => null,
        };
    }

    /**
     * NOT IN `$appends`, DELIBERATELY. Everything in `$appends` is serialised into every API
     * response that returns an Order, so appending this would widen the Flutter and Lynomia
     * payloads for every order in both repositories. The accessor exists for the two Blade
     * surfaces that ask for it by name; the wire format stays byte-identical.
     */
    public function getOrderSourceLabelAttribute(): ?string
    {
        return self::orderSourceLabel($this->order_source);
    }

    /**
     * Attribute casts.
     *
     * This model had NO $casts block at all, so the PHP type of every money
     * attribute depended on the database driver: pdo_mysql hands a FLOAT column
     * back as a float on one configuration and as a numeric STRING on another,
     * and sqlite differs again. The same arithmetic therefore behaved
     * differently per environment, and `$order->final_price + 0` could be
     * string concatenation's cousin rather than addition. Casting makes reads
     * and writes consistent in PHP regardless of driver.
     *
     * DELIBERATELY `float`, NOT `decimal:4`, AND THIS IS NOT AN OVERSIGHT.
     * These six columns are float columns today and converting them to
     * DECIMAL(18,4) is gated on the owner (the DECIMAL-vs-minor-units decision,
     * GATE G). A `decimal:4` cast would ALSO change these fields from JSON
     * number to JSON STRING for every API consumer, which is the one genuine
     * API-contract change in the programme: it has to be announced and the
     * Flutter release carrying the matching `double.tryParse` coercions has to
     * reach the store FIRST. So the casts here keep the current wire types
     * exactly and only remove the driver-dependent ambiguity. The `decimal:4`
     * switch belongs in the same commit as the column conversion migration,
     * which is Agent 2's file and the owner's decision.
     */
    protected $casts = [
        'product_price' => 'float',
        'coupon_price' => 'float',
        'delivery_price' => 'float',
        'tax_price' => 'float',
        'final_price' => 'float',
        'return_price' => 'float',
        'reward_points' => 'float',
    ];

    protected $appends = [
        'demo_field',
        'delivered_status_string',
        /*
         * F154. `delivered_status_string` is built with `__()` (:194-201), and the admin API
         * never runs `SetLocate`, so it reaches the Flutter app in the APPLICATION DEFAULT
         * language rather than the merchant's. These two sit beside it and change nothing about
         * it: a stable key a consumer can branch on, and a label in the merchant's own language.
         */
        'order_status_key',
        'order_status_label',
        'delivered_image',
        'order_id_string',
        // `return_date` stood here: a real column an accessor shadowed. See the note below.
        'delivery_date',
        'user_name'
    ];

    public function getDemoFieldAttribute()
    {
        return 'demo_field';
    }
    protected static function booted()
    {
        static::creating(function ($order) {
            $storeId = $order->store_id ?? (function_exists('getCurrentStore') ? getCurrentStore() : null);

            // P5-R14: the chain that lived here is `OrderCurrencyStamp`, unchanged, so that the two
            // storefront writers which used to stamp their own -- and stamped the SYMBOL as the
            // code -- read the same answer this hook gives. (Kept to the old block's line count:
            // a security-log inventory pins sites further down this file by line number.)
            if (empty($order->currency_code)) {
                $order->currency_code = \App\Support\Money\OrderCurrencyStamp::codeFor($storeId);
            }

            if (empty($order->currency_symbol)) {
                $order->currency_symbol = \App\Support\Money\OrderCurrencyStamp::symbolFor($storeId);
            }
        });
    }

    public function getDeliveredImageAttribute()
    {
        $return = '';
        if (!empty($this->delivery_id)) {
            $Shipping = \App\Support\Shipping\OrderShippingMethod::shippingClassForStore($this->delivery_id, $this->store_id); // P04-RET-01 RESIDUAL (Owner Decision 10's prerequisite clause): the thirteenth reader of `delivery_id`, and the one the sweep that closed the twelve writers and the two API readers left behind. `Shipping::find()` has NO predicate -- `Shipping` is absent from `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()` short-circuits for every principal -- and it reads the WRONG TABLE, since `orders.delivery_id` is a `shipping_methods` id (`shippingClassForStore()`'s docblock measured both halves at `14f514dcf`). MEASURED TODAY, and it is why this is a residual rather than a finding: `shippings` declares NO `image_path` column (`2023_12_19_054936_create_shippings_table` has id/name/description/slug/store_id/timestamps) and `Shipping` appends nothing, so `$Shipping->image_path` was ALWAYS null and this accessor ALWAYS answered `''` -- a cross-tenant read whose result was discarded, which is exactly the shape that becomes a disclosure the day somebody adds the column. `$this->store_id` is the ORDER's own column and never a request value. Kept to ONE LINE so no `Order.php:<n>` citation moves; pinned by `DeliveredImageIsScopedToTheOrdersStoreTest`.
            $return = !empty($Shipping->image_path) ? $Shipping->image_path : '';
        }
        return $return;
    }



/**
     * F154. A STABLE IDENTIFIER for the fulfilment status, derived from the INTEGER.
     *
     * `delivered_status_string` is a display string in whatever locale the server happened to be
     * in; this is the thing a consumer should branch on. Never translated, never renamed.
     *
     * @return string
     */
    public function getOrderStatusKeyAttribute()
    {
        return \App\Support\Api\OrderStatusContract::key(
            $this->delivered_status === null ? null : (int) $this->delivered_status
        );
    }

    /**
     * F154. The display string in the MERCHANT'S language, resolved without touching the
     * application locale -- a `setLocale` here would leak into every field serialised after it.
     *
     * @return string
     */
    public function getOrderStatusLabelAttribute()
    {
        return \App\Support\Api\OrderStatusContract::label(
            $this->delivered_status === null ? null : (int) $this->delivered_status,
            \App\Support\Api\OrderStatusContract::localeForRequest()
        );
    }

    public function getDeliveredStatusStringAttribute()
{
    $status = $this->delivered_status;
    $return = __('Pending');

    if ($status == 0) $return = __('Pending');
    if ($status == 1) $return = __('Delivered');
    if ($status == 2) $return = __('Cancel');
    if ($status == 4) $return = __('Confirmed');
    if ($status == 5) $return = __('Picked Up');
    if ($status == 6) $return = __('Shipped');

    if ($status == 3) {
        if ($this->return_status == 1) $return = __('Return request processing');
        if ($this->return_status == 2) $return = __('Return');
        if ($this->return_status == 3) $return = __('Return cancelled');
    }

    return $return;
}






    public function getDeliveredStatusStringAttribute_backup()
    {
        $order = Order::find($this->id);
        $return = __('Pending');
        if (!empty($order)) {
            if ($order->delivered_status == 0) {
                $return = __('Pending');
            }
            if ($order->delivered_status == 1) {
                $return = __('Delivered');
            }
            if ($order->delivered_status == 2) {
                $return = __('Cancel');
            }
            if ($order->delivered_status == 4) {
                $return = __('Comfirmed');
            }
            if ($order->delivered_status == 5) {
                $return = __('Picked Up');
            }
            if ($order->delivered_status == 6) {
                $return = __('Shipped');
            }

            if ($order->delivered_status == 3 && $order->return_status == 1) {
                $return = __('Return request processing');
            }
            if ($order->delivered_status == 3 && $order->return_status == 2) {
                $return = __('Return');
            }
            if ($order->delivered_status == 3 && $order->return_status == 3) {
                $return = __('Return cancelled');
            }
        }

        return $return;
    }


public function getFormattedFinalPriceAttribute()
{
    return order_currency_format_with_sym($this->final_price, $this->id);
}

public function getFormattedSubTotalAttribute()
{
    return order_currency_format_with_sym($this->product_price, $this->id);
}

    public function getOrderIdStringAttribute()
    {
        return '#' . $this->attributes['product_order_id'];
    }

    /*
     * `getReturnDateAttribute()` STOOD HERE AND SHADOWED A STAMPED COLUMN. Removed 2026-12-05. The full
     * account, and every measurement behind it, is in
     * `tests/Feature/Commerce/ReturnDateIsTheStampedColumnTest`.
     *
     * `orders.return_date` is a real column, stamped by the three sites that record a return: this
     * model's `order_status_change()` `return` arm, `Api\DashboardController`'s status door and
     * `Api\DeliverySyriaOrderController`'s courier push. An accessor wins over a column --
     * `transformModelValue()` asks `hasGetMutator()` before casts, and `attributesToArray()` applies it
     * over the column's own value -- so the stamp landed in the database and nothing could read it
     * back.
     *
     * It answered the ORDER DATE instead: `Shipping::find($this->delivery_id)` reads the wrong table
     * and is unscoped, `return_order_dutation` is created by no migration anywhere so `null * 2` made
     * both branches `delivery_date + 0 days`, and both were gated on a FUTURE check a returned order
     * always fails -- leaving its initialiser. That is what the shopper's *"Returned on"* line, the
     * merchant's *"Return :"* badge, the order board and the Flutter app all printed.
     *
     * The return WINDOW it expressed was never built -- no table carries a return-duration column -- so
     * it is escalated as an owner decision, not invented here; if built it belongs in its OWN accessor.
     * This column is deliberately NOT cast: casting would send the Flutter app an ISO-8601 datetime
     * where its three order models declare `String? returnDate` and expect `Y-m-d`.
     */

    public function getDeliveryDateAttribute()
    {
        $return = null;
        $status = $this->attributes['delivered_status'];

        if ($status == '1') {
            $return =  $this->attributes['delivery_date'];
        }

        return $return;
    }
    public function getUserNameAttribute()
    {
        if ($this->is_guest == 1) {
            return 'Guest';
        }
        
        $customer = $this->CustomerData;
        if ($customer) {
            $name = trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? ''));
            
            return !empty($name) ? $name : ($customer->name ?? $customer->email ?? 'Unknown Customer');
        }
        
        return 'Deleted Customer';
    }

    // **********************************************

    public static $discount_types = [
        '' => 'Select Option',
        'percentage' => 'Percentage',
        'flat' => 'Flat'
    ];

    public function UserData()
    {
        return $this->hasOne(
            User::class,
            'id',
            'user_id'
        );
    }

    /**
     * A money figure as `orders.product_json` RECORDS it, as a float `SetNumber()` can format.
     *
     * THE DEFECT THIS EXISTS FOR, measured rather than reasoned. `SetNumber()`'s string branch is
     * `preg_match('/\d+/', $number, $m); $number = (float) $m[0];` -- the FIRST RUN OF DIGITS and
     * nothing else:
     *
     *     SetNumber(57.5)       -> "57.50"   a float is fine
     *     SetNumber('57.50')    -> "57.00"   the cents are gone
     *     SetNumber('0.99')     -> "0.00"    anything under one unit becomes nothing
     *     SetNumber('-5.00')    -> "5.00"    the SIGN FLIPS: a credit becomes a charge
     *     SetNumber('1,234.56') -> "1.00"    a grouped figure collapses to its first digit
     *
     * And every line in `product_json` carries STRINGS: both cart readers write `final_price` and
     * `total_orignal_price` through `SetNumber()` / `number_format()` before `json_encode()` stores
     * them, so the method below used to read a 2-decimal string back and hand it to `SetNumber()` a
     * SECOND time. A 57.50 line was reported as 57.00 and a 0.99 line as 0.00 -- on the payload the
     * Flutter admin app and the shopper's own order screen both read.
     * `OrderDetailMoneyPrecisionTest` drives all four arms and the no-regression direction.
     *
     * WHY THE HELPER IS NOT `SetNumber()` ITSELF. That function has 210 call sites in `app/` and 45
     * more inside vendored `packages/workdo/`, and its string branch presumably exists for some
     * caller that hands it a currency-prefixed value. Repairing it would change money formatting
     * everywhere at once, which is a material financial change and belongs to an owner-level review
     * rather than to the slice that found this. What is repaired is the read path measured above.
     *
     * THE COMMA IS STRIPPED BEFORE THE CAST, which a bare `(float)` would not do: `(float)
     * '1,234.56'` is `1.0` in PHP. No current writer groups a stored figure -- `SetNumber()` itself
     * strips the separator -- so this guards a shape that is not reachable today rather than one
     * that is, and it costs one `str_replace`.
     */
    private static function recordedAmount($value): float
    {
        if (is_string($value)) {
            $value = str_replace(',', '', trim($value));
        }

        return is_numeric($value) ? (float) $value : 0.0;
    }

    public static function order_detail($order_id = 0)
    {
        $order = Order::find($order_id);
        
        if (!empty($order)) {
            $store_id = !empty($order) ? $order->store_id : getCurrentStore();

            // ✅ التعديل 1: جلب لقطة العملة (Snapshot) المحفوظة مع هذا الطلب تحديداً
            $orderCurrencyCode = $order->currency_code ?? 'USD';
            $orderCurrencySymbol = $order->currency_symbol ?? '$';

            $order_array = [];
            $products = json_decode($order->product_json, true);

            if (!empty($products)) {
                if (isset($products['id']) || isset($products['product_id'])) {
                    $products = [$products];
                }
                foreach ($products as $key => $product) {
                    $qty = $product['qty'] ?? ($product['quantity'] ?? 1);
                    $productId = $product['product_id'] ?? ($product['id'] ?? null);

                    if ($order->payment_type == 'POS') {
                        $products[$key] = [
                            "product_id" => $productId,
                            "image" => $product['image'] ?? ($product['cover_image_url'] ?? null),
                            "name" => $product['name'] ?? null,
                            "orignal_price" => $product['orignal_price'] ?? ($product['price'] ?? 0),
                            "total_orignal_price" => SetNumber(self::recordedAmount($product['total_orignal_price'] ?? (($product['price'] ?? 0) * $qty))),
                            "final_price" => SetNumber(self::recordedAmount($product['final_price'] ?? $product['sale_price'] ?? $product['price'] ?? 0)),
                            "quantity" => $qty,
                            "variant_id" => $product['variant_id'] ?? null,
                            "variant_name" => $product['variant_name'] ?? null,
                            "return" => $product['return'] ?? false,
                        ];
                    } else {
                        $products[$key] = [
                            "product_id" => $productId,
                            "image" => $product['image'] ?? ($product['cover_image_url'] ?? null),
                            "name" => $product['name'] ?? null,
                            "orignal_price" => $product['orignal_price'] ?? ($product['price'] ?? 0),
                            "total_orignal_price" => SetNumber(self::recordedAmount($product['total_orignal_price'] ?? (($product['price'] ?? 0) * $qty))),
                            "final_price" => SetNumber(self::recordedAmount($product['final_price'] ?? $product['sale_price'] ?? $product['price'] ?? 0)),
                            "qty" => $qty,
                            "variant_id" => $product['variant_id'] ?? null,
                            "variant_name" => $product['variant_name'] ?? null,
                            "return" => $product['return'] ?? false,
                        ];
                        if (isset($product['sale_price'])) {
                            $products[$key]['sale_price'] = SetNumber(self::recordedAmount($product["sale_price"] ?? 0));
                        }
                    }

                    /*
                     * `J62` / `PRD-005` clause (ii). WHAT THE LINE WAS BOUGHT AS SURVIVES THIS
                     * REBUILD -- and it did not, which is the whole of the defect.
                     *
                     * Both branches above REPLACE the line with a fixed list of keys, so every
                     * key `orders.product_json` carries and this list does not name is dropped
                     * here. `BundleOrderLine::KEY` is written onto the basket line by the cart
                     * readers and copied verbatim into `product_json` by the checkout block, and
                     * the two order screens render it through
                     * `BundleOrderLine::sentence($item, $order['product'])` -- which means they
                     * were asking this array for a key it had just discarded, and both screens
                     * printed NOTHING for every bundle ever bought. Silent in both directions: a
                     * line with no bundle is also unmarked, so the screens looked correct.
                     *
                     * MEASURED by `BundleAndComplementPurchaseJourneyTest`, which drives a real
                     * purchase to a real `orders` row and then opens both screens; no handler
                     * test could see it, because the views were only ever rendered from a slice
                     * that had not been through this method.
                     *
                     * SET ONLY WHEN THE LINE HAS ONE, so an order written before this feature --
                     * every order on any live installation -- comes out of here byte-identical to
                     * before, including the Flutter admin app's `order-detail` payload. An
                     * unconditional `=> null` would add a key to every line of every order.
                     */
                    if (isset($product[\App\Support\Commerce\BundleOrderLine::KEY])) {
                        $products[$key][\App\Support\Commerce\BundleOrderLine::KEY]
                            = $product[\App\Support\Commerce\BundleOrderLine::KEY];
                    }

                    /*
                     * `PRD-003` / `PRD-004` AND `INV-006`. TWO MORE KEYS THAT DID NOT SURVIVE THIS
                     * REBUILD, AND ONE OF THEM WAS ALREADY SHIPPED AND ALREADY DEAD.
                     * =====================================================================
                     *
                     * Same mechanism as the bundle key above: both branches REPLACE the line with
                     * a fixed list of keys, so anything `orders.product_json` carries and that
                     * list does not name is dropped here, silently and in both directions.
                     *
                     * `customisation` is this slice's — what the shopper asked the store to MAKE,
                     * written onto the basket line by the two cart readers
                     * (`App\Support\Catalogue\CartCustomisationLine`) and read back by
                     * `App\Support\Catalogue\CustomisationOrderLine` on both order screens.
                     * Measured by `PersonalisedPurchaseJourneyTest`, which drives a real purchase
                     * and then opens the merchant's screen: without this limb the engraving is in
                     * the `orders` row and absent from the page that tells the merchant what to
                     * engrave.
                     *
                     * `availability` IS NOT THIS SLICE'S AND IS THE MORE SERIOUS OF THE TWO. It
                     * was added by `INV-006` so the merchant can see a line that was sold beyond
                     * available stock, and it has TWO readers on the merchant side —
                     * `order/view.blade.php`'s backorder badge, through
                     * `SaleAvailability::lineWasBackorder($item)`, and
                     * `App\Support\Orders\PackingSlip::forLines($order['product'], …)`, which the
                     * packing slip and the packing list both render. Both are fed from THIS array,
                     * and the key was never carried, so **every backordered line has printed as an
                     * ordinary one on the merchant's screen, on the packing slip and on the
                     * packing list since that feature shipped**. The failure is invisible to a
                     * status assertion and to a view test rendered from a hand-built slice: a line
                     * that is not a backorder is also unmarked, so the screens looked correct.
                     * `PersonalisedPurchaseJourneyTest::test_a_backordered_line_is_marked_on_the_merchants_order_screen()`
                     * is the regression, and it drives a real oversold purchase rather than this
                     * array.
                     *
                     * SET ONLY WHEN THE LINE HAS THEM, for the reason the bundle note above gives:
                     * an unconditional `=> null` would add a key to every line of every order,
                     * including the Flutter admin app's `order-detail` payload.
                     */
                    foreach ([
                        \App\Support\Catalogue\CustomisationOrderLine::KEY,
                        'availability',
                        'availability_note',
                        /* `INV-006` (i): the promised restock date the cart readers wrote onto a
                           backorder line, read back on the order screen and packing documents by
                           `SaleAvailability::lineBackorderPromise()`. Set only when the line has it,
                           so an order placed before this feature comes out byte-identical. */
                        \App\Support\Commerce\SaleAvailability::PROMISED_KEY,
                    ] as $ssCarriedLineKey) {
                        if (isset($product[$ssCarriedLineKey])) {
                            $products[$key][$ssCarriedLineKey] = $product[$ssCarriedLineKey];
                        }
                    }
                }
            }

            $order_array['id'] = $order->id;
            /*
             * P2-04-6. THE ORDER'S OWN STORE, which the detail view needs and could not get.
             *
             * `order/view.blade.php` looks each line item's product up to decide whether to
             * offer a download, and `Product` registers no `StoreScope` and is absent from
             * `config/tenancy.php`'s `scoped_models` -- so that lookup needs an explicit store
             * predicate. It cannot use the CALLER's store: `OrderController::order_view()`
             * passes `getStoreById(getCurrentStore())`, and the platform operator legitimately
             * opens another store's order (the operator limb is first in both
             * `mayUseOrderScreen()` and `OrderDocumentAccessGuard`), so scoping to the caller
             * would blank the line items for exactly the principal the guard admits.
             */
            $order_array['store_id'] = $order->store_id;
            $order_array['is_guest'] = $order->is_guest;
            $order_array['order_id'] = '#' . $order->product_order_id;
            $order_array['delivery_date'] = $order->delivery_date;
            $order_array['order_reward_point'] = $order->reward_points;
            $order_array['return_price'] = $order->return_price;
            $order_array['return_status_message'] = $order->return_status_message;
            $order_array['return_date'] = $order->return_date;
            $order_array['payment_comment'] = $order->payment_comment;
            $order_array['additional_note'] = $order->additional_note;
            $order_array['order_status_text'] = __('Pending');
            $order_array['order_status'] = $order->delivered_status;
            $order_array['order_status_message'] = '';
            $order_array['payment_status'] = $order->payment_status;
            $order_array['payment_receipt'] = $order->payment_receipt ?? null;
            $order_array['deliveryboy_id'] = $order->deliveryboy_id;
            $order_array['delivery_id'] = $order->delivery_id;

            $shippingMethod = null;
            if (!empty($order->delivery_id)) {
                $shippingMethod = ShippingMethod::query()
                    ->where('id', $order->delivery_id)
                    ->where('store_id', $order->store_id)
                    ->first();
            }
            $order_array['shipping_method'] = $shippingMethod?->method_name;

            /*
             * `P04-RET-02` -- THE RETURN WINDOW THAT APPLIES TO THIS ORDER. Owner Decision 10.
             *
             * *"Expose the policy consistently through the storefront, merchant interface and
             * Flutter where applicable."* This method is read by the merchant's own order screen
             * AND by `Api\DashboardController::ViewOrder`, which is what the shipped Flutter admin
             * app calls -- so putting the answer here is what makes the two consistent by
             * construction rather than by two copies of the same arithmetic.
             *
             * ADDITIVE AND NULL-SAFE. Five new keys, no key removed, no key's type changed. Until
             * an owner runs the migration `ReturnWindowPolicy::available()` is false and all five
             * are null / `policy_not_recorded`, which is exactly what they are for an order placed
             * before this change. The shipped app ignores a key it does not declare, so this is
             * invisible to the current release and readable by the next;
             * `OrderDetailCarriesTheReturnWindowTest` is the Contract test.
             *
             * `$order` IS THE MODEL, so the policy reader takes `delivery_date` from the raw
             * attribute bag itself -- `getDeliveryDateAttribute()` suppresses that column for any
             * status but delivered, which would blank the window on exactly the returned orders
             * whose window is being argued about.
             */
            $ssReturnWindow = \App\Services\ReturnWindowPolicy::forOrder($order);
            $order_array['return_window_state'] = $ssReturnWindow['state'];
            $order_array['return_window_days'] = $ssReturnWindow['window_days'];
            $order_array['return_window_closes_on'] = $ssReturnWindow['closes_on'];
            $order_array['return_window_days_left'] = $ssReturnWindow['days_left'];
            $order_array['return_window_open'] = $ssReturnWindow['open'];

            /*
             * `INV-008` -- THE PARCELS THE SHOPPER CAN SEE. Owner ruling, 2026-12-05.
             *
             * *"Support order-line quantities and partial fulfilment."* `INV-008` delivered the
             * merchant's recording workflow and the admin API's own `shipment*` keys; MEASURED
             * before this block, the storefront had NONE -- so a shopper whose order was shipped in
             * two parcels was told only the single `orders.delivered_status` label, which cannot
             * express "part of it is on its way".
             *
             * Placed beside the return-window keys for the reason that block gives: this method is
             * read by the merchant screen, by `Api\DashboardController::ViewOrder` (the shipped
             * Flutter admin app) AND by `Api\ApiController::order_detail` (the storefront API), so
             * one answer here is what makes the surfaces agree by construction.
             *
             * EVERY KEY IS PREFIXED `customer_shipment`, which is load-bearing rather than tidy:
             * `ViewOrder` merges `ShipmentPayload::forOrder()` OVER this array, so a key of the same
             * name would be silently replaced by the merchant's committed-basis figure.
             * `ShopperShipments`' header has the worked example of why the two counts differ.
             *
             * ADDITIVE AND NULL-SAFE: seven new keys, no key removed, no key's type changed, empty and
             * zero with the migrations absent. `OrderDetailCarriesTheShopperShipmentsTest` is the
             * Contract test, in `OrderDetailCarriesTheReturnWindowTest`'s shape.
             */
            $order_array += \App\Support\Orders\ShopperShipments::payloadFor($order);

            if ($order->payment_type == 'POS') {
                $order_array['tax_price'] = $order->tax_price;
                $order_array['coupon_price'] = $order->coupon_price;
            }

            if ($order->delivered_status == 0) $order_array['order_status_text'] = __('Pending');
            if ($order->delivered_status == 4) $order_array['order_status_text'] = __('Comfirmed');
            if ($order->delivered_status == 5) $order_array['order_status_text'] = __('Picked Up');
            if ($order->delivered_status == 6) $order_array['order_status_text'] = __('Shipped');
            if ($order->delivered_status == 1) $order_array['order_status_text'] = __('Delivered');
            /*
             * F29. STATUSES 7 AND 8 FELL THROUGH AND THE API TOLD THE APP THEY WERE "PENDING".
             *
             * `order_status_text` is initialised to `__('Pending')` at :357 and the chain above
             * covers 0, 1, 2, 3, 4, 5 and 6. `orders.delivered_status` holds NINE values, so 7
             * (Partially Paid, a payment state) and 8 (Pre Order, an order type) kept the
             * default -- and the shipped app renders that string. A merchant who had taken a
             * part payment, and a customer who had pre-ordered, were both shown "Pending".
             *
             * THE NAMES ARE THE WEB'S OWN, not new ones. `OrderDataTable:191-192` renders exactly
             * `__('Partially Paid')` and `__('Pre Order')` for the same two constants, so this
             * makes the API agree with the panel rather than inventing a third vocabulary --
             * which is the drift P2-04-4 found between the dashboard and the order list and
             * fixed by giving both one source.
             *
             * NO BUSINESS RULE CHANGES AND NO CONTRACT BREAKS. `order_status` still carries the
             * numeric 7 or 8 exactly as before, so any client that switches on the number is
             * unaffected; only the human-readable string stops being wrong. Nothing here decides
             * what a status MEANS or when it may change -- the owner's approval of F29 was
             * explicitly for display and translation, not for the status rules.
             */
            if ($order->delivered_status == \App\Http\Controllers\HomeController::ORDER_STATUS_PARTIALLY_PAID) {
                $order_array['order_status_text'] = __('Partially Paid');
            }
            if ($order->delivered_status == \App\Http\Controllers\HomeController::ORDER_STATUS_PRE_ORDER) {
                $order_array['order_status_text'] = __('Pre Order');
            }

            /*
             * F154. TWO ADDITIVE FIELDS, beside `order_status_text` and changing nothing about it.
             *
             * The admin API never runs `SetLocate` -- measured from the booted kernel: the `web`
             * group carries it, the `api` group has two middleware and neither is it -- so every
             * `__()` above resolves in the APPLICATION DEFAULT language, not the merchant's. An
             * Arabic merchant read `Pending` on an otherwise Arabic screen.
             *
             * Adding SetLocate to the API group would have fixed that by changing the language of
             * existing fields for every consumer at once, and a census of the Flutter client found
             * five places comparing `payment_status` to the English literal `'paid'`. That field
             * is safe only because it is written as a plain literal and never through `__()`
             * (:650) -- luck, not design.
             *
             * So `order_status_text` KEEPS ITS EXACT VALUE, including the host's `Comfirmed`
             * misspelling that `tests/Feature/ApiContract/OrderStatusTextTest` pins, and these
             * two carry the contract a consumer should have had:
             *
             *     order_status_key    stable, derived from the INTEGER, never translated
             *     order_status_label  the display string, in the merchant's own language
             */
            $order_array += \App\Support\Api\OrderStatusContract::fields(
                $order->delivered_status === null ? null : (int) $order->delivered_status
            );
            if ($order->delivered_status == 2) {
                $order_array['order_status_text'] = __('Cancel');
                $order_array['order_status_message'] = __('Your order has been canced.');
            }
            if ($order->delivered_status == 3 && $order->return_status == 1) {
                $order_array['order_status_text'] = __('Return request processing');
                $order_array['order_status_message'] = __('Your order return request has been sent.');
            }
            if ($order->delivered_status == 3 && $order->return_status == 2) {
                $order_array['order_status_text'] = __('Return');
                $order_array['order_status_message'] = __('Your order has been returnd.');
            }
            if ($order->delivered_status == 3 && $order->return_status == 3) {
                $order_array['order_status_text'] = __('Return cancelled');
                $order_array['order_status_message'] = __('Your order return request has been cancelled.');
                $order_array['order_tracking'] = '';
            }
            
            if (module_is_active('PartialPayments')) {
                $value = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageOrderStatusValue($order_array,$order);
                $order_array['order_status_text'] = $value['order_status_text'] ?? '';
            }
            if ($order->delivered_status == 8 && module_is_active('PreOrder')) {
                $value = \Workdo\PreOrder\app\Models\PreOrder::ManageOrderStatusValue($order_array,$order);
                $order_array['order_status_text'] = $value['order_status_text'] ?? '';
            }
            
            $order_array['coupon_price'] = $order->coupon_price;
            $order_array['product'] = $products;
            $order_array['is_review'] = 0;

            // ✅ التعديل 2: إضافة كود ورمز العملة للمصفوفة النهائية لاستخدامها في الواجهة
            $order_array['currency_code'] = $orderCurrencyCode;
            $order_array['currency_symbol'] = $orderCurrencySymbol;

            if ($order->payment_type != 'POS') {
                $OrderBillingDetail = OrderBillingDetail::where('order_id', $order_id)->first();
                $bi_f_name = !empty($OrderBillingDetail->first_name) ? $OrderBillingDetail->first_name : '';
                $bi_l_name = !empty($OrderBillingDetail->last_name) ? $OrderBillingDetail->last_name : '';
                $order_array['billing_informations']['name'] = $bi_f_name . ' ' . $bi_l_name;
                $order_array['billing_informations']['address'] = !empty($OrderBillingDetail->address) ? $OrderBillingDetail->address : '';
                $order_array['billing_informations']['state'] = !empty($OrderBillingDetail->BillingState->name) ? $OrderBillingDetail->BillingState->name : '';
                $order_array['billing_informations']['country'] = !empty($OrderBillingDetail->BillingCountry->name) ? $OrderBillingDetail->BillingCountry->name : '';
                $order_array['billing_informations']['city'] = !empty($OrderBillingDetail->BillingCity->name) ? $OrderBillingDetail->BillingCity->name : '';
                $order_array['billing_informations']['post_code'] = !empty($OrderBillingDetail->postcode) ? $OrderBillingDetail->postcode : '';
                $order_array['billing_informations']['email'] = !empty($OrderBillingDetail->email) ? $OrderBillingDetail->email : '';
                $order_array['billing_informations']['phone'] = !empty($OrderBillingDetail->telephone) ? $OrderBillingDetail->telephone : '';

                $order_array['delivery_informations']['name'] = $bi_f_name . ' ' . $bi_l_name;
                $order_array['delivery_informations']['address'] = !empty($OrderBillingDetail->delivery_address) ? $OrderBillingDetail->delivery_address : '';
                $order_array['delivery_informations']['state'] = !empty($OrderBillingDetail->DeliveryState->name) ? $OrderBillingDetail->DeliveryState->name : '';
                $order_array['delivery_informations']['country'] = !empty($OrderBillingDetail->DeliveryCountry->name) ? $OrderBillingDetail->DeliveryCountry->name : '';
                $order_array['delivery_informations']['city'] = !empty($OrderBillingDetail->DeliveryCity->name) ? $OrderBillingDetail->DeliveryCity->name : '';
                $order_array['delivery_informations']['post_code'] = !empty($OrderBillingDetail->delivery_postcode) ? $OrderBillingDetail->delivery_postcode : '';
                $order_array['delivery_informations']['email'] = !empty($OrderBillingDetail->email) ? $OrderBillingDetail->email : '';
                $order_array['delivery_informations']['phone'] = !empty($OrderBillingDetail->telephone) ? $OrderBillingDetail->telephone : '';

            } else {
                $customer = Customer::where('id', $order->customer_id)->first();
                if ($customer) {
                    $customerAddress = DeliveryAddress::where('customer_id', $customer->id)->first();
                }
                if (!$customer) {
                    $order_array['billing_informations']['name'] = __('Walk-in Customer');
                    $order_array['delivery_informations']['name'] = __('Walk-in Customer');
                } else {
                    $order_array['billing_informations']['name'] = $customer->first_name . ' ' . $customer->last_name;
                    $order_array['delivery_informations']['name'] = $customer->first_name . ' ' . $customer->last_name;
                }

                $order_array['billing_informations']['address'] = !empty($customerAddress) ? $customerAddress->address : '-';
                $order_array['billing_informations']['state'] = !empty($customerAddress->state_name) ? $customerAddress->state_name : '-';
                $order_array['billing_informations']['country'] = !empty($customerAddress->country_name) ? $customerAddress->country_name : '';
                $order_array['billing_informations']['city'] = !empty($customerAddress->city_name) ? $customerAddress->city_name : '-';
                $order_array['billing_informations']['post_code'] = !empty($customerAddress->postcode) ? $customerAddress->postcode : '-';
                $order_array['billing_informations']['email'] = !empty($customer->email) ? $customer->email : '-';
                $order_array['billing_informations']['phone'] = !empty($customer->mobile) ? $customer->mobile : '-';

                $order_array['delivery_informations']['address'] = !empty($customerAddress) ? $customerAddress->address : '-';
                $order_array['delivery_informations']['state'] = !empty($customerAddress->state_name) ? $customerAddress->state_name : '-';
                $order_array['delivery_informations']['country'] = !empty($customerAddress->country_name) ? $customerAddress->country_name : '';
                $order_array['delivery_informations']['city'] = !empty($customerAddress->city_name) ? $customerAddress->city_name : '-';
                $order_array['delivery_informations']['post_code'] = !empty($customerAddress->postcode) ? $customerAddress->postcode : '-';
                $order_array['delivery_informations']['email'] = !empty($customer->email) ? $customer->email : '-';
                $order_array['delivery_informations']['phone'] = !empty($customer->mobile) ? $customer->mobile : '-';
            }
            
            $payment_data = Utility::payment_data($order->payment_type, $store_id);
            $order_array['paymnet_type'] = $payment_data['name'];
            $order_array['paymnet'] = !empty($payment_data['image']) ? $payment_data['image'] : Storage::url('uploads/payment/cod.png');
            $order_array['delivery'] = !empty($order->delivered_image) ? $order->delivered_image  : Storage::url('uploads/delivery.png');
            $order_array['delivered_charge'] = SetNumber($order->delivery_price);
            
            // Coupon
            $OrderCouponDetail = OrderCouponDetail::where('order_id', $order_id)->first();
            $order_array['coupon_info'] = null;
            if (!empty($OrderCouponDetail)) {
                $CURRENCY = Utility::GetValueByName('CURRENCY', $store_id);
                $CURRENCY_NAME = Utility::GetValueByName('CURRENCY_NAME', $store_id);

                /*
                 * `P01-C2` -- THE PRINTED COUPON FIGURE, WHICH DISAGREED WITH THE CHARGED ONE IN
                 * TWO DIFFERENT DIRECTIONS DEPENDING ON WHICH CHECKOUT WROTE THE ROW.
                 * =========================================================================
                 *
                 * MEASURED 2026-12-05 through `POST {slug}/process-order` -> `POST {slug}/order-khalti`
                 * with one 100.00 product x2, 10% tax, 25.00 delivery and a 10% coupon. The server
                 * charged 223.00, having taken **22.00** off, and this method answered
                 * `discount_amount` **10.00** and `discount_string2` **"( -0 USD)"**.
                 *
                 * Two separate causes, and the first is why the old arithmetic existed at all:
                 *
                 *   1. `coupon_discount_amount` HOLDS DIFFERENT THINGS ON THE TWO CHECKOUTS. Every
                 *      web gateway writer fills it from `$coupon_data['coupon_discount_amount']`,
                 *      which `Api\ApiController::apply_coupon()` answers as the coupon's CONFIGURED
                 *      number -- the RATE, 10 -- for every type but `fixed product discount`
                 *      (the money is that response's sibling `amount` key). `CouponRedemptionRecorder`,
                 *      the API writer, puts the MONEY there, as `Metric::MONEY_COLUMNS` and
                 *      `Support\Metrics\CouponRedemption` already read it. So no single reading of
                 *      that one column is true for both.
                 *   2. `$dis_amt = coupon_final_amount * coupon_discount_amount / 100` was a
                 *      derivation, and a derivation here can only ever disagree with the record. It
                 *      answered 0 on a web row (`coupon_final_amount` is 0.00 there) and
                 *      `198 * 22 / 100` on an API row.
                 *
                 * WHAT IS PRINTED NOW, EACH FIGURE FROM THE COLUMN THAT HOLDS IT:
                 *
                 *   - the money, for the three money keys, from
                 *     {@see \App\Support\Commerce\AppliedCouponDiscount::capFor()} -- the discount
                 *     the SERVER established it took off, which `GAP-1401` added precisely because
                 *     the three older columns cannot be trusted for money. It is NULL on every row
                 *     written before that column existed and on the two writers whose figure can
                 *     come from request input, and NULL falls back to `coupon_discount_amount`, i.e.
                 *     to today's printed value byte for byte. **No historical row changes meaning.**
                 *   - the percentage from `coupon_discount_number`, the configured value, which is a
                 *     RATE under BOTH conventions (the `GAP-1401` migration's docblock states it and
                 *     every writer fills it from the coupon row).
                 *
                 * AND THE `%` IS NOW CONDITIONAL ON `percentage` RATHER THAN ON `!= 'flat'`.
                 * `fixed product discount` is neither, so it took the percentage arm and printed a
                 * per-item CURRENCY amount with a `%` after it. It now prints that amount as money.
                 *
                 * THAT DECISION IS NO LONGER MADE HERE. There were TWENTY-ONE copies of it in
                 * `app/` and they did not agree on which column the figure came from;
                 * {@see \App\Support\Commerce\PrintedCouponFigures} is the one definition, and
                 * this call site passes the two figures it holds. The output is unchanged.
                 *
                 * THE `price` KEY IS DELIBERATELY UNCHANGED: `coupon_final_amount`, the total the
                 * coupon left to pay. It WAS 0.00 on a web row -- a WRITER defect, not a reading
                 * one; filling it here would have been the same derivation this change removes.
                 * **The writers were corrected instead, so that sentence is now true only of rows
                 * written before 2026-12-05**: every gateway return records it from
                 * `apply_coupon()`'s `final_price`, and the cash-on-delivery / bank-transfer and NMI
                 * writers derive the same quantity from the server's cart payload
                 * ({@see \App\Support\Commerce\AppliedCouponDiscount::fromServerCart}). So the
                 * value a client reads here moves from "0.00" to the real figure on those orders --
                 * the shape is untouched and no key is added. Found stale by an independent review
                 * of the change that made it stale, which is why it is corrected in place rather
                 * than left for the next reader to disbelieve.
                 *
                 * `Tests\Feature\Commerce\PercentageCouponPrintedFigureTest` asserts this payload
                 * end to end from a real checkout, and it is the SAME method the shipped Flutter
                 * admin app reads -- no key is added, removed or retyped, only corrected.
                 */
                $ssAppliedDiscount = \App\Support\Commerce\AppliedCouponDiscount::capFor($OrderCouponDetail);
                $ssCouponMoney = $ssAppliedDiscount ?? $OrderCouponDetail->coupon_discount_amount;

                $discount = '-' . $ssCouponMoney;
                $discount_string2 = '( ' . $discount . ' ' . $CURRENCY_NAME . ')';
                $discount_string = \App\Support\Commerce\PrintedCouponFigures::discountString(
                    $OrderCouponDetail->coupon_discount_type,
                    $OrderCouponDetail->coupon_discount_number,
                    $ssCouponMoney,
                    (string) $CURRENCY,
                );
                $discount_string .= ' ' . __('for all products');
                $order_array['coupon_info']['status'] = true;
                $order_array['coupon_info']['message'] = "Coupon is valid.";
                $order_array['coupon_info']['code'] = $OrderCouponDetail->coupon_code;
                $order_array['coupon_info']['discount_string'] = $discount_string;
                $order_array['coupon_info']['price'] = SetNumber($OrderCouponDetail->coupon_final_amount);
                $order_array['coupon_info']['discount_string2'] = $discount_string2;
                $order_array['coupon_info']['discount_amount'] = SetNumber($ssCouponMoney);
                $order_array['coupon_info']['discount'] = SetNumber($discount);
            }

            // Tax
            $OrderTaxDetail = OrderTaxDetail::where('order_id', $order_id)->get();
            $tax_price = 0;
            if (!empty($OrderTaxDetail)) {
                foreach ($OrderTaxDetail as $tax_key => $value) {
                    $tax = Tax::find($value->tax_id);
                    $order_array['tax'][$tax_key]['tax_string']  = $value->tax_string;
                    $tax_price = $value->tax_final_amount;
                }
                $order_array['tax']['amountstring']  = $tax_price;
            }
            $tax_rate= 0;
            if(isset($tax)) {
                if($tax->tax_methods()){
                    foreach(json_decode($tax->tax_methods()) as $method){
                        $tax_rate += $method->tax_rate;
                    }
                }
            }
$order_array['sub_total_formatted']   = order_currency_format_with_sym($order->product_price, $order->id);
$order_array['final_price_formatted'] = order_currency_format_with_sym($order->final_price, $order->id);
$order_array['tax_price_formatted']   = order_currency_format_with_sym($order->tax_price, $order->id);
            // ✅ التعديل 3: إنشاء نسخ منسقة من الأسعار تحتوي على رمز العملة الصحيح للطلب
            // هذا يسهل عرض السعر في الـ Blade دون الاعتماد على دالة currency_format_with_sym العامة
            $order_array['sub_total'] = SetNumber($order->product_price);

            $order_array['final_price'] = SetNumber($order->final_price);

            $order_array['tax_price'] = SetNumber($order->tax_price);

            $order_array['tax_name'] = !empty($tax->name) ? $tax->name : 'Tax';
            $order_array['tax_rate'] = !empty($tax_rate) ? $tax_rate : 0;
            $order_array['tax_type'] = 'Percentage';
            $order_array['tax_id'] = !empty($tax->id) ? $tax->id : 0;
            
            return $order_array;
        } else {
            $return['message'] = 'Order not found.';
            return $return;
        }
    }
    public static function order_status_change($date = [], ?callable $whenCancelled = null) // $whenCancelled(Order): what else a cancel has to save, in its own transaction
    {
        $order_id = $date['order_id'];
        $order_status = $date['order_status'] = \App\Support\Orders\FulfilmentStateMachine::wordOf($date['order_status']); // GAP-135, the `==` clause. The machine's `governs()` is STRICT while the arms below compare LOOSELY, and under PHP 8 `true == 'cancel'` is TRUE -- so a BOOLEAN ran the cancel arm on a value no transition rule had governed: `cancel_date` stamped, 0 -> 2, the entitlement reversed, while every caller's restock gate (`(string) $x === 'cancel'`) read `'1'` and left the goods off the shelf. Asked HERE, before refuseIllegalTransition(), so the value the machine judges is the value every arm acts on, and `$date` is reassigned too because the two module arms at the end of this method are handed the array rather than this local. The rule lives on the machine so the five doors sharing this writer -- the vendored LotteryPrizes one included, which cannot be given its own fix -- have ONE definition; a string is returned unchanged, so the six governed words and every already-refused value are untouched. Kept to ONE line so no line number in this file moves: four citations elsewhere name `:702`, `:709`, `:1064` and `:1453`. Account and measurement: FulfilmentStateMachine::wordOf(). Pinned by OrderStatusWordIsNotABooleanTest.
        $order = Order::find($order_id);
        if (!empty($order)) {
            /* THE FULFILMENT STATE MACHINE, ASKED ONCE, BEFORE ANY ARM WRITES. GAP-135. The
               account, and what it deliberately does not restrict, is on the method below. */
            if (($refusal = self::refuseIllegalTransition($order, $order_status)) !== null) {
                return ['status' => 'error', 'message' => $refusal];
            }

if ($order_status == 'cancel') {
    $order->cancel_date = now();
    $order->delivered_status = 2;

    /*
     * P4-F124 -- THE "MISSING MAGIC LINE" IS GONE, AND THIS IS WHAT REPLACED IT.
     * =============================================================================================
     *
     * What stood here was:
     *
     *     // ✅ هذا هو السطر السحري المفقود: يجب تغيير حالة الدفع لاسترداد المبلغ
     *     $order->payment_status = 'Unpaid';
     *     $order->save(); // <-- هنا سيكتشف الـ Observer التغيير ويستدعي خدمة المحفظة
     *
     * -- "the missing magic line: the payment status must be changed to reclaim the amount", and
     * "here the Observer will detect the change and call the wallet service". The comment is honest
     * about what the line was for: it was not a statement about the customer, it was a TRIGGER.
     * `OrderObserver::updated()` returns early unless `wasChanged('payment_status')`, so overwriting
     * the column was the only way to make the merchant's wallet credit reverse.
     *
     * THE COST WAS THE CUSTOMER'S PAYMENT HISTORY. A shopper who paid by card and then cancelled
     * ended up with an order recording that they had not paid. The capture was real; the only
     * durable trace of it was overwritten to fire a side effect.
     *
     * OWNER DECISION (Option A): "`orders.payment_status` represents the customer's actual payment
     * settlement. Cancellation must not rewrite a captured payment as Unpaid merely to trigger
     * wallet reversal. Represent cancellation and financial reversal reasons in the existing
     * financial ledger structures."
     *
     * So the reversal is now ASKED FOR rather than provoked. `payment_status` is not touched here
     * at all -- the order goes on saying what the customer actually did -- and the reversal is
     * recorded where entitlement lives, with a reason, exactly once per order.
     *
     * EVERY DOOR THAT GOES THROUGH THIS ENGINE INHERITS IT, which is why the call sits here rather
     * than in the callers: the merchant web door, the storefront customer door, the cancel-and-
     * reissue door, the storefront API door, the admin/driver API door -- and the vendored
     * LotteryPrizes door, which cancels a host `orders` row through this same method and cannot be
     * edited. The doors that write `delivered_status = 2` WITHOUT calling this method carry their
     * own call for the same reason.
     *
     * THE SAVE STILL HAPPENS FIRST. The reversal reads the order's own store and id, and the
     * cancellation must be durable before the money moves: if the save fails, nothing was
     * cancelled and nothing should be reversed.
     *
     * STOCK IS NOT THIS METHOD'S BUSINESS. `OrderReplacement::cancelAndReplace()` calls it too, and a
     * cancel-plus-reissue pair moves no goods. A door that has to put them back hands that over as
     * `$whenCancelled`: it is saved with the cancel, or neither is. An event is for a saved cancel.
     */
    if (($refusal = self::saveJudgedMove($order, $order_status, $whenCancelled)) !== null) { return ['status' => 'error', 'message' => $refusal]; }

    app(\App\Services\OrderEntitlementReversal::class)->reverseOrLog(
        $order,
        \App\Services\OrderEntitlementReversal::REASON_CANCELLED,
        'order_status_change'
    );

    \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(fn () => event(new OrderPaymentStatus($order))));

    $return['status'] = 'success';
    $return['message'] = 'Order status changed.';
    return $return;
}            if ($order_status == 'confirmed') {
                $order->confirmed_date = now();
                $order->delivered_status = 4;
                if (($refusal = self::saveJudgedMove($order, $order_status)) !== null) { return ['status' => 'error', 'message' => $refusal]; }
                event(new OrderPaymentStatus($order));

                $return['status'] = 'success';
                $return['message'] = 'Order status changed.';
                return $return;
            }
            if ($order_status == 'pickedup') {


                $order->picked_date = now();
                $order->delivered_status = 5;
                if (($refusal = self::saveJudgedMove($order, $order_status)) !== null) { return ['status' => 'error', 'message' => $refusal]; }
                event(new OrderPaymentStatus($order));

                $return['status'] = 'success';
                $return['message'] = 'Order status changed.';
                return $return;
            }

            if ($order_status == 'shipped') {


                $order->shipped_date = now();
                $order->delivered_status = 6;
                if (($refusal = self::saveJudgedMove($order, $order_status)) !== null) { return ['status' => 'error', 'message' => $refusal]; }
                event(new OrderPaymentStatus($order));

                $return['status'] = 'success';
                $return['message'] = 'Order status changed.';
                return $return;
            }
            if ($order_status == 'return') {
                /* The "not delivered yet" rule that stood here is now one row of
                   `FulfilmentStateMachine::PERMITTED`, asked at the top of this method with the
                   same message. One definition, not two. */
                $order->return_date = now()->toDateString(); // DATE column: a Carbon binds as 'Y-m-d H:i:s', which MySQL truncates and SQLite keeps. ReturnDateIsTheStampedColumnTest.
                $order->delivered_status = 3;
                $order->return_status = 1;
                if (($refusal = self::saveJudgedMove($order, $order_status)) !== null) { return ['status' => 'error', 'message' => $refusal]; }
                event(new OrderPaymentStatus($order));

                $return['status'] = 'success';
                $return['message'] = 'Order status changed.';
                return $return;
            }

            if ($order_status ==  'delivered') {
                $order->delivery_date = now();
                $order->delivered_status = 1;
                if (($refusal = self::saveJudgedMove($order, $order_status)) !== null) { return ['status' => 'error', 'message' => $refusal]; }

                /*
                 * NO PAYMENT EVENT FROM A DELIVERY TRANSITION. Owner decision, 2026-10-24:
                 * "Keep order delivery reporting separate from cash collection and financial
                 * settlement reporting."
                 *
                 * This branch used to fire `event(new OrderPaymentStatus($order))`. It changes
                 * `delivery_date` and `delivered_status` and NOTHING about payment, so a payment
                 * event here announced a payment change that had not happened.
                 *
                 * IT CREDITED NOTHING TODAY -- EventServiceProvider registers
                 * `OrderPaymentStatus::class => []`, deliberately with no listeners -- which is
                 * exactly why it is removed now rather than left. A dead coupling that becomes
                 * live the moment somebody adds a listener is the same shape as the GATE F
                 * financial subsystem: harmless until switched on, and then wrong.
                 *
                 * The CANCEL branch keeps its event, and should: that one really does write
                 * `payment_status = 'Unpaid'`.
                 */

                $return['status'] = 'success';
                $return['message'] = 'Order status changed.';
                return $return;
            }
            /*
             * `#137` AUDIT, 2026-12-04 -- A MODULE ARM MAY ONLY ANSWER FOR A STATUS IT HANDLED.
             * =====================================================================================
             *
             * BOTH ARMS USED TO `return` WHATEVER THE MODULE HANDED BACK, AND BOTH MODULES FALL OFF
             * THE END OF THEIR OWN METHOD FOR EVERY STATUS THEY DO NOT RECOGNISE. Measured in the
             * vendored source: `PartialPaymentsController::ManageOrderStatus()` returns `$return`
             * only inside `if ($order_status == 'partial_paid')`, with no `else` and no trailing
             * return, so it is `null` for everything else; `PreOrder\PreOrder::ManageOrderStatus()`
             * has the identical shape around `'pre_order'`.
             *
             * THE PARTIAL-PAYMENTS ARM IS NOT GATED ON THE STATUS WORD, so with that module active
             * it caught EVERY unmatched status and returned `null` -- which is exactly the HTTP 500
             * `F81` was written to close, arriving by a different route:
             *
             *     OrderController::order_status_change()   if ($responce['status'] == 'success')
             *     Api\ApiController::order_status_change() if ($date['status'] == 'success')
             *
             * are both bare dereferences (`Api\DashboardController::statusChange()` was separately
             * hardened with `?? null` and is unaffected). `F81`'s own default arm, forty lines
             * below, was therefore UNREACHABLE on any store with PartialPayments enabled -- the
             * single point of enforcement its closure note relies on ("a return rather than three
             * guards, because nothing is written on this path").
             *
             * AND IT SHADOWED A PAID MODULE'S FEATURE. The `pre_order` arm sits BELOW the
             * PartialPayments arm, so with both modules active `delivered=pre_order` could never
             * reach `PreOrder::ManageOrderStatus()` and the Pre Order status was dead -- against
             * standing principle 2, "preserve existing WorkDo functionality".
             *
             * THE FIX IS TO ASK WHETHER THE MODULE ANSWERED, not to guess which words it owns.
             * Keying on `'partial_paid'` here would put the module's vocabulary in two places and
             * drift the day the module adds a word; asking the shape of the answer cannot drift,
             * and a module that starts handling a second status keeps working with no edit here.
             * Both arms get it, because the second has the same shape and only its position saved
             * it. Nothing is written on an unanswered path -- the order is read at the top and
             * every writing branch returns -- so falling through changes nothing but the REPORT,
             * which is the whole of `F81`.
             *
             * Found by the `#137` engineering audit, not by the suite: `OrderStatusUnknownValueTest`
             * is the `F81` ratchet and inserts no `add_on_managers` row, so `module_is_active()` is
             * false for the whole file and neither arm is ever entered. That is CLAUDE.md section 1's
             * structural module blindness, and `Tests\Unit\Commerce\ModuleStatusArmAnswerShapeTest`
             * now drives both arms with the row present.
             */
            if (module_is_active('PartialPayments')) {
                $return = \Workdo\PartialPayments\app\Http\Controllers\PartialPaymentsController::ManageOrderStatus($date);

                if (is_array($return) && isset($return['status'])) {
                    return $return;
                }
            }
            if ($order_status == 'pre_order' && module_is_active('PreOrder')) {
                $return = \Workdo\PreOrder\app\Models\PreOrder::ManageOrderStatus($date);

                if (is_array($return) && isset($return['status'])) {
                    return $return;
                }
            }

            /*
             * F81. AN UNRECOGNISED STATUS USED TO FALL OFF THE END AND RETURN NULL, and all three
             * callers dereference the result without a guard:
             *
             *   OrderController::order_status_change():1345   if ($responce['status'] == 'success')
             *   Api\ApiController:7449                        if ($date['status'] == 'success')
             *   Api\DashboardController::statusChange         $responce['order_status'] = ...
             *
             * so the answer was `Trying to access array offset on null` -- a 500. MEASURED on the
             * web route. The two API callers take the value straight from the request
             * (`$request->order_status`, `$request->delivered`), so any client can produce it.
             *
             * AND IT IS REACHABLE WITHOUT A CRAFTED REQUEST: the branch above is gated on
             * `module_is_active('PreOrder')`, so a caller sending the perfectly legitimate
             * `pre_order` -- `orders.delivered_status` value 8, which F29 added to the API's own
             * status vocabulary -- falls through here whenever that module is off.
             *
             * NOTHING IS WRITTEN on this path, and that is why the fix is a return rather than a
             * guard at each caller: the order is read at the top and every branch that touches it
             * returns, so an unmatched status has already changed nothing. What was wrong was only
             * the REPORT. The shape matches the "Order not found." arm below, so the three callers
             * handle it through the code they already have.
             */
            $return['status'] = 'error';
            $return['message'] = __('That order status is not recognised.');

            return $return;
        } else {
            $return['status'] = 'error';
            $return['message'] = 'Order not found.';
            return $return;
        }
    }

    /**
     * WHY THIS TRANSITION IS REFUSED, OR NULL WHEN IT IS ALLOWED. GAP-135 / `P04-P4-03`.
     * =============================================================================================
     *
     * `order_status_change()` above is the writer FIVE doors share -- the merchant web screen and
     * the order board, the storefront customer's own order
     * (`Api\ApiController::order_status_change`), `OrderReplacement::cancelAndReplace()`, the
     * vendored `LotteryPrizes` order screen, and the `PartialPayments` / `PreOrder` arms inside it
     * -- and it carried exactly TWO transition rules, one inside its cancellation arm and one
     * inside its return arm. The four progression arms asked NOTHING about where the order already
     * was: they assigned the integer and saved.
     *
     * SO A SETTLED ORDER COULD BE RE-OPENED, AND THE CONSEQUENCE IS MONEY. `product_return()`
     * refuses unless `delivered_status == 1` (:1064) and then REDUCES `final_price` (:1453); the
     * storefront refund request is gated on delivery the same way
     * (`AccountProfileController:1461-1467`). So a CANCELLED order -- one whose merchant
     * entitlement `OrderEntitlementReversal` has already walked back, and whose goods the cancel
     * door has already credited -- could be marked delivered and walked straight into that
     * workflow. P4-F036 names the same leg from the shopper's end. A RETURNED order could be made
     * deliverable again, for a second pass at the same goods. Both measured at HEAD, and falsified
     * by neutralising this call, in `tests/Feature/Commerce/OrderFulfilmentStateMachineTest`.
     *
     * THE TWO OLD RULES ARE NOT DUPLICATED -- THEY MOVED, into
     * `App\Support\Orders\FulfilmentStateMachine`, which answers with their EXACT established
     * strings. Both are keys in `resources/lang/en.json` and `ar.json`; a new string there would
     * have gone out untranslated to every Arabic merchant and shopper and broken any client
     * matching the text. The two arms' own `if`s are gone rather than left as a second copy, which
     * is why neutralising this one call turns off all of the rules at once.
     *
     * WHAT IT DOES NOT GOVERN. The machine answers for exactly the six status words this writer's
     * branch chain matches, so `pre_order`, the `PartialPayments` vocabulary and an unrecognised
     * value all fall through to the arms below as before -- F81's "that order status is not
     * recognised" included (`OrderStatusUnknownValueTest`). A backwards move AMONG the in-flight
     * states also stays permitted: restricting a merchant correcting a mis-click is a business-rule
     * change, which CLAUDE.md puts in the escalate-to-owner set, not a defect.
     *
     * THE RAW COLUMN VALUE IS PASSED, NOT A CAST ONE, and that is deliberate: one shipped handler
     * writes the literal `-` into this column (`Api\ApiController::ordersave()`), and under PHP 8 a cast
     * would have made such a row cancellable when it is not today. The machine reproduces the
     * writer's own loose comparisons for the two pre-existing rules.
     *
     * THE DOORS THAT DO NOT COME THROUGH HERE write `delivered_status` themselves: `updateStatus()`
     * in `Api\DashboardController`, `Api\DeliverySyriaOrderController` and `OrderController`, and
     * `Api\DashboardController::orderCancel()`. The first three ask the same state machine before
     * they write. The last one cancels only what is still pending.
     *
     * KEPT SHORT AT THE CALL SITE ON PURPOSE. Tests read the body of `order_status_change()` as
     * source, `Tests\Unit\Commerce\ModuleStatusArmAnswerShapeTest` among them, and a long comment
     * in there once pushed the later branches out of what `OrderKanbanTest` read (it drives the
     * method since). All of the account therefore lives here, below the writer, where it cannot
     * move anything.
     *
     * @param  \App\Models\Order  $order
     * @param  mixed  $order_status  the raw status word, exactly as the caller supplied it
     */
    private static function refuseIllegalTransition($order, $order_status): ?string
    {
        return \App\Support\Orders\FulfilmentStateMachine::refusalFor(
            $order->getRawOriginal('delivered_status'),
            $order_status
        );
    }

    /**
     * The per-line marker that says "this line's goods have already been counted back in".
     *
     * ONE RETURN, ONE STOCK CREDIT -- OWNER DECISION 5: "Restock only when a return is actually
     * accepted. Prevent duplicate stock credits and duplicate refunds. Keep physical inventory
     * movements separate from financial refund settlement."
     *
     * THE DOUBLE CREDIT IT CLOSES, P1-INV-15 (E). Two endpoints can put a returned line's goods
     * back, and neither knew about the other:
     *
     *   Order::product_return()                      the merchant marks ONE LINE returned
     *   OrderController::restoreReturnedStock()      approval of a return request, EVERY LINE
     *
     * The second loops every line with no reference to the line's own return flag, so the
     * two-step merchant workflow -- mark the line, then approve the request -- credited that
     * line's stock TWICE. Each endpoint had its own replay guard and both were correct about
     * their own endpoint; neither could see the other.
     *
     * WHY A MARKER ON THE LINE RATHER THAN A FLAG ON THE ORDER. The unit that can be
     * double-credited is the LINE, not the order: a four-line order can have one line marked
     * returned and then the whole request approved. An order-level flag cannot express "lines 1
     * and 3 are already back in stock, lines 2 and 4 are not", and that is exactly the state the
     * two-step workflow produces. It is written into `product_json`, which both endpoints already
     * read and write inside their own transaction, so it is durable and needs no new column --
     * and a new column on `orders` would be a migration against live data (D15).
     *
     * PHYSICAL, NOT FINANCIAL. This records that goods moved. It says nothing about whether money
     * was returned, which is the separation the owner's decision asks for: the refund side is
     * settled through OrderRefund and `return_price`, and must not be inferred from this.
     */
    public const LINE_STOCK_RESTORED = 'stock_restored';

    /**
     * E13 REQUIREMENT D — THIS LINE'S STOCK WAS NEVER TAKEN, so no endpoint may take it.
     *
     * The replacement is a reissue of lines whose stock the ORIGINAL already moved. Nothing has
     * come back to the shelf and nothing is going out again: the goods are the same goods. So the
     * replacement's lines carry this stamp and every stock path must treat them as already
     * accounted for.
     *
     * SEPARATE FROM `LINE_STOCK_RESTORED` on purpose, even though both mean "do not touch the
     * stock for this line". That one records a PAST EVENT — goods came back — and a refund or
     * return reads it as evidence. This one records that the event never happened on this order at
     * all. Collapsing them would make a reissued line look like a returned one to every reader of
     * `lineStockAlreadyRestored()`, including the refund surface, which is the kind of conflation
     * D-15 condition 3 exists to prevent.
     */
    public const LINE_STOCK_CARRIED = 'stock_carried_from_original';

    /**
     * Was this line's stock accounted for somewhere other than this order?
     *
     * @param  array<string, mixed>  $line
     */
    public static function lineStockCarriedFromOriginal(array $line): bool
    {
        return (int) ($line[self::LINE_STOCK_CARRIED] ?? 0) === 1;
    }

    /**
     * Has this line's stock already been credited by either endpoint?
     *
     * @param  array<string, mixed>  $line
     */
    public static function lineStockAlreadyRestored(array $line): bool
    {
        return (int) ($line[self::LINE_STOCK_RESTORED] ?? 0) === 1;
    }

    /**
     * How many of this line's units a RETURN door may credit: the units still on the line.
     *
     * GAP-140 / P4-F083. `qty` is read out of a JSON blob, so it is neither typed nor validated:
     * a negative value would SUBTRACT stock through a restore path and a non-numeric one was
     * silently coerced to 0. Both answer 0 here, which is also the answer for the case this
     * helper exists for -- a line whose units a refund request has already taken off (`qty` 0,
     * `refunded_qty` N). Crediting 0 units is not a credit, so the caller must not then claim the
     * goods are back: see the two call sites in `product_return()`.
     *
     * The same rule the two sibling doors already apply (`restoreReturnedStock()` skips a line
     * with `qty <= 0`; `restoreCancelledOrderStock()` skips one with a non-numeric or non-positive
     * `qty`), expressed once so the three cannot drift.
     *
     * @param  array<string, mixed>  $line
     */
    /**
     * RET-002 — has a merchant inspected these goods and recorded that they cannot be sold again?
     *
     * The plan's 04-F clause is *"فحص حالة المنتج قبل إعادته للبيع"* — inspect the product's
     * condition before returning it to sale. This is the THIRD of the three restock doors
     * (`OrderRefundController::RefundStock()` and `OrderController::restoreReturnedStock()` are the
     * others) and the one with the fewest controls of its own: it marks a line returned AND credits
     * the goods in the same call, with no per-store toggle, so a damaged return became sellable
     * inventory on exactly the same evidence as a pristine one.
     *
     * **A STATIC HELPER IN THE MODEL, for the reason the `restoreProductStock()` call beside it
     * already gives:** one of this method's callers is vendored (`packages/workdo/LotteryPrizes`)
     * and must not be edited, so a control that belongs to every return has to live here rather
     * than at the call sites.
     *
     * TRUE ONLY WHEN A VERDICT EXISTS AND SAYS NOT RESELLABLE. It is ANDed into the existing
     * restore conditions, so a line it blocks is also left without `LINE_STOCK_RESTORED` — the
     * same honesty rule `creditableReturnQty()` above was added for: a marker claiming the goods
     * are back suppresses the legitimate credit once the item is re-inspected. The return itself is
     * still recorded (`return = 1`, the totals, the audit trail): RET-007 keeps the sales record,
     * and this decides only the shelf.
     */
    /**
     * `J40` — GUARDED BY THE STATE, NOT THE BOOLEAN. See the matching note on
     * `OrderController::returnedGoodsAreNotSellable()`: since the owner's ruling of 2026-12-02 a
     * line can also be withheld because the store REQUIRES an inspection and none is recorded, and
     * *"its recorded condition"* is not true of that case. `ReturnInspection::restockEligibility()`
     * logs that one once, naming this door.
     */
    public static function returnedGoodsAreNotSellable(self $order, $storeId, $productId, $variantId): bool
    {
        $eligibility = app(\App\Services\ReturnInspection::class)
            ->restockEligibility($storeId, $order->id, $productId, $variantId, 'Order::performProductReturn');

        if ($eligibility['eligible']) {
            return false;
        }

        if ($eligibility['state'] === \App\Services\ReturnInspection::INELIGIBLE_RECORDED) {
            \Illuminate\Support\Facades\Log::warning(
                'Order return withheld a line from sale: its recorded condition is not resellable',
                [
                    'order_id' => $order->id,
                    'store_id' => $storeId,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'verdict' => $eligibility['verdict'],
                    'decision' => 'RET-002',
                ]
            );
        }

        return true;
    }

    public static function creditableReturnQty(array $line): int
    {
        $qty = $line['qty'] ?? null;

        if (! is_numeric($qty)) {
            return 0;
        }

        return max(0, (int) $qty);
    }

    /**
     * The stored lines with `LINE_STOCK_RESTORED` added at the given `product_json` keys.
     *
     * HOW THE MARKER IS SET, IN ONE PLACE, SO EVERY DOOR SETS IT THE SAME WAY. The SELECTION --
     * which lines a door really did credit -- stays with each door, because each answers it
     * differently: `markCancelledLinesRestored()` resolves (product_id, variant_id) pairs against
     * the stored lines because `order_detail()` hands it a derived copy, while
     * `OrderRefundController::RefundStock()` asks which lines a product's credit left with nothing
     * outstanding. Sharing the selection would merge two different questions.
     *
     * NEVER STAMP A LINE THAT WAS SKIPPED. The marker means "these goods are already back in", and
     * every return, cancel and refund surface reads it as evidence -- so claiming it for goods that
     * never came back blocks a legitimate credit later. `markCancelledLinesRestored()`'s docblock
     * records that rule and `MerchantCancelRestockTest` pins the figure beside the marker because a
     * draft that stamped without crediting passed a marker-only assertion.
     *
     * PURE, AND THE PERSISTENCE IS THE CALLER'S. Each door reads and writes `product_json` under
     * its own freshness rules -- the refund door re-reads the committed column inside its
     * transaction, the cancel loop works from the instance it already holds -- and this method is
     * the decision they share, so it is asserted without a database by
     * `tests/Unit/Commerce/OrderReturnMarkerHonestyTest` while the writes are asserted through the
     * real doors by `tests/Feature/Commerce/RefundStockCrossDoorTest`.
     *
     * A line that is ALREADY stamped is not a change: re-encoding the column for no state change is
     * a write, an `updated_at` bump and an observer pass for nothing.
     *
     * @param  array<int|string, mixed>  $lines
     * @param  array<int, int|string>  $keys
     * @return array<int|string, mixed>|null  the lines to store, or null when nothing would change
     */
    public static function linesWithStockRestoredStamp(array $lines, array $keys): ?array
    {
        if ($keys === [] || $lines === []) {
            return null;
        }

        $wanted = array_fill_keys(array_map('strval', $keys), true);
        $changed = false;

        foreach ($lines as $key => $line) {
            if (! is_array($line) || ! isset($wanted[(string) $key])) {
                continue;
            }

            if (self::lineStockAlreadyRestored($line)) {
                continue;
            }

            $lines[$key][self::LINE_STOCK_RESTORED] = 1;
            $changed = true;
        }

        return $changed ? $lines : null;
    }

    /**
     * Can this return workflow read these lines at all?
     *
     * The test is for the two keys the restock needs -- `product_id` and a quantity -- on every
     * line. A POS order's lines carry neither (they are `{name, quantity, ...}` with no
     * `product_id`), so a POS order fails here and is refused with a message instead of raising
     * an undefined-array-key 500 half way through the loop, after some lines have already been
     * restocked.
     *
     * `variant_id` is NOT required: it is legitimately absent or 0 on a non-variant line, and the
     * restock branches on exactly that.
     *
     * @param  array<int, mixed>  $lines
     */
    public static function linesAreReturnable(array $lines): bool
    {
        foreach ($lines as $line) {
            if (! is_array($line)) {
                return false;
            }

            if (! array_key_exists('product_id', $line) || ! array_key_exists('qty', $line)) {
                return false;
            }
        }

        return true;
    }

    /**
     * THE ORDER'S **ORIGINAL** RECORDED TOTAL, reconstructed exactly as `performProductReturn()`
     * reconstructs it -- the owner's `J39` sentence *"Use the original recorded order amounts, not
     * current tax settings"*, as a READ.
     * =============================================================================================
     *
     * WHY THIS EXISTS. `product_return()` writes `orders.final_price` DOWN by what came back, so
     * once a line has been returned the stored total is the amount STILL OWED and not what the
     * customer was charged. A refund ceiling computed against it is bounded by a post-return
     * figure: MEASURED on the canonical 500 goods / 20 shipping / 20 tax order whose every line
     * was returned through that door, `orders.final_price` is **40.00** and the ceiling came out at
     * **40.00** against a payment of **540.00** -- a 500.00 shortfall to a customer who had
     * returned everything. `RefundIntegrityService::refundEntitlementLimit()` is the caller this
     * was written for.
     *
     * IT IS THE SAME RECONSTRUCTION, NOT A SECOND ONE. `performProductReturn()` computes
     * `$original_total = (float) $Order->final_price + $alreadyTakenOff`, where `$alreadyTakenOff`
     * is `returnedAmountOf()` over the lines whose `return` flag is set. This method is that
     * expression and nothing else, so there is one formula and `ReturnFlagWholeOrderEntitlementTest`
     * asserts the two agree. It is deliberately NOT `final_price + return_price`: that premise was
     * tried, measured wrong and is recorded as wrong in `performProductReturn()`'s own docblock,
     * because `OrderController::order_return_request` writes `return_price` without reducing
     * `final_price`. The LINE FLAGS are the authority; the column is not.
     *
     * WHAT IT DOES NOT DO, carried forward verbatim in substance from that docblock because it is
     * the same limitation and not a new one: it does not repair an order already driven negative by
     * the compounding defect `P4-F082` fixed. For such a row the reconstruction is not the original
     * total either, and writing a plausible number into a money column is what that note refuses to
     * do. Reconciling rows already written needs a production read first and is an owner item.
     *
     * NULL-PERMISSIVE ON THE LINES AND NEVER ON THE MONEY. Unreadable `product_json`, a non-array
     * line, or no flagged line at all each answer the order's stored total unchanged -- which is
     * the figure every caller had before this method existed -- so an order that never went through
     * the return door is unaffected. A NULL `final_price` stays NULL-shaped (0.0 through the
     * caller's own coercion) rather than acquiring a total it does not have: `J7` makes that
     * "unknown", and this method must not turn unknown into a number.
     *
     * @param  \App\Models\Order|object  $order  a model, or the engine's own row
     */
    public static function originalRecordedTotalFor($order): float
    {
        $stored = $order->final_price ?? null;

        /*
         * `J7` -- AN UNREADABLE TOTAL RECONSTRUCTS NOTHING, AND THIS GUARD WAS MISSING FROM THE
         * FIRST FORM OF THIS METHOD. The owner: *"A missing `final_price` is **unknown, not zero
         * and not an unlimited refund entitlement**."* With `$total` floored to 0.00 first and the
         * flagged lines added afterwards, a NULL total on an order whose every line had been
         * returned answered **500.00** -- measured by this method's own test, which is how it was
         * found. That is unknown turned into a number, in a money ceiling, which is the one thing
         * `J7` names. Returning early keeps the answer 0.00, i.e. the caller's existing
         * "no recorded total" arm and its refusal.
         */
        if (! is_numeric($stored)) {
            return 0.0;
        }

        $total = (float) $stored;

        $lines = json_decode((string) ($order->product_json ?? ''), true);

        if (! is_array($lines)) {
            return $total;
        }

        $returned = [];

        foreach ($lines as $line) {
            if (is_array($line) && (int) ($line['return'] ?? 0) === 1) {
                $returned[] = $line;
            }
        }

        if ($returned === []) {
            return $total;
        }

        /*
         * `GAP-261` (2026-12-14) -- THE WHOLE LINE SET IS HANDED OVER, AND IT HAS TO BE. The
         * applied discount is prorated across the lines by value, so the reconstruction needs the
         * DENOMINATOR as well as the numerator. Passing it here rather than letting the helper
         * default is what keeps this reconstruction and `performProductReturn()`'s own base the
         * same number: `ReturnFlagWholeOrderEntitlementTest::test_premise_the_reconstruction_agrees_with_the_return_writers_own_base`
         * is the case that fails if they drift.
         */
        return $total + self::returnedAmountOf($returned, $order->id ?? null, $lines);
    }

    /**
     * The amount a set of RETURNED lines takes off an order: their `final_price` summed, less the
     * order's coupon, once.
     *
     * THE SAME FORMULA AS THE SUMMATION IN `product_return()`, deliberately kept as a separate
     * method rather than refactored into it. That summation is "the half this method already gets
     * right" and a base fix must not be made by disturbing it. The price of leaving it alone is
     * that the formula exists twice, so `SecondReturnTotalTest` asserts that after a first return
     * the stored `return_price` equals this method's answer for that one line, under no coupon, a
     * flat coupon and a percentage coupon. If the two ever disagree that test fails.
     *
     * GAP-261: THE FLOOR IS HERE TOO, AND IT HAS TO BE. This method reconstructs what EARLIER
     * returns took off, and `product_return()` ADDS that figure to the current total to rebuild the
     * original. A negative answer here therefore understates the original order by the coupon, so
     * clamping the live summation and not this copy would make the base disagree with the figure
     * that was actually written. `ZeroValueReturnCouponTest::test_the_clamp_is_in_both_copies_of_the_formula`
     * drives this method directly for exactly that reason.
     *
     * GAP-261 (2026-12-14): THE PRORATION IS HERE TOO, FOR THE REASON THE FLOOR IS. This method
     * reconstructs what EARLIER returns took off and `product_return()` ADDS that figure to the
     * current total to rebuild the original, so a rule applied to the live summation and not to
     * this copy makes the base disagree with the figure that was actually written -- which is the
     * `P4-F082` compounding defect arriving by a different route. `$allLines` is the order's whole
     * line set, the proration's denominator; when a caller does not supply it the returned subset
     * IS all this method knows about, the share is 1 and the answer degenerates to the capped
     * deduction it produced before.
     *
     * @param  array<int,array<string,mixed>>  $lines  lines whose `return` flag is set
     * @param  array<int,mixed>|null  $allLines  every line of the order, or null when unknown
     */
    private static function returnedAmountOf(array $lines, $order_id, ?array $allLines = null): float
    {
        $returned = 0.0;
        foreach ($lines as $line) {
            /*
             * `GAP-1105` -- `is_numeric` RATHER THAN A BARE CAST, AND THE OTHER COPY OF THIS
             * FORMULA CARRIES THE SAME GUARD.
             *
             * This read `(float) ($line['final_price'] ?? 0)`, which casts `"300abc"` to 300.0 --
             * while `RefundIntegrityService::refundEntitlementLimit()`'s goods arm requires
             * `is_numeric()` and reads nothing from the same bytes. So ONE line was read two ways
             * by the reconstruction and by the components that are compared against it. MEASURED on
             * a two-line order (`"300abc"` and 200.00, both flagged returned, stored total 40.00):
             * reconstruction **540.00** against goods **200.00**, so the shipping and the tax were
             * granted on an order whose returned goods are partly unreadable.
             *
             * FIXED IN THE WRITER'S COPIES RATHER THAN BY TEACHING THE CEILING TO CAST: a cast that
             * invents 300.00 out of `"300abc"` is money from nowhere, and the conservative reading
             * is already the one the ceiling takes. `"1e6"` is NOT this defect -- `is_numeric()`
             * accepts scientific notation, both paths read 1,000,000, and the magnitude is held by
             * `store_order_financials.paid_amount`, which is the designed control.
             */
            $returned += isset($line['final_price']) && is_numeric($line['final_price'])
                ? (float) $line['final_price']
                : 0.0;
        }

        $coupon_price = 0.0;
        /*
         * `GAP-1228` -- WHY THIS UNSCOPED READ IS SAFE, STATED RATHER THAN LEFT TO BE ASKED.
         *
         * `OrderCouponDetail` carries NO global scope at all -- it does not use `BelongsToStore`
         * and it is not in `config/tenancy.php`'s `scoped_models`, so this is the stronger of the
         * two absences CLAUDE.md distinguishes and it adds no `store_id` predicate for ANY
         * principal. Since `J49`(B) its answer feeds a MONEY CEILING:
         * `RefundIntegrityService::refundEntitlementLimit()` reads
         * `Order::originalRecordedTotalFor()`, which is this method plus the stored total.
         *
         * Three facts make it safe, each checkable rather than assumed. (1) The predicate is an
         * `orders.id`, which is globally unique -- not a per-tenant number -- so there is no
         * foreign row for it to match by collision. (2) No door lets a tenant plant a row against
         * another tenant's order: the table is written from the coupon application on the order the
         * writer owns. (3) The direction of a wrong answer is a LARGER coupon, which SUBTRACTS from
         * the reconstruction and therefore from the ceiling -- it withholds money rather than
         * paying it out, and `max(0.0, ...)` floors it.
         *
         * So this is a note, not a finding -- and it is written because "the direction is safe" and
         * "nobody can reach it" are two different reasons and a reader should be able to check
         * both. If a door ever writes this table from request input, (2) is the one that goes.
         */
        $detail = OrderCouponDetail::where('order_id', $order_id)->first();
        if (!empty($detail)) {
            $coupon_price = (float) $detail->coupon_discount_number;
            if ($detail->coupon_discount_type == 'percentage') {
                $coupon_price = $returned * (float) $detail->coupon_discount_number / 100;
            }

            /*
             * `GAP-1401` -- AND IT MAY NOT EXCEED WHAT THE ORDER ACTUALLY LOST.
             *
             * OWNER AUTHORISATION, 2026-12-04: *"Financial records and payable-total
             * reconciliation must use the actual applied monetary discount, not the coupon's
             * configured value."* The figures above are the CONFIGURED value -- a 7.00 flat coupon
             * reads 7.00 whatever the basket did, and `GAP-1401` measured an order-save order whose
             * basket lost NOTHING beside a recorded coupon of 7.00. Deducting it gave the shopper
             * 93.00 back for a 100.00 line.
             *
             * A CAP, SO IT MOVES IN ONE DIRECTION ONLY, and a row that establishes no applied
             * figure (every row written before
             * `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details`) keeps the
             * figure above untouched -- the authorisation's "preserve historical rows". The cap
             * also takes NO allocation decision: the percentage arm still derives its figure from
             * the returned subset and the flat arm still does not prorate, which is the narrow
             * choice `performProductReturn()`'s own note records for the sibling copy.
             *
             * See App\Support\Commerce\AppliedCouponDiscount for why it is NOT
             * `coupon_discount_amount` -- `GAP-413` leaves that column request-writable on one web
             * branch, and a money ceiling must not read a column a caller can write.
             */
            $coupon_price = \App\Support\Commerce\AppliedCouponDiscount::cappedDeduction($coupon_price, $detail);

            /*
             * `GAP-261` (2026-12-14) -- AND IT IS APPORTIONED ACROSS THE LINES IT CAME OFF.
             *
             * OWNER DECISION: *"Prorate actual applied discounts fairly across returned items."*
             * The line figures in `product_json` are GROSS while the order's stored total is NET of
             * the discount, so deducting a whole order-level coupon from whatever came back
             * overshoots by the unreturned lines' share of it. See
             * `App\Support\Commerce\ProratedReturnDiscount` for the arithmetic, the measured
             * figures and why the basis is the APPLIED figure rather than the configured number.
             *
             * `cappedDeduction()` above still runs and its answer is still what a row establishing
             * no applied figure gets, to the cent -- the owner's "preserve historical records".
             */
            $coupon_price = \App\Support\Commerce\ProratedReturnDiscount::deductionFor(
                $returned,
                $allLines === null ? $returned : \App\Support\Commerce\ProratedReturnDiscount::lineValueTotal($allLines),
                (float) $coupon_price,
                $detail
            );
        }

        return max(0.0, $returned - $coupon_price);
    }

    /**
     * Return ONE line of a delivered order: restock it, flag it, and take its value off what is owed.
     *
     * THE WHOLE CALL IS ONE TRANSACTION. Found by independent review of the AUD-2 fix. The line FLAG used to be
     * saved first and the MONEY written later, and the base `final_price` is rebuilt from the flags, so a failure
     * between the two left a line flagged whose value was never taken off: the replay guard then refused a retry,
     * and the next return's base counted that value as already gone. (The column-based base this replaced healed
     * it by accident.) The restock, the flag and the money now commit together or not at all -- the shape
     * `OrderController::order_return_request` already uses -- so there is no window to heal, and a retry after any
     * failure starts from the order exactly as it was. The write at the end of the body keeps its own
     * `DB::transaction`, which nests as a savepoint.
     *
     * Static and reachable from three callers (the customer API, the merchant route, and the vendored
     * LotteryPrizes module), so it refuses on its own account rather than trusting any of them.
     *
     * @return array{status: string, message: string}
     */
    public static function product_return($date = [])
    {
        try {
            return \App\Support\Database\RetriedTransaction::forOrder((int) $date['order_id'], fn () => self::performProductReturn($date));
        } catch (\App\Support\Orders\NegativePayableTotal $negative) {
            /*
             * GAP-261 / P04-P6-04 (FIN) -- THE NON-NEGATIVITY INVARIANT, ANSWERED AS A REFUSAL.
             *
             * The throw has already rolled the whole workflow back -- the restock, the line flag
             * and the money -- so the order is exactly as it was and a retry starts from the same
             * place, which is the same posture every other refusal in this method takes. Caught
             * HERE rather than in the handlers because this method is static and reachable from
             * three callers, one of them vendored (`packages/workdo/LotteryPrizes`), and all three
             * read `['status']`: an uncaught throw would be a 500 for the customer API and the
             * merchant route alike, and the shipped Flutter app reads the message.
             *
             * LOGGED AT ERROR WITH THE FIGURES, because this condition means an order's recorded
             * money columns disagree with each other and somebody has to see it. `GAP-261` is the
             * row; the message is deliberately its own sentence rather than the generic
             * "Something was wrong." so that a refusal assertion can be keyed on the REASON -- a
             * missing row and a refused invariant are otherwise the same answer.
             */
            \Illuminate\Support\Facades\Log::error(
                'Order return refused: it would leave a negative amount owed',
                [
                    'order_id' => $negative->orderId,
                    'original_total' => round($negative->originalTotal, 2),
                    'returned_value' => round($negative->returnedValue, 2),
                    'would_be_total' => round($negative->wouldBeTotal, 2),
                    'gap' => 'GAP-261',
                ]
            );

            return [
                'status' => 'error',
                'message' => __('This return cannot be completed because the order\'s recorded amounts do not add up.'),
            ];
        }
    }

    private static function performProductReturn($date = [])
    {
        $product_id = $date['product_id'];
        $variant_id = $date['variant_id'];
        $order_id   = $date['order_id'];

        $Order = Order::find($order_id);

        /*
         * NULL GUARD. P1-INV-02. `$Order->delivered_status` on a missing id raised "Attempt to
         * read property on null" -- a 500 on bad input. The callers also check, but this method
         * is static and reachable from anywhere, so it refuses on its own account.
         */
        if (empty($Order)) {
            return [
                'status' => 'error',
                'message' => __('Something was wrong.'),
            ];
        }

        $Order->discardChanges()->reloadForUpdate(); // the checks below are about the row, not about a copy from the model cache
        if ($Order->delivered_status != 1) {
            $return['status'] = 'error';
            $return['message'] = __('The product has not been delivered. Therefore you cannot return the product.');
            return $return;
        }

        /*
         * A LINE LIST THIS METHOD CAN READ, OR A REFUSAL -- NOT A 500.  P1-INV-15 (A) and (B),
         * under OWNER DECISION 5: "Implement a reliable, tenant-safe, transaction-safe return
         * workflow ... Preserve correct tax and POS handling."
         *
         * TWO SHAPES REACH HERE THAT THIS METHOD CANNOT READ.
         *
         * (B) A NULL `product_json`. P1-INV-02's null guard covers the missing ORDER, not the
         *     missing json, and `json_encode($product_json)` below with `$product_json` never
         *     assigned is an undefined variable -- an ErrorException, i.e. a 500.
         *
         * (A) A POS ORDER. POS writes a DIFFERENT SHAPE entirely --
         *     `{"data":[{name, quantity, ...}], ...}` (PosController:120-139, :231) -- with no
         *     `product_id` and no `qty` on its lines. The loop below reads
         *     `$product['product_id']` unconditionally, so a POS order is an undefined array key.
         *
         * REFUSED RATHER THAN HANDLED, and that is the narrow choice on purpose. Teaching this
         * method to restock a POS line would mean deciding what a POS return IS -- which register
         * it credits, whether it touches the same stock, what it does to a cash drawer -- and
         * none of that is settled. An honest refusal leaves the merchant able to see the order
         * and unable to half-return it; a 500 leaves them with neither and no message.
         *
         * The shape test is the LINE LIST, not the payment type: it asks whether this method can
         * read what it is about to loop over, which is the actual precondition, and it therefore
         * also catches any future writer that invents a third shape.
         */
        $lines = json_decode((string) $Order->product_json, true);

        if (! is_array($lines) || $lines === []) {
            \Illuminate\Support\Facades\Log::warning('Order return refused: the order carries no readable product_json', [
                'order_id' => $Order->id,
            ]);

            return [
                'status' => 'error',
                'message' => __('This order cannot be returned.'),
            ];
        }

        if (! self::linesAreReturnable($lines)) {
            \Illuminate\Support\Facades\Log::warning('Order return refused: the order lines are not in a shape this workflow can return', [
                'order_id' => $Order->id,
                'payment_type' => $Order->payment_type,
            ]);

            return [
                'status' => 'error',
                'message' => __('This order cannot be returned from here.'),
            ];
        }


        /*
         * REPLAY GUARD, AND IT REFUSES THE WHOLE CALL RATHER THAN SKIPPING THE RESTOCK.
         * P1-INV-02, raised by adversarial review as PRE-EXISTING AND LIVE.
         *
         * Nothing checked whether the named line was ALREADY returned, so each repeat call
         * credited the stock again AND subtracted `return_price` from `final_price` again.
         * Reachable by a CUSTOMER on their own delivered order: routes/api.php:110 ->
         * ApiController::product_return -> resolveViewableOrder admits the owning customer. No
         * cash leaves (OrderObserver::updated returns early unless payment_status changed), so
         * this is integrity and reporting rather than payout -- but a shopper inflating a
         * merchant's inventory without limit is not acceptable either.
         *
         * MY FIRST ATTEMPT AT THIS WAS A `continue` INSIDE THE LOOP, AND IT WAS NOT ENOUGH.
         * Measured: the stock then held at 59 across a replay, but `final_price` still went
         * 10.00 -> -80.00, because the second pass (:770-790) recomputes the total from the
         * CURRENT `final_price` rather than from an immutable base, so the money half compounds
         * independently of the stock half. Refusing the whole call is the only form that makes
         * both halves idempotent, and it is also the honest answer: a line that is already
         * returned has nothing to do.
         *
         * The sibling endpoint closed the same primitive with `$previousReturnStatus`
         * (OrderController.php:750-751). The two ends of the workflow are now consistent on
         * replay as well as on authorization.
         */
        if (!empty($Order->product_json)) {
            foreach ((array) json_decode($Order->product_json, true) as $line) {
                if (($line['product_id'] ?? null) == $product_id
                    && ($line['variant_id'] ?? null) == $variant_id
                    && (int) ($line['return'] ?? 0) === 1) {
                    return [
                        'status' => 'error',
                        'message' => __('The product has already been returned.'),
                    ];
                }
            }
        }

        /*
         * WHAT EARLIER RETURNS HAVE ALREADY TAKEN OFF `final_price`, CAPTURED BEFORE THIS CALL FLAGS
         * ITS OWN LINE. Read below, where the base is rebuilt.
         */
        $priorReturnedLines = [];
        foreach ((array) json_decode((string) $Order->product_json, true) as $priorLine) {
            if (is_array($priorLine) && (int) ($priorLine['return'] ?? 0) === 1) {
                $priorReturnedLines[] = $priorLine;
            }
        }

        $matchedLine = false;

        if (!empty($Order->product_json)) {
            $product_json = json_decode($Order->product_json, true);
            foreach ($product_json as $key => $product) {
                if ($product['product_id'] == $product_id && $product['variant_id'] == $variant_id) {
                    $product_json[$key]['return'] = 1;
                    $matchedLine = true;

                    /*
                     * THE RESTOCKED ROW IS PAIRED TO THE ORDER'S STORE. P1-INV-02, acceptance
                     * criterion 2.
                     *
                     * `$product_id` and `$variant_id` arrive as REQUEST INPUT, and neither
                     * `Product` nor `ProductVariant` is in config/tenancy.php's `scoped_models`,
                     * so both lookups reached every tenant. The caller's ownership of the ORDER
                     * is now checked by OrderController::order_return, but that cannot see this:
                     * an order in the caller's own store whose line names another store's
                     * product would still have restocked that product. Measured as its own
                     * case in OrderReturnOwnershipTest.
                     *
                     * SCOPED TO THE ORDER'S STORE, NOT THE CALLER'S. The order is the authority
                     * on which inventory its lines belong to, and this method is static and
                     * reachable from contexts where getCurrentStore() resolves to nothing.
                     *
                     * AN ORDER WITH NO store_id RESTOCKS NOTHING, and that is deliberate rather
                     * than overlooked: `orders.store_id` is nullable and P1-PLT-02 (#34) records
                     * two writers that persist it as NULL, so such rows exist. An order that
                     * does not say which store it belongs to cannot say whose inventory to
                     * credit, and guessing from the caller is what this fix exists to stop. The
                     * refusal is logged so it is visible rather than silent, and #34 is what
                     * makes these orders returnable again.
                     */
                    $orderStoreId = $Order->store_id;

                    if (empty($orderStoreId)) {
                        /*
                         * REFUSE, DO NOT MERELY LOG. Raised by review: the platform operator
                         * bypasses sameStore, so a NULL-store order DOES reach this method for
                         * them -- and logging-and-continuing let the MONEY half proceed (the line
                         * marked returned, `final_price` reduced at :765-770) while the INVENTORY
                         * half did nothing. A half-applied return is worse than a refused one.
                         */
                        \Illuminate\Support\Facades\Log::warning(
                            'order return refused: the order carries no store_id',
                            ['order_id' => $Order->id, 'product_id' => $product_id]
                        );

                        return [
                            'status' => 'error',
                            'message' => __('Something was wrong.'),
                        ];
                    } elseif ($variant_id == 0 || empty($variant_id)) {
                        /*
                         * `$line` rather than reassigning `$product`. The original wrote
                         * `$product = Product::find(...)` and then read `$product['qty']` -- by
                         * which point `$product` was the MODEL, so `qty` resolved as an
                         * attribute and `products` has no such column. The non-variant branch
                         * therefore added null and restocked NOTHING, which is why the measured
                         * cross-tenant reproduction moved a VARIANT's stock rather than a
                         * product's. Keeping the shadowing would leave this branch broken; the
                         * behaviour change it implies for legitimate non-variant returns is
                         * recorded as its own row rather than smuggled in here, so this branch
                         * reads the quantity from the line and is otherwise unchanged.
                         */
                        $line = $product_json[$key];
                        $stockProduct = Product::where('id', $product_id)
                            ->where('store_id', $orderStoreId)
                            ->first();

                        /*
                         * P1-INV-05, criterion 1: every stock mutation goes through the atomic
                         * primitive. This was a READ-MODIFY-WRITE --
                         * `$stockProduct->product_stock += $line['qty']; ->save()` -- which reads
                         * the row into PHP, adds there, and writes the whole value back. Two
                         * returns processed concurrently both read the same figure and the second
                         * overwrites the first, so one return's units are lost.
                         *
                         * `App\Services\ProductStockService::restoreProductStock()` issues
                         * `UPDATE ... SET product_stock = product_stock + ?`, where the arithmetic
                         * happens in the database and a stale PHP-side value cannot be written
                         * back. It also flushes the model cache, which the bare `save()` above did
                         * only for the instance it held.
                         *
                         * A CENSUS BOUNDS THE CLAIM: ten restock call sites in app/ already go
                         * through this service (PaymentService, AppliesCartStockChanges,
                         * OrderController x4, OrderRefundController x2). These two in
                         * product_return() were the only ones that did not.
                         *
                         * MEASURED ON THE REAL ENGINE, because SQLite serialises writers and
                         * cannot stage the interleave: section F of
                         * tests/Support/Security/bin/verify-stock-oversell-concurrency-on-mysql.php.
                         */
                        // ONE RETURN, ONE STOCK CREDIT. The marker is stamped on the line in the
                        // same `$product_json` this method is about to save, so the sibling
                        // endpoint's loop can see that these goods are already back in. See
                        // Order::LINE_STOCK_RESTORED. P1-INV-15 (E), owner decision 5.
                        //
                        // AND NOT STAMPED FOR A LINE THAT GAVE BACK NOTHING. GAP-140 / P4-F083.
                        // `self::creditableReturnQty()` is why: a line whose units a refund
                        // request has already taken off reads `qty: 0` here, and this branch
                        // credited 0 and stamped the marker anyway -- a false claim that the
                        // goods are back, which the refund door now reads as evidence and would
                        // answer by crediting nothing at all, so the units the line really lost
                        // would never return to the shelf. Both siblings already refuse to stamp
                        // a line they skipped (`restoreReturnedStock()` skips `qty <= 0`;
                        // `markCancelledLinesRestored()`'s docblock states the rule), so this is
                        // the third door being made consistent with them rather than a new
                        // policy. Pinned in both directions by
                        // `RefundStockCrossDoorTest::test_a_refund_after_a_zero_quantity_return_still_credits_what_the_line_lost`
                        // and `OrderReturnMarkerHonestyTest`.
                        if (!empty($stockProduct)
                            && self::creditableReturnQty($line) > 0
                            && ! self::lineStockAlreadyRestored($product_json[$key])
                            && ! self::returnedGoodsAreNotSellable($Order, $orderStoreId, $stockProduct->id, 0)) {
                            /* E13-C residual: RECORDED, not merely performed. Threaded INSIDE
                               the model rather than at the three call sites, because one caller is
                               vendored (packages/workdo/LotteryPrizes) and must not be edited.
                               `$orderStoreId` and `$Order` are already in scope. */
                            app(\App\Services\ProductStockService::class)
                                ->restoreProductStock($stockProduct->id, (int) $line['qty'], [
                                    'store_id' => $orderStoreId,
                                    'order_id' => $Order->id ?? null,
                                    'reason' => \App\Services\StockMovement::REASON_ORDER_RETURN,
                                ]);
                            $product_json[$key][self::LINE_STOCK_RESTORED] = 1;
                        }
                    } else {
                        /*
                         * ANCHORED ON THE PRODUCT'S STORE, NOT THE VARIANT'S. Raised by review:
                         * `product_variants.store_id` is NULLABLE, `ProductVariant` has no
                         * auto-populating trait, and the `choice_no` branch of
                         * ProductController::update (:1505-1519) creates a variant without
                         * setting it -- so keying on the variant's own column would silently
                         * restock nothing for a GENUINE own-store return of such a variant.
                         * (That branch is not reachable from the shipped UI, which is why this
                         * is hardening rather than a defect, but `products.store_id` is
                         * populated by EVERY product writer and the variant is tied to it by
                         * `product_id` -- strictly more robust, same number of lines, and it is
                         * the shape the sibling `restoreReturnedStock` already uses.)
                         */
                        $owningProduct = Product::where('id', $product_id)
                            ->where('store_id', $orderStoreId)
                            ->first();

                        $ProductStock = $owningProduct === null
                            ? null
                            : ProductVariant::where('product_id', $owningProduct->id)
                                ->where('id', $variant_id)
                                ->first();
                        // P1-INV-05: the variant twin of the restock above, same read-modify-write
                        // and same remedy. See that comment for the census and the MySQL evidence.
                        // The variant twin of the marker above, same reason -- and the variant twin
                        // of the zero-credit rule, GAP-140, for the same reason again. `$product`
                        // is this line (the loop variable), so the two branches read the same
                        // quantity through the same helper.
                        if (!empty($ProductStock)
                            && self::creditableReturnQty($product) > 0
                            && ! self::lineStockAlreadyRestored($product_json[$key])
                            && ! self::returnedGoodsAreNotSellable($Order, $orderStoreId, $owningProduct->id, $ProductStock->id)) {
                            app(\App\Services\ProductStockService::class)
                                ->restoreVariantStock($ProductStock->id, (int) $product['qty'], [
                                    'store_id' => $orderStoreId,
                                    'order_id' => $Order->id ?? null,
                                    'reason' => \App\Services\StockMovement::REASON_ORDER_RETURN,
                                ]);
                            $product_json[$key][self::LINE_STOCK_RESTORED] = 1;
                        }
                    }
                }
            }
        }
        /*
         * A CALL THAT NAMES NO LINE CHANGES NOTHING. Found by independent review of the AUD-2 fix.
         *
         * `$product_id` and `$variant_id` are REQUEST INPUT, and until now nothing refused a pair that matches no
         * line of the order. With nothing flagged the summed return value is 0, a FLAT coupon then makes it `0 - c`,
         * and the money write below subtracts that: `final_price` went UP by the coupon amount on every such call
         * (147.50 -> 157.50 -> 167.50 -> 177.50 on a 10.00 coupon, measured). The method before the AUD-2 fix did
         * this once and then settled; the flag-derived base made it unbounded, because a no-match call flags
         * nothing and so never changes what the next call believes is already taken off.
         *
         * Reachable by the owning customer, an assigned delivery boy, a merchant holding `Manage Order` and the
         * operator, all of whom choose the ids. The refusal comes BEFORE the first write, so it costs nothing
         * and leaves nothing behind; the sibling case, a line that is already returned, is refused by the replay
         * guard at the top.
         */
        if (! $matchedLine) {
            return [
                'status' => 'error',
                'message' => __('The product is not part of this order.'),
            ];
        }

        $Order->product_json = json_encode($product_json);
        $Order->save();

        $return_price = 0;
        if (!empty($Order->product_json)) {
            $product_json = json_decode($Order->product_json, true);
            foreach ($product_json as $key => $product) {
                /*
                 * THREE UNDEFENDED READS, AND THIS LOOP RUNS **AFTER** THE FLAG HAS BEEN SAVED.
                 * =====================================================================================
                 *
                 * What stood here was:
                 *
                 *     $qty += $product['qty'];
                 *     if ($product['return'] == 1) {
                 *         $rp[] = $product['final_price'];
                 *         $return_price += $product['final_price'];
                 *
                 * `$qty` AND `$rp` WERE DEAD. Measured over the whole method: both were assigned
                 * here and read nowhere by anything. They are gone rather than defended, because
                 * `$qty += $product['qty']` is a **TypeError** under PHP 8 for a non-numeric
                 * quantity ("Unsupported operand types: int + string") -- an uncaught 500 whose
                 * only purpose was to compute a number no line of code ever looked at.
                 *
                 * THE METHOD'S OWN PRECONDITION DOES NOT COVER ANY OF THE THREE.
                 * `linesAreReturnable()` (:1035-1048) requires `product_id` and `qty` to EXIST on
                 * every line. It does not require `qty` to be a number, and it says nothing about
                 * `return` or `final_price`. So a sibling line this call does not even touch could
                 * break it.
                 *
                 * AND THE ORDERING IS WHAT MAKES A 500 INTO LOST MONEY. `$Order->product_json` is
                 * written with this call's `return => 1` and SAVED at :1400-1401, before this loop;
                 * the money write is at the end. A throw in between leaves the line permanently
                 * marked returned with no `return_price` and no `final_price` adjustment -- and the
                 * replay guard at :1144-1155 then answers "The product has already been returned."
                 * for every retry. Goods recorded as returned, customer never credited, no
                 * UI-reachable recovery.
                 *
                 * `?? 0` IS NOT A CHOICE MADE HERE -- IT IS THE SIBLING'S ANSWER.
                 * `returnedAmountOf()` (:1064-1069) is documented as "THE SAME FORMULA AS THE
                 * SUMMATION IN product_return()", with `SecondReturnTotalTest` pinning the two so
                 * they cannot drift, and it has always read `(float) ($line['final_price'] ?? 0)`.
                 * On a flagged line carrying no `final_price` the two disagreed in the worst way:
                 * one answered 0, the other raised. They now agree. The replay guard above already
                 * reads `($line['return'] ?? 0)` for the same reason.
                 *
                 * LATENT FOR EVERY SHIPPED WRITER, and that is why this is hardening rather than an
                 * incident: `Cart::cart_list`'s `product_list` and `ProductController::addToCart`
                 * both always set `qty`, `final_price` and `return`. Non-canonical stored shapes do
                 * exist, though -- `StoreCurrencyConversionService:161-163` carries a branch for a
                 * `product_json` that decoded to a single associative line rather than a list.
                 * Measured, both directions, by `OrderReturnMalformedLineTest`.
                 */
                if ((int) ($product['return'] ?? 0) === 1) {
                    /*
                     * `GAP-1105`: THE GUARD IS IN BOTH COPIES, which is what the paragraph above
                     * already requires -- *"`?? 0` IS NOT A CHOICE MADE HERE -- IT IS THE
                     * SIBLING'S ANSWER"*, with `SecondReturnTotalTest` pinning the two so they
                     * cannot drift. `returnedAmountOf()` now refuses a non-numeric line value
                     * because the refund ceiling's goods arm always has, and the two readings of
                     * one line reached a refund. So this copy takes the same guard, in the same
                     * change, for the same reason the comment above gives.
                     */
                    $return_price += isset($product['final_price']) && is_numeric($product['final_price'])
                        ? (float) $product['final_price']
                        : 0.0;
                }
            }
        }
        /*
         * TAX IS LEFT ALONE, NOT ZEROED.  P1-INV-15 (C), under OWNER DECISION 5's "Preserve
         * correct tax and POS handling."
         *
         * This used to be `$tax_price = 0;` followed, 10 lines below, by
         * `$Order->tax_price = SetNumber($tax_price);` -- with `$tax_price` never assigned
         * anything else. So EVERY return wrote 0.00 into the order's tax column, whatever tax the
         * order had actually carried. A money column, silently destroyed by an inventory action.
         *
         * NOT RECOMPUTED, AND THAT IS THE NARROW CHOICE. Working out the tax on a partially
         * returned order means deciding how a per-order tax rate, a shipping tax component and a
         * coupon that moved the taxable base all apportion across the returned lines. Those are
         * OrderTaxDetail's question and P1-ORD-14's, not this method's, and a guess written into
         * a money column is worse than an unchanged value that is at least the truth about what
         * was charged. The column is simply no longer touched here, which is the owner's "left
         * untouched; not silently zeroed".
         *
         * `$tax_price_ind` was dead with it -- assigned once, read nowhere -- and goes too.
         */
        $coupon_price = 0;
        $order_coupon_detail = OrderCouponDetail::where('order_id', $order_id)->first();
        if (!empty($order_coupon_detail)) {
            $coupon_price = $order_coupon_detail->coupon_discount_number;
            if ($order_coupon_detail->coupon_discount_type == 'percentage') {
                $coupon_price = $return_price * $order_coupon_detail->coupon_discount_number / 100;
            }

            /*
             * `GAP-1401` -- THE SAME CAP AS `returnedAmountOf()`, IN THE SAME CHANGE.
             *
             * This is the copy that WRITES the money (`orders.return_price` and `final_price`);
             * the sibling reconstructs the base for the refund ceiling. The two have drifted
             * before -- `SecondReturnTotalTest` and `RefundReconstructionConsistencyTest` both
             * exist because of it -- so the cap lands at both or at neither.
             * `AppliedCouponDiscountCapTest::test_the_live_return_writer_takes_the_same_cap`
             * drives this door for real rather than comparing the two fragments as text.
             *
             * The note above about prorating stands unchanged: a cap is not an allocation, so the
             * flat arm still does not prorate and the percentage arm still derives its figure from
             * the returned subset. What changes is only that neither may exceed the discount the
             * order actually lost. See App\Support\Commerce\AppliedCouponDiscount.
             */
            $coupon_price = \App\Support\Commerce\AppliedCouponDiscount::cappedDeduction(
                (float) $coupon_price,
                $order_coupon_detail
            );

            /*
             * `GAP-261` / `P04-P6-04` (FIN), 2026-12-14 -- AND IT IS PRORATED ACROSS THE RETURNED
             * LINES. THE SAME RULE AS `returnedAmountOf()`, IN THE SAME CHANGE.
             *
             * OWNER DECISION: *"Refunds and returns must never produce negative payable totals.
             * Prorate actual applied discounts fairly across returned items."* This is the copy
             * that WRITES the money; the sibling reconstructs the base, and the note above records
             * that the two have drifted before, so the rule lands at both or at neither.
             *
             * THE NOTE BELOW THIS ABOUT *"it does not PRORATE the coupon across the returned
             * lines"* IS WHAT THIS SUPERSEDES -- the narrow choice the register left open until the
             * owner settled the pricing question. The floor stays exactly where it is: it is now an
             * arithmetic impossibility on an order whose applied discount was recorded, and it is
             * still the live rule for one that establishes none.
             *
             * See App\Support\Commerce\ProratedReturnDiscount for the arithmetic and the measured
             * figures.
             */
            $coupon_price = \App\Support\Commerce\ProratedReturnDiscount::deductionFor(
                (float) $return_price,
                \App\Support\Commerce\ProratedReturnDiscount::lineValueTotal((array) $product_json),
                (float) $coupon_price,
                $order_coupon_detail
            );
        }
        /*
         * GAP-261 / P04-P6-04 (FIN) -- THE RETURNED TOTAL IS FLOORED AT ZERO, SO A RETURN CAN NEVER
         * RAISE WHAT IS OWED.
         * =========================================================================================
         *
         * The subtraction above was unfloored. When the flagged lines are worth LESS than a FLAT
         * coupon the returned total is negative, and the write below is
         * `$original_total - (-c)` -- so `orders.final_price` goes UP by the coupon amount because
         * goods came back. On a `cod` order that column is the cash a driver collects at the door,
         * so this one harms the CUSTOMER, which is the opposite direction from the rest of this
         * family (P4-F082, the no-match call) and the reason it is recorded on its own.
         *
         * REACHABLE, NOT THEORETICAL, and the "names no line" guard above does not cover it because
         * a line DOES match. `AccountProfileController::order_refund_request` rescales the line it
         * refunds -- `$product['final_price'] = ($product['final_price'] * $product['qty']) /
         * $old_qty` -- so a line whose every unit has been refunded is stored as
         * `{qty: 0, final_price: 0, refunded_qty: N}`. GAP-140 stops that line being restocked or
         * stamped (`creditableReturnQty()` is 0) and deliberately left this half alone.
         * MEASURED on a two-line cod order (an emptied line, a 40.00 line, 17.50 of tax) with a
         * 10.00 flat coupon: 57.50 -> 67.50, with `return_price` written as -10.00. Reachable by the
         * owning customer, an assigned driver, a merchant holding `Manage Order`, or the operator.
         *
         * WHY A FLOOR AND NOT "SKIP THE COUPON WHEN NO LINE CONTRIBUTED VALUE". The register offered
         * both and asked for them to be measured against a real multi-line order with a flat coupon
         * first, because they differ on a PARTIAL return. Both were applied and driven:
         *
         *   skip-when-zero   the emptied-line case passes; a 5.00 line returned under the same
         *                    10.00 coupon still writes `5.00 - 10.00` and still raises the amount
         *                    owed, 62.50 -> 67.50. A line DID contribute, just less than the
         *                    coupon, so the condition never fires. 1 of 12 cases still red.
         *   floor at zero    both pass, and so do the 16 of `SecondReturnTotalTest`. 28 of 28.
         *
         * Zero is only the reachable extreme of the defect; the property that fails is "the returned
         * total is never negative", and the floor is the form that holds it everywhere.
         *
         * WHAT THE FLOOR DECIDES, SAID PLAINLY RATHER THAN LEFT TO BE REDISCOVERED. A return worth
         * less than the flat coupon now credits the customer NOTHING instead of charging them more.
         * It does not PRORATE the coupon across the returned lines -- **NO LONGER TRUE OF AN ORDER
         * WHOSE APPLIED DISCOUNT WAS RECORDED; see the dated paragraph at the end of this block** --
         * and that was the same narrow
         * choice `OrderRefundController`'s settlement already made for the same question one door
         * along -- it writes `$order->final_price = max(0.0, $grandTotal)` and records that
         * prorating is a revenue-reporting decision rather than something to guess at. An
         * un-prorated flat coupon belongs to the order as a whole, so the lines it exceeds have no
         * residual value to give back; guessing a share of it into a money column is what the tax
         * note below this refuses to do, for the same reason. The owner has since made the
         * apportionment a DECISION rather than a guess, which is what moved it.
         *
         * IT DOES NOT REPAIR AN ORDER ALREADY INFLATED BY THIS DEFECT. The register notes the figure
         * washes out of the NEXT call's reconstructed base, so a fully returned order ends on the
         * right number either way -- measured: that case passed before this change. Between the two
         * calls the merchant's screen and the driver's collection figure carry `original + c`, and
         * nothing obliges a second call ever to happen. Reconciling rows already written needs a
         * production read first and is an owner item, as P4-F082's note says of the same question.
         *
         * AND IT DOES NOT MAKE `final_price` NON-NEGATIVE IN GENERAL, which is a DIFFERENT cause and
         * is stated so the floor is not read as more than it is. When the order's stored
         * `coupon_price` exceeds what the detail row's `coupon_discount_number` takes off the
         * returned total, the subtraction below still overshoots. MEASURED on 90.00 + 40.00 of goods
         * with `coupon_price` 100.00 and a detail row whose configured number is 0.00: returning both
         * lines writes `final_price` -100.00 with `return_price` 130.00 -- identical before and after
         * this change, because the floor only catches a NEGATIVE returned total and that one is
         * positive. It is the recorded-versus-configured coupon disagreement P4-F134/F135 recorded as
         * still open, and flooring `final_price` here would hide it rather than fix it -- the same
         * reason the tax column below is left untouched instead of guessed at. GAP-261 records it.
         *
         * **THAT LAST PARAGRAPH IS HISTORY AS OF 2026-12-14 AND IS KEPT BECAUSE IT IS THE
         * MEASUREMENT THE OWNER DECIDED FROM -- DO NOT READ IT AS CURRENT.** The decision:
         * *"Refunds and returns must never produce negative payable totals. Prorate actual applied
         * discounts fairly across returned items. Preserve legacy API compatibility and historical
         * records."* Both halves are below: the deduction is now the order's APPLIED discount
         * apportioned across the lines by value (`App\Support\Commerce\ProratedReturnDiscount`,
         * at this copy of the formula and at `returnedAmountOf()`), which makes a negative total
         * arithmetically impossible on any order whose applied figure a writer recorded -- the
         * 90.00 + 40.00 fixture above now lands on 9.23 and then 0.00 -- and a row that records NO
         * applied figure keeps this paragraph's arithmetic to the cent and is REFUSED by the
         * invariant further down rather than written negative. Still not flooring: this paragraph's
         * own argument against that stands, which is why the fix is the apportionment and the
         * non-negativity rule is an invariant that correct arithmetic never reaches.
         */
        $return_price = max(0.0, $return_price - $coupon_price);

        /*
         * P4-F082 -- THE BASE IS THE ORDER'S ORIGINAL TOTAL, NOT ITS CURRENT ONE.
         * =========================================================================================
         *
         * `$return_price` above is CUMULATIVE: it sums the `final_price` of EVERY line whose
         * `return` flag is set, which is right, because `orders.return_price` records everything
         * that has ever been returned. This line then subtracted that cumulative figure from
         * `$Order->final_price` -- the total AS THE PREVIOUS RETURN ALREADY REDUCED IT. So the
         * second return subtracted the first line again, the third subtracted the first two
         * again, and the error was exactly the previously-returned value every time.
         *
         * MEASURED on two lines of 90.00 and 40.00 with 17.50 of tax, total 147.50:
         *
         *     first return  (90.00)   147.50 -  90.00 =   57.50   correct
         *     second return (40.00)    57.50 - 130.00 =  -72.50   WRONG; 17.50 is owed
         *
         * `orders.final_price` is the amount OWED -- on a `cod` order it is the cash a driver
         * collects -- so a negative value is an instruction to hand money over at the door,
         * printed on the merchant's own screen.
         *
         * THIS METHOD'S OWN DOCBLOCK ALREADY NAMED IT ("recomputes the total from the CURRENT
         * final_price rather than from an immutable base, so the money half compounds") and then
         * fixed only the SAME-LINE replay, whose guard keys on one line's return flag. Nine
         * existing tests drive this workflow and every one returns a single line, which is how a
         * defect written down in the source survived all of them.
         *
         * THE BASE IS RECONSTRUCTED, NOT STORED, and deliberately so: the original total is the
         * current `final_price` plus what earlier returns have already taken off. That needs no new
         * column and therefore no migration -- which matters, since a migration here would be a
         * production schema change requiring the owner. With no earlier return the base is the
         * current total, so the FIRST return is arithmetically what it always was; only the second and
         * later calls change. (A call that names no line never gets here: it is refused above, which is
         * also why "no earlier return" cannot be reached by a call that returned nothing.)
         *
         * "WHAT EARLIER RETURNS TOOK OFF" IS READ FROM THE LINE FLAGS, NOT FROM `return_price`, and
         * a first version of this block got that wrong. It added the stored column, on the premise
         * that `final_price + return_price` is the original total "by construction". It is not,
         * because `OrderController::order_return_request` writes `return_price = final_price` on
         * approve AND on reject -- without reducing `final_price`. After either, the next line
         * return doubled the base: on a 147.50 order returning a 90.00 line it wrote 205.00 where
         * the original code wrote 57.50, so the amount owed ROSE because goods came back. Found by
         * the PR #140 deletion audit's adversarial pass; no cited test reached it, because
         * `SecondReturnTotalTest` seeded `return_price = 0` in every case.
         *
         * The line flags are the authority because only this method ever sets one on an `orders`
         * row (the vendored AuctionProduct copy, `AuctionProductOrder.php:303`, flags the rows of a
         * different table and is dormant -- `AuctionOrderDormancyTest`), and the request flow
         * stamps `LINE_STOCK_RESTORED` and never `return`. So a flag means a return really
         * happened, and the column does not.
         *
         * `returnedAmountOf()` is the same formula as the summation below, for an earlier set of
         * lines; `SecondReturnTotalTest` pins the two against each other so they cannot drift.
         *
         * WHAT IT DOES NOT DO. It does not repair an order already driven negative by this
         * defect: for such a row `final_price + return_price` is not the original total, and a
         * silent "correction" writing a plausible number into a money column is exactly what the
         * tax note below this refuses to do. Reconciling existing damage needs a production read
         * first and is an owner item.
         *
         * THE SUMMATION ABOVE IS LEFT ALONE. It is the half this method already gets right, and
         * `SecondReturnTotalTest::test_a_flat_coupon_is_applied_once_across_two_returns` pins it
         * so a fix aimed at the base cannot be made by breaking it instead.
         */
        $alreadyTakenOff = $priorReturnedLines === []
            ? 0.0
            : self::returnedAmountOf($priorReturnedLines, $order_id, $lines);
        $original_total = (float) $Order->final_price + $alreadyTakenOff;
        $final_price = ($original_total - $return_price);

        /*
         * GAP-261 / P04-P6-04 (FIN) -- THE INVARIANT, AND IT IS AN INVARIANT RATHER THAN A CLAMP.
         * =========================================================================================
         *
         * OWNER DECISION, 2026-12-14: *"Refunds and returns must never produce negative payable
         * totals."* `App\Support\Commerce\ProratedReturnDiscount` is what makes that true --
         * `credited = R * (1 - min(D, G) / G)` cannot exceed what the returned lines are worth, so
         * on an order whose applied discount the server recorded this condition is unreachable, and
         * `ProratedReturnDiscountTest` drives the measured 90.00 + 40.00 fixture in both the
         * partial and the whole-order case to prove it.
         *
         * `max(0.0, ...)` IS NOT THE FIX AND IS NOT WHAT THIS IS. The register row rules flooring
         * out in its own words -- *"flooring `final_price` here would hide it rather than fix it"* --
         * because a negative total is the SYMPTOM of an order whose recorded figures disagree, and
         * a clamp writes a plausible number over a disagreement nobody then sees. What is left to
         * reach here is a row that establishes NO applied discount (`applied_discount_amount` NULL)
         * and whose stored total is nonetheless net of a discount no line records: there is nothing
         * to prorate, so the honest answer is to refuse the return and say so, not to guess a share
         * or to write -100.00 into the cash a driver collects.
         *
         * THE THROW IS WHAT MAKES THE REFUSAL SAFE. By this point the line flag has been saved and
         * the goods restocked, so returning in place would leave the half-applied state this
         * method's own docblock names -- goods recorded as returned, customer never credited, every
         * retry refused by the replay guard. Thrown here it unwinds `product_return()`'s
         * transaction, which is the only form that leaves the order byte-for-byte as it was; that
         * method logs the figures and answers the ordinary refusal shape, so no caller sees a 500.
         *
         * ROUNDED TO CENTS BECAUSE THE COLUMN IS. `SetNumber()` writes two decimals, so "negative"
         * means a negative cent and not a float remainder of the reconstruction; without the
         * rounding a whole-order return that lands on 0.00 through a 3.6e-15 residue would be
         * refused as a defect.
         */
        if (round($final_price, 2) < 0.0) {
            throw new \App\Support\Orders\NegativePayableTotal(
                (int) $Order->id,
                $original_total,
                (float) $return_price,
                (float) $final_price
            );
        }
        /*
         * ONE TRANSACTION AROUND THE WRITES.  P1-INV-15 (D), owner decision 5's "transaction-safe".
         *
         * The restock above and these two saves were separate autocommitted writes, while the
         * SIBLING endpoint has wrapped exactly this pair since P1-INV-02 (OrderController:950).
         * A throw between them left the goods back in stock with the order never recording the
         * return -- and because the replay guard at the top reads the line's own `return` flag
         * from `product_json`, the next attempt then credited the same goods again.
         *
         * `tax_price` is NOT in this write list any more. See the note above.
         */
        \Illuminate\Support\Facades\DB::transaction(function () use ($Order, $product_json, $return_price, $final_price, $original_total) {
            $Order->product_json = json_encode($product_json);
            $Order->return_price = SetNumber($return_price);
            $Order->final_price = SetNumber($final_price);
            /*
             * `P01-C1` limb 1 -- THIS WRITER DERIVES ITS TOTAL THROUGH THE ONE SEAM.
             * =========================================================================================
             *
             * WARN-ONLY. `assertConsistent()` would throw out of this transaction and REFUSE the
             * return, which is a material financial change reserved to the owner (`P1-ORD-02`
             * criterion 1). Nothing below moves a figure; the only effect is a log line.
             *
             * THE COMPONENTS ARE THIS SITE'S OWN DERIVATION, NOT THE ORDER'S FOUR COLUMNS, AND THAT
             * CHOICE IS THE CARE IN THIS CALL. The two statements above the invariant are
             * `$original_total = (float) $Order->final_price + $alreadyTakenOff` and
             * `$final_price = $original_total - $return_price`, and `tax_price`, `delivery_price`,
             * `coupon_price` and `product_price` are DELIBERATELY not written here at all
             * (`P1-INV-15` C: *"`tax_price` is NOT in this write list any more"*). Passing those four
             * would compare the new total against components a return never touches and mismatch by the
             * returned value on EVERY return -- a meaningless comparison that would log for ever.
             * `return_price` is already in `OrderTotalReconciler::SUBTRACTIVE_COMPONENTS`, so the two
             * figures below are the identity this writer actually asserts.
             *
             * SO WHAT IT REPORTS IS THE ROUNDING AT THE WRITE, which is the one thing the identity does
             * not cover and the one thing a cutover has to decide. `SetNumber()` is
             * `number_format($n, 2)`, so a derived total carrying a third decimal -- which the prorated
             * applied discount (`ProratedReturnDiscount`: `R * (1 - min(D, G) / G)`) routinely
             * produces -- is persisted half a cent away from what was derived. MEASURED 2026-12-16: an
             * `original_total` of 100.00 less a returned 33.335 derives 66.665 and persists `66.67`,
             * which the reconciler reports as `mismatch` with `difference` 0.0050. On the whole-cent
             * path (147.50 less 90.00) it is silent. That is the evidence `P1-ORD-02`'s cutover needs:
             * this writer cannot be made strict until the rounding is ruled on.
             *
             * The site is a literal because this write is inside the `DB::transaction()` closure --
             * measured on PHP 8.3.6, `__METHOD__` inside a closure is the string `{closure}`.
             */
            (new \App\Services\OrderTotalReconciler())->warnIfInconsistent(
                [
                    'order_total_before_returns' => $original_total,
                    'return_price' => $return_price,
                ],
                $Order->final_price,
                self::class . '::performProductReturn'
            );
            $Order->save();
        });

        $return['status'] = 'success';
        $return['message'] = 'Product return successfully.';
        return $return;
    }

    public static function payment_status()
    {
        $payment_status = [
            'Paid' => 'Paid',
            'Unpaid' => 'Unpaid',
        ];
        return $payment_status;
    }

    public function DeliveryBoy()
    {
        return $this->hasOne(
            DeliveryBoy::class,
            'id',
            'deliveryboy_id'
        );
    }

    public function CustomerData()
    {
        return $this->hasOne(Customer::class, 'id', 'customer_id');
    }

    public static function OrderActionButton($slug, $order)
    {
        return view('front_end.hooks.order_action_button', compact('order', 'slug'))->render();
    }

    public function getProductsData()
    {
        $productIds = explode(',', $this->product_id);

        $products = Product::whereIn('id', $productIds)->get();

        return $products->toArray();
    }

    public function refund()
    {
        return $this->hasOne(OrderRefund::class, 'order_id', 'id');
    }

    public function billingData()
    {
        return $this->hasOne(OrderBillingDetail::class, 'order_id', 'id');
    }


public function ShippingMethod()
{
    return $this->belongsTo(
        ShippingMethod::class,
        'delivery_id',
        'id'
    );
}

    /**
     * E13 REQUIREMENT D — the two ends of the link, both READ-ONLY.
     *
     * `replacedOrder()` is the original this order replaced. `replacementOrder()` is the order that
     * replaced this one. Neither is used to write anything; `cancelAndReplace()` sets the column
     * directly inside its transaction.
     *
     * `withoutGlobalScopes()` is NOT applied here, and that is deliberate: `Order` carries no
     * `StoreScope` and is not in `config/tenancy.php`'s `scoped_models` (CLAUDE.md), so these
     * relations add no predicate and would reach another tenant's row if one were ever linked.
     * Nothing links one — `cancelAndReplace()` refuses an original from another store before it
     * writes — and the refusal is where the control belongs, because a relation cannot express
     * "belongs to the caller's store" without knowing who is calling.
     */
    public function replacedOrder()
    {
        return $this->belongsTo(self::class, 'replaced_order_id');
    }

    public function replacementOrder()
    {
        return $this->hasOne(self::class, 'replaced_order_id');
    }

    /**
     * `DATA-007` — NARROW A QUERY OVER `orders` TO THE ROWS THAT ARE A NEW SALE.
     *
     * «عدم احتساب الطلبات التاريخية كمبيعات جديدة.» ONE predicate, in ONE place, applied by every
     * figure that reports what a store SOLD. Two populations are excluded and both are rows that
     * exist today or will:
     *
     *   1. **A REISSUE** — `replaced_order_id IS NOT NULL`. `OrderReplacement::cancelAndReplace()` cancels
     *      the original and writes a second `orders` row whose every economic value is COPIED from
     *      it, so the pair is ONE sale in two rows. Measured before this predicate existed: a
     *      250.00 sale that had been replaced reported 500.00 of gross merchandise value, and
     *      `replaced_order_id` appeared in **zero** files under `app/Support/Metrics/` or
     *      `app/Support/Analytics/` — no figure anywhere excluded it.
     *      THE ORIGINAL IS KEPT. Excluding both rows would report ZERO for a sale the customer
     *      really made, which is the error a "skip replaced orders" predicate makes.
     *      It is NOT the cancellations flag in disguise: `GrossMerchandiseValue` defaults to
     *      INCLUDING cancellations — the conventional GMV reading — and it is with that default
     *      that a reissue inflates demand by its own value every time an address is corrected.
     *   2. **AN IMPORTED HISTORICAL ORDER** — `order_source` in {@see self::NON_SALE_SOURCES}.
     *
     * THE SOURCE LIMB IS WRITTEN `IS NULL OR NOT IN (...)` AND THAT IS THE LOAD-BEARING PART.
     * In SQL `NULL NOT IN ('import')` is NULL, which is not true, so a bare `whereNotIn` would
     * DROP every order written before the column existed — the platform's whole pre-column sales
     * history — and it would do it silently, as a figure that got smaller.
     *
     * TAKES EITHER BUILDER. `Metric::orders()` hands over a `Query\Builder` (`DB::table`) while
     * the dashboard and report surfaces hand over an `Eloquent\Builder`; both support the two
     * calls used here, so one function serves both and there is no second copy to drift. The
     * columns are qualified with the table name so the predicate is safe inside a join.
     *
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *  DEPLOYMENT DEPENDENCY: THIS PREDICATE NAMES TWO COLUMNS AND DOES NOT GUARD FOR THEM.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * Found by this change's own authorization and tenancy review, which is where it belongs
     * rather than in a report nobody reads beside the code.
     *
     * `orders.replaced_order_id` (`2026_10_31_000300`) and `orders.order_source`
     * (`2026_10_28_000001`) are both additive, both guarded in their own migrations, and both in
     * `database/migrations/` — but this predicate is applied by the merchant dashboard's gross-sale
     * chart, the operator's order reports, the metric layer and two `api/admin` customer endpoints
     * the shipped Flutter app calls. So on a database where either column is MISSING, every one of
     * those surfaces answers **"Unknown column"** rather than a wrong figure.
     *
     * THAT MAKES THE ORDERING THE SAME ONE `order_source`'s MIGRATION ALREADY STATES IN CAPITALS:
     * apply the migrations before, or atomically with, this code. A `Schema::hasColumn()` guard
     * here was considered and REJECTED for that migration's own reason, which applies unchanged —
     * it would make a money figure depend on the environment, so the same release would report a
     * reissue once on one server and twice on another, with nothing to say why. A loud failure on
     * a mis-sequenced deploy is the better of the two, and this paragraph is how the person
     * sequencing it finds out.
     *
     * NOT A GLOBAL SCOPE, DELIBERATELY. `Order` is not in `config/tenancy.php`'s `scoped_models`
     * and carries no global scope at all (CLAUDE.md), and the order LIST, the order DETAIL page,
     * fulfilment, refunds and the Flutter order endpoints must all still see every row: a
     * replacement and an imported order are real orders a merchant works with. The rule is about
     * what counts as a SALE, so it is applied by the sales figures and by nothing else.
     *
     * @template TQuery of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function onlyNewSales($query)
    {
        self::withoutReissues($query);

        return $query->where(function ($source) {
            $source->whereNull('orders.order_source')
                ->orWhereNotIn('orders.order_source', self::NON_SALE_SOURCES);
        });
    }

    /**
     * `DATA-007` — THE REISSUE HALF ALONE: drop the duplicate row, keep imported history.
     *
     * The two halves of {@see self::onlyNewSales()} answer different questions and a figure needs
     * one or the other, never "both or neither":
     *
     *   - A REISSUE IS A DUPLICATE ROW. It is never legitimate to count it twice, in ANY figure —
     *     a sales chart, a customer's lifetime spend, an activity window, an average order value.
     *     Measured: a customer whose single order had been replaced showed double their lifetime
     *     spend, and the average order value computed from that sum over a count that included
     *     both rows was wrong on both inputs.
     *   - AN IMPORTED HISTORICAL ORDER IS REAL MONEY A CUSTOMER REALLY SPENT. Excluding it from a
     *     HISTORY figure would make importing a backlog look like losing it, which is the opposite
     *     of what `DATA-005` approves the import for. The owner's rule is that history must not
     *     count as a NEW SALE; a lifetime-spend figure is not one.
     *
     * So: a SALES figure asks for `onlyNewSales()`; a HISTORY figure asks for this. Choosing is
     * the caller's and each call site says which it chose and why.
     *
     * @template TQuery of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function withoutReissues($query)
    {
        return $query->whereNull('orders.replaced_order_id');
    }

    /** @param \Illuminate\Database\Eloquent\Builder $query */
    public function scopeWithoutReissues($query)
    {
        return self::withoutReissues($query);
    }

    /**
     * The same predicate as an Eloquent local scope, so `Order::newSales()->sum('final_price')`
     * reads as what it is at the dashboard and report sites.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     */
    public function scopeNewSales($query)
    {
        return self::onlyNewSales($query);
    }

    /**
     * Lock this order's row for the rest of the caller's transaction, and read it again.
     *
     * AN ORDER IN MEMORY CAN BE BEHIND ITS ROW. Another request may have moved the order since it
     * was read, and a copy from the model cache can be older still. So a decision that must hold --
     * "it is still pending, cancel it", "these goods have not gone back yet, credit them" -- is
     * taken after this call, on what the row holds while nobody else can change it.
     *
     * CALL IT FIRST IN THE TRANSACTION. MySQL answers later plain reads from the moment of the first
     * one, and every door here locks the order before it touches stock, so two of them cannot wait
     * for each other.
     *
     * A RAW READ ON PURPOSE: the model cache does not know about locks, so the Eloquent spelling can
     * be answered from the cache and then locks nothing. Changes made on this object and not saved
     * yet are kept, and `getRawOriginal()` is what the row holds.
     *
     * SQLite has no row locks, so the race itself is proved on a real server by
     * `tests/Support/Security/bin/verify-order-move-concurrency-on-mysql.php`.
     *
     * @return bool false when the row no longer exists
     */
    public function reloadForUpdate(): bool
    {
        $row = \Illuminate\Support\Facades\DB::table('orders')
            ->where('id', $this->id)
            ->where('store_id', $this->store_id)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            return false;
        }

        $unsaved = $this->getDirty();
        $this->setRawAttributes((array) $row, true);
        $this->setRawAttributes(array_merge($this->getAttributes(), $unsaved));

        /* On a file or redis store a save empties the model cache BEFORE the transaction commits, and a
           reader in between puts the old row back, for good. So the copies are dropped once more when the
           change is really in the table; a cache that fails then must not undo what was saved. */
        \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue(fn () => $this->flushCache()));

        return true;
    }

    /**
     * {@see self::reloadForUpdate()} for a door that judged a status move before its transaction.
     *
     * @return bool false when another request moved the order after it was judged. The door then
     *              writes nothing. The copy it judged may have come from the model cache, so that is
     *              emptied and the next read is the row.
     */
    public function lockForJudgedMove(): bool
    {
        $judgedOn = (string) $this->getRawOriginal('delivered_status');
        $driver = $this->driverInOffice();

        if ($this->reloadForUpdate() && (string) $this->getRawOriginal('delivered_status') === $judgedOn
            && $driver === $this->driverInOffice()) {
            return true;
        }

        $this->discardChanges();
        $this->flushCache();

        return false;
    }

    /**
     * Whose order the row says it is, when that is what lets the caller move it: a signed-in driver, or a
     * door that takes the order from its driver. For everybody else the driver may change meanwhile.
     */
    private function driverInOffice(): ?int
    {
        return auth('deliveryboy')->check() || $this->isDirty('deliveryboy_id')
            ? (int) $this->getRawOriginal('deliveryboy_id')
            : null;
    }

    /**
     * Save a status move that was judged on this copy, unless another request moved the order since.
     *
     * @param  callable(Order): void|null  $also  what has to be saved with it, or not at all
     * @return bool false when it was moved; nothing is written then
     */
    public function saveUnlessMoved(?callable $also = null): bool
    {
        return \App\Support\Database\RetriedTransaction::run(function () use ($also): bool {
            if (! $this->lockForJudgedMove() || ! $this->save()) {
                return false;
            }

            if ($also !== null) {
                $also($this);
            }

            return true;
        }, $this);
    }

    /**
     * Save a status move of `order_status_change()`, if the row still permits it.
     *
     * TWO REQUESTS CAN PASS THE FIRST QUESTION TOGETHER. Two cancels of one pending order were both
     * told yes, both wrote, and both callers then put the goods back: the stock came back twice. In
     * the same way a "confirmed" that was judged before a cancel landed brought the cancelled order
     * back to life. So the machine is asked again here, about the row, while the row is locked.
     *
     * Through `save()` and not a conditional UPDATE, because the loyalty, referral and verified
     * purchase reversals hang on the model's `updated` event and read `wasChanged()`.
     *
     * @param  mixed  $word  the status word the move was asked for with
     * @param  callable(Order): void|null  $also  what has to be saved with it, or not at all. The goods of
     *         a cancelled order used to go back in a second transaction. When that one failed the order
     *         stayed cancelled, could not be cancelled again, and the goods were gone.
     * @return string|null why the move is refused, or null when it was saved
     */
    private static function saveJudgedMove(Order $order, $word, ?callable $also = null): ?string
    {
        $status = $order->delivered_status;
        $driver = $order->driverInOffice();

        return \App\Support\Database\RetriedTransaction::run(function () use ($order, $word, $status, $driver, $also): ?string {
            if (! $order->reloadForUpdate() || $driver !== $order->driverInOffice()) {
                $order->discardChanges();

                return 'Order not found.';
            }

            $refusal = self::refuseIllegalTransition($order, $word);

            if ($refusal !== null) {
                $order->discardChanges();

                return $refusal;
            }

            $order->delivered_status = $status;

            if (! $order->save()) {
                return 'This action is not available.';
            }

            if ($also !== null) {
                $also($order);
            }

            return null;
        }, $order);
    }

    /** Paid and handed over at the counter: the shopper has nothing left to cancel. */
    public function wasSoldAtTheTill(): bool
    {
        return $this->payment_type === 'POS' || self::SOURCE_POS === $this->order_source;
    }
}
