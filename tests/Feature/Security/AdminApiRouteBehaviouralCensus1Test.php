<?php

namespace Tests\Feature\Security;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\OrderNote;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductVariant;
use App\Models\Shipping;
use App\Models\Store;
use App\Models\Tax;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A BEHAVIOURAL PERMISSION CENSUS OF 31 `api/admin/*` ROUTES — EVERY VERDICT DRIVEN, NONE GREPPED.
 * =================================================================================================
 *
 * WHY THIS IS NOT A TOKEN CENSUS, AND WHY A TOKEN CENSUS WAS ABANDONED. An earlier pass over the
 * same surface counted refusal-shaped helper names in the controller source. Three of its three
 * spot-checks were FALSE POSITIVES, and its headline figure MOVED when the list of token names was
 * widened — because these two controllers spell a refusal more than twenty different ways
 * (`callerMayActInStore`, `refuseWithoutPermission`, `refuseUnlessOperatorOwns`,
 * `refuseWithoutDeliveryPermission`, `refuseUnlessMayAdministerStoreSettings`,
 * `MerchantPermissions::allowsAny`, `OperatorCatalogueWrite::refuses`,
 * `VariantRemovalPolicy::authorize`, a bare `created_by` comparison, a `deliveryboy`-guard read …).
 * A name census cannot tell a gate that fires from a gate that is merely present, and it cannot see
 * a route whose only control is tenancy. Every row below was therefore obtained by SENDING THE
 * REQUEST with a real Sanctum bearer token and reading the answer plus the table.
 *
 * ─────────────────────────────────────────────────────────────────────────────── THE PRINCIPALS
 *
 *   1. AN UNPERMISSIONED STAFF MEMBER OF THE OWNING STORE — `makeStaff($merchant)` with
 *      `current_store` set and NO `grantPermission()` call. This is the principal that decides the
 *      verdict: `creatorId()` resolves them to their employer, so every tenant control in these
 *      controllers admits them BY DESIGN. If a route answers success to this token it is ungated IN
 *      FACT, whatever the source reads like. `test_premise_the_staff_principal_holds_nothing`
 *      proves the token really is empty-handed, so an UNGATED verdict cannot be a fixture artefact.
 *   2. THE STORE'S OWN OWNER — the positive control. Where the owner is refused BARE and served
 *      once granted the handler's own permission name, the route is a permission gate and not a
 *      blanket refusal; both drives are recorded, because "nobody got in" satisfies a one-sided
 *      test.
 *   3. A MERCHANT OF A DIFFERENT TENANT — the tenancy control, which must refuse.
 *
 *   For the three DRIVER routes a fourth principal is driven: a real `DeliveryBoy` token. Those
 *   routes refuse every `User`, owner included, and without the driver drive this file could not
 *   tell a gate from a handler that refuses everyone.
 *
 * ─────────────────────────────────────────────────────── HOW "ADMITTED" IS DECIDED, AND WHY NOT 200
 *
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}` by default, and its third
 * argument is the status code — so `error([...], 404)` puts `404` in the MESSAGE and still sends
 * 200. **A 200 is therefore not evidence of admission on this surface.** Admission is read from the
 * ENVELOPE (`status` ∈ {1, '1', 'success'}; this API uses all three spellings) and, for every route
 * with a side effect, from a RAW TABLE READ. The write observables go through `DB::table()` because
 * `Customer`, `DeliveryBoy` and `OrderNote` are in `config/tenancy.php`'s `scoped_models` and most
 * models here are `Cachable`: a plain `Model::find()` in an assertion answers against whichever
 * tenant happens to be resolved, or against a pre-write cached instance.
 *
 * ──────────────────────────────────────────────── A FALSE READING THIS FILE PRODUCED AND DISCARDED
 *
 * The first probe reported `api/admin/countries` and `api/admin/categorylist` as reachable with NO
 * token. They are not. `TestCase::withHeader()` writes `$this->defaultHeaders`, which PERSISTS for
 * the rest of the test method — so the "anonymous" requests were still carrying the last
 * principal's bearer token. Re-measured in a test of its own, with no `withHeader()` call anywhere
 * in it, both answer 401. `test_only_base_url_is_reachable_without_a_token` is that measurement,
 * and it is a separate method precisely so the header cannot leak into it.
 *
 * ────────────────────────────────────────────────────────────────────────── WHAT WAS MEASURED (31)
 *
 *   UNGATED — unpermissioned staff admitted (3): base_url, countries, get-currency-rates. None of
 *     the three destroys a row, and each is ungated for a stated reason rather than by omission:
 *     `base_url` and `countries` take no store and no id, and `get-currency-rates` is here because
 *     its READ is deliberately open; its WRITE side (it seeds thirteen `currency_rates` rows on a
 *     GET) is gated, and both halves are pinned below.
 *   GATED — unpermissioned staff refused (28): categoryproduct, createproduct, createreview,
 *     deletecategory, deletecoupon, deleteorder, deleteproduct, deleteproductbrand,
 *     deleteproductlable, deletereview/{id}, deleteshipping, deletetax, deletevariant,
 *     deliveryboysDestroy/{id}, destroyCustomer, orders/notes/delete, Top_orders, categorylist,
 *     couponlist, customer/orders, customerlist, deliveryboysIndex, get-bank-payment,
 *     get-cod-payment (permission gates); deletestore (owner-identity gate); Home,
 *     delivery-order-list, delivery-transaction (driver guard — every `User` is refused, by
 *     design).
 *   VALIDATOR_FIRST — none. Every route was driven with complete, valid input, so no verdict here
 *     rests on a validator refusal.
 *   INCONCLUSIVE_FIXTURE — none. Every drive produced a decisive envelope; the fixture below exists
 *     to make that true (a product-free, child-free category for `deletecategory`, `Setting` rows
 *     for the two payment readers, a `Syria` country row for `countries`, a second store for
 *     `deletestore`, `confirm_variant` for `deletevariant`, a `User` in the store for
 *     `createreview`, a product inside the category for `categoryproduct`).
 *
 * ──────────────────────────────── EIGHT ROWS WERE FLIPPED FROM UNGATED TO GATED ON 2026-11-25
 *
 * `deletecategory`, `deleteproduct`, `deleteproductbrand`, `deleteproductlable`, `deletereview`,
 * `categorylist`, `get-bank-payment` and `get-cod-payment` were UNGATED here and are now gated in
 * `Api\DashboardController`. Each flipped pin was rewritten rather than deleted, because the
 * measurement is still worth making in both directions: the refusal is asserted WITH the subject of
 * the door read back (the row survived, the field was withheld) AND with the admissions that make
 * that refusal mean something — a gate that refused everybody would otherwise read as a pass, which
 * is the exact mistake caught in the sibling censuses. `get-currency-rates` kept its UNGATED verdict
 * and had its write pin inverted: the seeding is now gated and the read is not.
 *
 * ─────────────────────────────── THREE MORE ROWS WERE FLIPPED FROM UNGATED TO GATED ON 2026-12-03
 *
 * `createreview` served the store's whole `User` roster — the merchant and every staff member, id
 * and name — to an employee of the tenant holding NO permission, and is now gated in
 * `Api\DashboardController::CreateReview()` on `Manage User`: the name its web twin
 * `UserController::index()` already asks for the same roster. Its pin was inverted here rather
 * than deleted, for the same reason the eight above were, and the WITHIN-TENANT legs this file has
 * no principal for — a permitted staff COLLEAGUE differing from the refused one only in holding
 * that name — are in `AdminApiWithinTenantPermissionTest::test_createreview_is_gated_on_manage_user`.
 *
 * `categoryproduct` served `Product::select('id', 'name')` for a category, and `createproduct` the
 * store's whole category tree and every `ProductVariant` row -- each with tenancy as its only
 * control, and each a projection of a list this very surface already gates: `ProductList()` and
 * `VariantList()` ask `Manage Products`, `CategoryList()` asks `Manage Product Category`. They are
 * now gated in `Api\DashboardController` on `Manage Products` and on `Create Product` -- the
 * latter the name `ProductController::create()` and the API's own write twin `AddProduct()` both
 * ask for the same form, because a read path must not allow what the write path forbids. Their
 * within-tenant legs are in `AdminApiWithinTenantPermissionTest::test_categoryproduct_is_gated_on_manage_products`
 * and `::test_createproduct_is_gated_on_create_product`.
 *
 * **A SHRINKING UNGATED SET IS NOT A LICENCE TO PARK THE NEXT ROW IN IT.** Three is what was
 * measured on this surface, not a budget; a row belongs there only while a drive says so.
 *
 * The gates themselves, their permission names and the twins they were read from live in
 * `AdminApiCatalogueDeletePermissionTest`, which also drives the leg this file has no principal for:
 * a PERMITTED STAFF COLLEAGUE, differing from the refused one only in holding the name the gate asks
 * for. The two files are the two halves of one change.
 *
 * ───────────────────────────────────────────────── EVERY PIN WAS CHECKED FOR BEING ABLE TO FAIL
 *
 * A pinned measurement that cannot fail is worth nothing — so each class of assertion was inverted
 * IN THIS FILE and re-run, without touching app code. Claiming `deletecategory` is ungated, claiming
 * `deletecoupon` is ungated, replacing `deleteproduct`'s write observable with `false`, claiming the
 * bank detail is served to the unpermissioned staff member, and claiming the unpermissioned GET
 * still seeds the FX table each turned its own test RED and nothing else: 5 failed, 27 passed. The
 * expectations were then restored and all 32 pass.
 *
 * ────────────────────────────────── THE SIX UNGATED TESTS PIN PRESENT BEHAVIOUR, AWAITING A FIX
 *
 * Every `*_is_ungated_*` method below asserts WHAT HAPPENS TODAY, so this file is green and does
 * not disturb `.github/known-test-outcomes.json`'s declared outcome set. Each one is a MEASUREMENT
 * AND NOT AN ENDORSEMENT: when a gate is added, the assertion fails and names the route, which is
 * the signal to rewrite the pin as the eight above were rewritten. The owner-limb asymmetries
 * recorded on `deletevariant`, `couponlist` and `Top_orders` are FIXTURE-visible only — production
 * hands every self-registered merchant the global `admin` role, which `Utility.php` seeds with
 * `Edit Products`, `Manage Coupon` and `Manage Order` — so they are noted, not filed as defects.
 */
class AdminApiRouteBehaviouralCensus1Test extends SecurityTestCase
{
    use RefreshDatabase;

    /** The bank detail `get-bank-payment` serves; a literal so the disclosure is provable. */
    private const BANK_DETAIL = 'IBAN SY00 1234 5678 ACCOUNT HOLDER';

    // ══════════════════════════════════════════════════════════════════════════════════ FIXTURE

    /**
     * One tenant with a row for every route in the census, plus the two other principals.
     *
     * Built FRESH for each principal of each route, so a destructive drive by one principal cannot
     * be the reason a later one reports "nothing happened".
     */
    private function ctx(): object
    {
        [$merchant, $store] = $this->makeTenant();
        $store2 = $this->makeStore($merchant);

        $category = \App\Models\Category::forceCreate([
            'name' => 'Cat ' . $this->uniqueFixtureRef(),
            'slug' => 'cat-' . $this->uniqueFixtureRef(),
            'parent_id' => 0, 'trending' => 0, 'status' => 1, 'store_id' => $store->id,
        ]);

        /* `DeleteCategory` refuses a category that still holds products (the `products.category_id`
           cascade, D13/P1-INV-12) or child categories, so the delete target must be EMPTY or the
           drive would measure that guard instead of the permission axis. */
        $emptyCategory = \App\Models\Category::forceCreate([
            'name' => 'Empty ' . $this->uniqueFixtureRef(),
            'slug' => 'empty-' . $this->uniqueFixtureRef(),
            'parent_id' => 0, 'trending' => 0, 'status' => 1, 'store_id' => $store->id,
        ]);

        $product = Product::forceCreate([
            'name' => 'Prod ' . $this->uniqueFixtureRef(),
            'slug' => 'prod-' . $this->uniqueFixtureRef(),
            'description' => 'x', 'price' => 10, 'track_stock' => 0, 'trending' => 0,
            'stock_status' => 'in_stock', 'product_stock' => 5, 'product_type' => null,
            'status' => 1, 'variant_product' => 0,
            'category_id' => $category->id,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $variant = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Red', 'sku' => 'SKU-' . $this->uniqueFixtureRef(),
            'price' => 10, 'stock' => 3, 'store_id' => $store->id,
        ]);

        /* forceCreate throughout: Coupon, Shipping, Testimonial and the rest declare a non-empty
           inherited `$fillable` that omits `store_id`, so `create()` drops the discriminator
           silently and the row lands unowned -- the trap SecurityTestCase::makeRole() documents. */
        $coupon = Coupon::forceCreate([
            'coupon_name' => 'C', 'coupon_code' => 'C' . $this->uniqueFixtureRef(),
            'coupon_type' => 'flat', 'discount_amount' => 5, 'coupon_limit' => 10,
            'store_id' => $store->id,
        ]);

        $shipping = Shipping::forceCreate([
            'name' => 'Ship', 'slug' => 'ship-' . $this->uniqueFixtureRef(),
            'description' => 'd', 'store_id' => $store->id,
        ]);

        $tax = Tax::forceCreate(['name' => 'VAT', 'store_id' => $store->id]);

        $brand = ProductBrand::forceCreate([
            'name' => 'Brand', 'slug' => 'brand-' . $this->uniqueFixtureRef(),
            'status' => 1, 'is_popular' => 0,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $label = \App\Models\ProductLabel::forceCreate([
            'name' => 'Hot', 'slug' => 'hot-' . $this->uniqueFixtureRef(),
            'status' => 1, 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        $review = Testimonial::forceCreate([
            'category_id' => null, 'product_id' => null, 'rating_no' => 5,
            'title' => 'Five', 'description' => 'd', 'username' => 'u',
            'status' => 1, 'store_id' => $store->id,
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => 'shopper-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-credential'), 'status' => 1,
            'store_id' => $store->id, 'register_type' => 'email',
        ]);

        $order = $this->makeOrder($store, ['customer_id' => $customer->id, 'is_guest' => 0]);

        $note = OrderNote::forceCreate([
            'order_id' => $order->id, 'customer_id' => $customer->id,
            'notes' => 'note text', 'note_type' => 'to_customer', 'status' => 'active',
            'store_id' => $store->id,
        ]);

        $driver = DeliveryBoy::forceCreate([
            'name' => 'Driver', 'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'), 'contact' => '0100000000',
            'profile_image' => 'uploads/profile/avatar.png', 'type' => 'deliveryboy',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        /* `GetCodPayment` and `GetBankPayment` answer "Setting Data not found!" for a store with no
           `settings` rows, which is indistinguishable from a refusal in the envelope. The rows make
           the drive conclusive AND make the disclosure provable: BANK_DETAIL is asserted by name. */
        foreach ([
            'CURRENCY' => 'USD', 'CURRENCY_NAME' => 'Dollar',
            'is_cod_enabled' => 'on', 'cod_info' => 'pay the driver', 'cod_image' => 'x.png',
            'is_bank_transfer_enabled' => 'on',
            'bank_transfer' => self::BANK_DETAIL,
            'bank_transfer_image' => 'slip.png',
        ] as $name => $value) {
            \App\Models\Setting::forceCreate([
                'name' => $name, 'value' => $value,
                'created_by' => (string) $merchant->id, 'store_id' => $store->id,
            ]);
        }

        /* `getCountries()` filters on the literal name and 404s when it finds nothing. */
        if (! \App\Models\Country::where('name', 'Syria')->exists()) {
            \App\Models\Country::forceCreate(['name' => 'Syria']);
        }

        $staff = $this->makeStaff($merchant);
        $staff->current_store = $store->id;
        $staff->save();
        $staff = User::find($staff->id);

        $foreign = $this->makeMerchant();
        $foreignStore = $this->makeStore($foreign);
        $foreign->current_store = $foreignStore->id;
        $foreign->save();
        $foreign = User::find($foreign->id);

        return (object) compact(
            'merchant', 'store', 'store2', 'category', 'emptyCategory', 'product', 'variant',
            'coupon', 'shipping', 'tax', 'brand', 'label', 'review', 'customer', 'order',
            'note', 'driver', 'staff', 'foreign', 'foreignStore'
        );
    }

    // ══════════════════════════════════════════════════════════════════════════════ THE CATALOGUE

    /**
     * Each route: the verb, the call to make, the write observable, and the permission name the
     * handler itself asks for (used only for the owner's positive control).
     *
     * @return array<string, array{0:string,1:callable,2:?callable,3:?string}>
     */
    private function catalogue(): array
    {
        return [
            'deletecategory' => ['delete',
                fn ($c) => ['/api/admin/deletecategory', ['store_id' => $c->store->id, 'category_id' => $c->emptyCategory->id]],
                fn ($c) => DB::table('categories')->where('id', $c->emptyCategory->id)->doesntExist(),
                'Delete Product Category'],

            'deletecoupon' => ['delete',
                fn ($c) => ['/api/admin/deletecoupon', ['store_id' => $c->store->id, 'coupon_id' => $c->coupon->id]],
                fn ($c) => DB::table('coupons')->where('id', $c->coupon->id)->doesntExist(),
                'Delete Coupon'],

            'deleteorder' => ['delete',
                fn ($c) => ['/api/admin/deleteorder', ['store_id' => $c->store->id, 'order_id' => $c->order->id]],
                fn ($c) => DB::table('orders')->where('id', $c->order->id)->doesntExist(),
                'Delete Order'],

            'deleteproduct' => ['delete',
                fn ($c) => ['/api/admin/deleteproduct', ['store_id' => $c->store->id, 'product_id' => $c->product->id]],
                fn ($c) => DB::table('products')->where('id', $c->product->id)->doesntExist(),
                'Delete Products'],

            'deleteproductbrand' => ['delete',
                fn ($c) => ['/api/admin/deleteproductbrand', ['store_id' => $c->store->id, 'productbrand_id' => $c->brand->id]],
                fn ($c) => DB::table('product_brands')->where('id', $c->brand->id)->doesntExist(),
                'Delete Product Brand'],

            'deleteproductlable' => ['delete',
                fn ($c) => ['/api/admin/deleteproductlable', ['store_id' => $c->store->id, 'lable_id' => $c->label->id]],
                fn ($c) => DB::table('product_labels')->where('id', $c->label->id)->doesntExist(),
                'Delete Product Label'],

            /* `Delete Testimonial`, not `Manage Review`, which is what this row used to name and is
               a permission NO ROW EXISTS FOR -- absent from `Utility::addNewData()` in both
               directions. It was inert while this row was UNGATED (the `ownerPermitted` drive is
               made only for a gated row), and gating the door is what made it matter. The name now
               matches the handler's gate and the web twin it was read from,
               `TestimonialController::destroy()`. `createreview` below named it too and was still
               ungated when that was written; it was gated on 2026-12-03 and its row now names
               `Manage User`, so no row in this catalogue names `Manage Review` any more. */
            'deletereview' => ['delete',
                fn ($c) => ['/api/admin/deletereview/' . $c->review->id, []],
                fn ($c) => DB::table('testimonials')->where('id', $c->review->id)->doesntExist(),
                'Delete Testimonial'],

            'deleteshipping' => ['delete',
                fn ($c) => ['/api/admin/deleteshipping', ['store_id' => $c->store->id, 'shipping_id' => $c->shipping->id]],
                fn ($c) => DB::table('shippings')->where('id', $c->shipping->id)->doesntExist(),
                'Delete Shipping Class'],

            /* store2, not store: the handler refuses a caller's LAST store, so the target must be
               the second one. The owner's drive really does destroy it, which is the point. */
            'deletestore' => ['delete',
                fn ($c) => ['/api/admin/deletestore', ['store_id' => $c->store2->id]],
                fn ($c) => DB::table('stores')->where('id', $c->store2->id)->doesntExist(),
                null],

            'deletetax' => ['delete',
                fn ($c) => ['/api/admin/deletetax', ['store_id' => $c->store->id, 'tax_id' => $c->tax->id]],
                fn ($c) => DB::table('taxes')->where('id', $c->tax->id)->doesntExist(),
                'Delete Tax'],

            /* `confirm_variant` echoes the variant's own name: F184's verifiable consent signal.
               Sent on every drive so a refusal is the GATE's and never the consent check's. */
            'deletevariant' => ['delete',
                fn ($c) => ['/api/admin/deletevariant', ['store_id' => $c->store->id, 'variant_id' => $c->variant->id, 'confirm_variant' => 'Red']],
                fn ($c) => DB::table('product_variants')->where('id', $c->variant->id)->doesntExist(),
                'Edit Products'],

            'deliveryboysDestroy' => ['delete',
                fn ($c) => ['/api/admin/deliveryboysDestroy/' . $c->driver->id . '?store_id=' . $c->store->id, []],
                fn ($c) => DB::table('delivery_boys')->where('id', $c->driver->id)->doesntExist(),
                'Delete Deliveryboy'],

            /* `customers` soft-deletes, so the observable is `deleted_at`, not the row's absence. */
            'destroyCustomer' => ['delete',
                fn ($c) => ['/api/admin/destroyCustomer?customer_id=' . $c->customer->id . '&store_id=' . $c->store->id, []],
                fn ($c) => DB::table('customers')->where('id', $c->customer->id)->whereNull('deleted_at')->doesntExist(),
                'Manage Customer'],

            'ordersNotesDelete' => ['delete',
                fn ($c) => ['/api/admin/orders/notes/delete', ['store_id' => $c->store->id, 'order_id' => $c->order->id, 'note_id' => $c->note->id]],
                fn ($c) => DB::table('order_notes')->where('id', $c->note->id)->doesntExist(),
                'Delete Order Note'],

            'Home' => ['get', fn ($c) => ['/api/admin/Home', []], null, null],

            'Top_orders' => ['get',
                fn ($c) => ['/api/admin/Top_orders?store_id=' . $c->store->id, []], null, 'Manage Order'],

            'base_url' => ['get', fn ($c) => ['/api/admin/base_url', []], null, null],

            'categorylist' => ['get',
                fn ($c) => ['/api/admin/categorylist?store_id=' . $c->store->id, []], null, 'Manage Product Category'],

            'categoryproduct' => ['get',
                fn ($c) => ['/api/admin/categoryproduct?store_id=' . $c->store->id . '&category_id=' . $c->category->id, []],
                null, 'Manage Products'],

            'countries' => ['get', fn ($c) => ['/api/admin/countries', []], null, null],

            'couponlist' => ['get',
                fn ($c) => ['/api/admin/couponlist?store_id=' . $c->store->id, []], null, 'Manage Coupon'],

            /* `Create Product`, SINGULAR, and the plural this row used to name is NOT A PERMISSION
               IN THIS PRODUCT -- `Utility::addNewData()` seeds `Create Product` alongside the
               plural `Edit Products` and `Delete Products`, and `Create Products` occurs nowhere.
               It was inert while this row was UNGATED, because the `ownerPermitted` drive is made
               only for a gated row; gating the door on 2026-12-03 is what made it matter. The name
               now matches the handler's gate, the web twin `ProductController::create()` and the
               API's own write twin `AddProduct()`. */
            'createproduct' => ['get',
                fn ($c) => ['/api/admin/createproduct?store_id=' . $c->store->id, []], null, 'Create Product'],

            /* `Manage User`, not `Manage Review` -- which is what this row used to name and is
               the permission NO ROW EXISTS FOR described at `deletereview` above. It was inert
               while this row was UNGATED, because the `ownerPermitted` drive is made only for a
               gated row; gating the door on 2026-12-03 is what made it matter, exactly as it did
               there. The name now matches the handler's gate and the web twin it was read from,
               `UserController::index()`. */
            'createreview' => ['get',
                fn ($c) => ['/api/admin/createreview?store_id=' . $c->store->id, []], null, 'Manage User'],

            'customerOrders' => ['get',
                fn ($c) => ['/api/admin/customer/orders?id=' . $c->customer->id . '&store_id=' . $c->store->id, []],
                null, 'Show Customer'],

            'customerlist' => ['get',
                fn ($c) => ['/api/admin/customerlist?store_id=' . $c->store->id, []], null, 'Manage Customer'],

            'deliveryOrderList' => ['get',
                fn ($c) => ['/api/admin/delivery-order-list?type=pending', []], null, null],

            'deliveryTransaction' => ['get', fn ($c) => ['/api/admin/delivery-transaction', []], null, null],

            'deliveryboysIndex' => ['get',
                fn ($c) => ['/api/admin/deliveryboysIndex?store_id=' . $c->store->id, []], null, 'Manage Deliveryboy'],

            'getBankPayment' => ['get',
                fn ($c) => ['/api/admin/get-bank-payment?store_id=' . $c->store->id, []], null, 'Manage Setting'],

            'getCodPayment' => ['get',
                fn ($c) => ['/api/admin/get-cod-payment?store_id=' . $c->store->id, []], null, 'Manage Setting'],

            /* The only GET in the census with a write observable, and it is a MONEY table. The
               permission name is the one its write side now asks for, so the `ownerPermitted` drive
               measures the seeding gate rather than nothing. */
            'getCurrencyRates' => ['get',
                fn ($c) => ['/api/admin/get-currency-rates?store_id=' . $c->store->id, []],
                fn ($c) => DB::table('currency_rates')->where('store_id', $c->store->id)->exists(),
                'Manage Setting'],
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════════════ THE HARNESS

    private function bearer(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function tokenFor($principal): string
    {
        return $principal->createToken('auth_token')->plainTextToken;
    }

    /**
     * Drive one route as one principal against a FRESH tenant, and report what happened.
     *
     * @return object{code:int, status:mixed, admitted:bool, wrote:?bool, body:string, ctx:object}
     */
    private function drive(string $route, string $who): object
    {
        /*
         * GUARD STATE DOES NOT CARRY FROM ONE DRIVE TO THE NEXT, AND THIS LINE IS NOT DEFENSIVE
         * TIDYING -- IT REPAIRS A MEASURED FALSE READING.
         *
         * Laravel keeps ONE application instance for a whole test method, so the
         * `auth(<guard>)->login($tokenable)` that `custom.auth` performs during one request is
         * still sitting in the container when the next request of the same method arrives.
         * `StoreScope::resolveTenant()` reads the DEFAULT (`web`) guard, and `DeliveryBoy` is in
         * `config/tenancy.php`'s `scoped_models` -- so on the driver drive below,
         * `$accessToken->tokenable` was narrowed by the PREVIOUS caller's store and resolved to
         * null, and `custom.auth` answered "Unauthenticated." A real driver token therefore read
         * as REFUSED by a route that serves it, which would have been recorded as the driver
         * routes refusing everyone.
         *
         * Measured, not supposed: driven alone the same driver token is SERVED (`status: 1`); driven
         * after one `User` request in the same method it reads `tokenable = NULL` and 401.
         * `User` is absent from `scoped_models`, which is why only the driver drive was corrupted
         * and why the other verdicts in this file are unaffected -- for a `User` token the morph
         * lookup carries no predicate, and `custom.auth` re-logs the right principal in before the
         * handler runs.
         *
         * BOTH LINES ARE NEEDED. `forgetGuards()` alone does not work: `auth()->login()` wrote the
         * principal into the SESSION, which also persists across requests in a test method, so a
         * freshly built `web` SessionGuard simply read it back -- measured, `auth('web')->user()`
         * still answered the previous caller's id. Flushing the session is what makes each drive
         * look like what it is meant to represent: a bare HTTP request carrying one bearer token.
         */
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        [$verb, $call, $observe] = $this->catalogue()[$route];
        $c = $this->ctx();
        $permission = $this->catalogue()[$route][3];

        $token = match ($who) {
            'staff' => $this->tokenFor($c->staff),
            'owner' => $this->tokenFor($c->merchant),
            'foreign' => $this->tokenFor($c->foreign),
            'driver' => $this->tokenFor($c->driver),
            'ownerPermitted' => (function () use ($c, $permission) {
                $this->assertNotNull($permission,
                    'ownerPermitted was asked for on a route whose handler names no permission');
                $this->grantPermission(User::find($c->merchant->id), $permission);

                return $this->tokenFor(User::find($c->merchant->id));
            })(),
        };

        [$uri, $payload] = ($call)($c);

        $response = $verb === 'get'
            ? $this->bearer($token)->getJson($uri)
            : $this->bearer($token)->deleteJson($uri, $payload);

        $status = $response->json('status');

        return (object) [
            'code' => $response->getStatusCode(),
            'status' => $status,
            // {1, '1', 'success'} -- this API spells success all three ways, and `error()` answers
            // HTTP 200 with `status: 0`, so the envelope and not the code decides.
            'admitted' => in_array($status, [1, '1', 'success'], true),
            'wrote' => $observe === null ? null : (bool) ($observe)($c),
            'body' => (string) $response->getContent(),
            'ctx' => $c,
        ];
    }

    /** The route let this principal through, and (where there is one) its side effect happened. */
    private function assertAdmitted(object $r, string $route, string $who): void
    {
        $this->assertTrue($r->admitted,
            "api/admin/{$route} refused the {$who}: " . substr($r->body, 0, 300));

        if ($r->wrote !== null) {
            $this->assertTrue($r->wrote,
                "api/admin/{$route} answered success to the {$who} but its side effect did not "
                . 'happen, so this drive proves nothing about admission');
        }
    }

    /**
     * The route refused this principal AND nothing was written.
     *
     * Both halves, because a refusal envelope over a completed write is the failure mode that
     * matters, and `assertNotSame(403)`-shaped assertions are satisfied by a 500.
     */
    private function assertRefused(object $r, string $route, string $who): void
    {
        $this->assertFalse($r->admitted,
            "api/admin/{$route} ADMITTED the {$who}: " . substr($r->body, 0, 300));

        if ($r->wrote !== null) {
            $this->assertFalse($r->wrote,
                "api/admin/{$route} refused the {$who} in the envelope but the write LANDED");
        }

        // 401 force-clears the session in the shipped Flutter app (repo-B network.dart:285-288),
        // so no authorization refusal on this surface may be one.
        $this->assertNotSame(401, $r->code,
            "api/admin/{$route} answered 401 to the {$who}, which logs merchants out of the app");

        // And it must not be a crash dressed up as a refusal.
        $this->assertLessThan(500, $r->code,
            "api/admin/{$route} answered {$r->code} to the {$who} -- that is a crash, not a gate");
    }

    /** UNGATED: the unpermissioned staff member of the owning store got in. */
    private function assertUngatedForUnpermissionedStaff(string $route): object
    {
        $r = $this->drive($route, 'staff');
        $this->assertAdmitted($r, $route, 'unpermissioned staff member');

        return $r;
    }

    /** GATED: the unpermissioned staff member was refused, and the permitted owner was not. */
    private function assertGatedForUnpermissionedStaff(string $route): object
    {
        $r = $this->drive($route, 'staff');
        $this->assertRefused($r, $route, 'unpermissioned staff member');

        return $r;
    }

    // ═══════════════════════════════════════════════════════════════════════════════════ PREMISES

    /**
     * THE PREMISE EVERY `UNGATED` VERDICT RESTS ON: the staff token really holds nothing.
     *
     * Without this, an UNGATED row could be a fixture artefact -- a principal who was accidentally
     * granted something, or a token that did not authenticate at all. All three are checked.
     */
    public function test_premise_the_staff_principal_holds_nothing(): void
    {
        $c = $this->ctx();

        $this->assertSame([], $c->staff->roles->pluck('name')->all(),
            'the census staff member holds a role, so no UNGATED verdict below means anything');

        $this->assertSame([], \App\Services\MerchantPermissions::names($c->staff, $c->store->id),
            'the census staff member carries permission names in the store being driven');

        $this->assertFalse($c->staff->isAbleTo('Manage Products'),
            'the census staff member is able to manage products');

        /* AND THE TOKEN IS A REAL, RECOGNISED TENANT PRINCIPAL, not a stranger whose refusals would
           all be tenancy. `deletecoupon` resolves the store through `creatorId()` and then refuses
           on the PERMISSION axis with a 403 -- a reply only a principal inside the tenant gets. */
        $refusal = $this->bearer($this->tokenFor($c->staff))
            ->deleteJson('/api/admin/deletecoupon', [
                'store_id' => $c->store->id, 'coupon_id' => $c->coupon->id,
            ]);

        $refusal->assertStatus(403);
        $this->assertSame('You do not have permission to perform this action.',
            $refusal->json('message'),
            'the staff token was not refused on the permission axis, so it may not be resolving '
            . 'into the tenant at all and every verdict in this file would be about tenancy');
    }

    /**
     * ONE of these 31 routes is reachable with NO Authorization header: `base_url`, whose
     * declaration carries `AdminApiLog` alone (routes/api.php:214). The other 30 all carry
     * `custom.auth`, which refuses a missing bearer token with 401 before the handler runs.
     *
     * NO `withHeader()` CALL APPEARS IN THIS METHOD, deliberately: `defaultHeaders` persists for a
     * whole test method, and the first version of this census measured four "anonymous" requests
     * that were still carrying the previous principal's token. Two of them read as 200.
     */
    public function test_only_base_url_is_reachable_without_a_token(): void
    {
        $this->assertSame(1, $this->getJson('/api/admin/base_url')->json('status'),
            'api/admin/base_url no longer answers an anonymous caller -- if it has been placed '
            . 'behind custom.auth, delete this pin rather than re-opening the route');

        foreach ([
            '/api/admin/countries',
            '/api/admin/categorylist?store_id=1',
            '/api/admin/Home',
            '/api/admin/get-bank-payment?store_id=1',
        ] as $uri) {
            $this->getJson($uri)->assertStatus(401);
        }
    }

    // ══════════════════════════════════════════════ GATED ON 2026-11-25 -- THE FIVE FLIPPED DELETES

    /*
     * EACH OF THE FIVE BELOW WAS AN `*_is_ungated_*` PIN AND IS NOW A GATE PIN, and each is written
     * in the same three parts, because the refusal alone is satisfied by a gate that admits nobody:
     *
     *   1. the unpermissioned staff member is refused with an explicit 403 AND the row they aimed at
     *      is read back out of the table, so "nothing was deleted" is asserted and not assumed;
     *   2. the store's own OWNER, holding nothing, is admitted and the delete lands -- which is what
     *      proves the fixture is deletable and the door still works, and is also the regression this
     *      family has produced twice (a permission-only gate locks the owner out of their own store);
     *   3. a principal granted the gate's OWN permission name is admitted and the delete lands.
     *
     * The permitted-COLLEAGUE leg -- a staff member differing from the refused one only in holding
     * the name -- is the sharpest control of all and lives in
     * `AdminApiCatalogueDeletePermissionTest`, which has a principal for it; this file's harness
     * grants only to the owner.
     */

    /**
     * GATED (was UNGATED until 2026-11-25). `Delete Product Category`, the name
     * `CategoryController::destroy()` uses -> 403 through `callerMayActInStore()`, placed below
     * `resolveOwnedStore()` and above the row lookup.
     *
     * WHAT THE PIN USED TO SAY, because the history is the evidence: an unpermissioned staff member
     * of the owning store DELETED a category, the only control being tenancy, which admits every
     * employee of the merchant through `creatorId()`. Two integrity guards did fire -- the handler
     * refuses a category holding products (the `products.category_id` cascade) or child categories --
     * so the loss was bounded; it was still an unpermissioned irreversible delete, and `categories`
     * has no soft delete.
     */
    public function test_deletecategory_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletecategory');
        $this->assertSame(403, $r->code, 'the category refusal is no longer a 403');
        $this->assertTrue(
            DB::table('categories')->where('id', $r->ctx->emptyCategory->id)->exists(),
            'the envelope refused the unpermissioned staff member and the category is GONE'
        );

        $this->assertAdmitted($this->drive('deletecategory', 'owner'), 'deletecategory', 'owner');
        $this->assertAdmitted($this->drive('deletecategory', 'ownerPermitted'), 'deletecategory', 'permitted owner');
        $this->assertRefused($this->drive('deletecategory', 'foreign'), 'deletecategory', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-11-25), AND IT WAS THE WORST ROW IN THAT GROUP. `Delete
     * Products`, the name `ProductController::destroy()` uses -> 403 through
     * `callerMayActInStore()`, below BOTH existing controls.
     *
     * WHAT THE PIN USED TO SAY: an unpermissioned staff member DESTROYED a product -- the row, its
     * `product_images`, every `carts` and `wishlists` line referencing it, and its image files on
     * disk. Irreversible, no soft delete, no audit row. The handler's only checks were
     * `OperatorCatalogueWrite::refuses()` (which withdraws this door from the PLATFORM OPERATOR --
     * the opposite axis) and `resolveOwnedStore()`, which is tenancy.
     *
     * THE OPERATOR STILL GETS F206'S OWN REFUSAL and not this gate's, because the new gate is below
     * that one; pinned by `AdminApiCatalogueDeletePermissionTest`.
     */
    public function test_deleteproduct_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deleteproduct');
        $this->assertSame(403, $r->code, 'the product refusal is no longer a 403');
        $this->assertTrue(
            DB::table('products')->where('id', $r->ctx->product->id)->exists(),
            'the envelope refused the unpermissioned staff member and the product is GONE'
        );

        $this->assertAdmitted($this->drive('deleteproduct', 'owner'), 'deleteproduct', 'owner');
        $this->assertAdmitted($this->drive('deleteproduct', 'ownerPermitted'), 'deleteproduct', 'permitted owner');
        $this->assertRefused($this->drive('deleteproduct', 'foreign'), 'deleteproduct', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-11-25). `Delete Product Brand`
     * (`ProductBrandController::destroy()`) -> 403. The tenancy controls are unchanged:
     * `resolveOwnedStore()` for the store and `ownedStoreIds()` for the row, which stays
     * tenant-wide because brands are stamped with the caller's `current_store`.
     */
    public function test_deleteproductbrand_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deleteproductbrand');
        $this->assertSame(403, $r->code, 'the brand refusal is no longer a 403');
        $this->assertTrue(
            DB::table('product_brands')->where('id', $r->ctx->brand->id)->exists(),
            'the envelope refused the unpermissioned staff member and the brand is GONE'
        );

        $this->assertAdmitted($this->drive('deleteproductbrand', 'owner'), 'deleteproductbrand', 'owner');
        $this->assertAdmitted($this->drive('deleteproductbrand', 'ownerPermitted'), 'deleteproductbrand', 'permitted owner');
        $this->assertRefused($this->drive('deleteproductbrand', 'foreign'), 'deleteproductbrand', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-11-25). `Delete Product Label`
     * (`ProductLabelController::destroy()`) -> 403. Same shape as the brand deleter.
     */
    public function test_deleteproductlable_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deleteproductlable');
        $this->assertSame(403, $r->code, 'the label refusal is no longer a 403');
        $this->assertTrue(
            DB::table('product_labels')->where('id', $r->ctx->label->id)->exists(),
            'the envelope refused the unpermissioned staff member and the label is GONE'
        );

        $this->assertAdmitted($this->drive('deleteproductlable', 'owner'), 'deleteproductlable', 'owner');
        $this->assertAdmitted($this->drive('deleteproductlable', 'ownerPermitted'), 'deleteproductlable', 'permitted owner');
        $this->assertRefused($this->drive('deleteproductlable', 'foreign'), 'deleteproductlable', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-11-25). `Delete Testimonial`
     * (`TestimonialController::destroy()`) -> 403.
     *
     * `DeleteReview($id)` takes the id from the PATH, loads the `Testimonial`, and derives the store
     * FROM THE ROW -- so the tenancy repair (GAP-242) holds, another tenant is refused, and the
     * permission gate is evaluated against the store that owns the review rather than against any
     * request input. Before the gate there was no permission axis at all: any employee destroyed any
     * of their employer's reviews, and `testimonials` has no soft delete.
     *
     * THE FOREIGN REFUSAL IS STILL `Review not found.`, in the `error()` envelope, which is the same
     * body "no such review" gets -- deliberately, so the door is not an existence oracle. That is
     * only true while the permission gate sits BELOW the tenancy predicate.
     */
    public function test_deletereview_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletereview');
        $this->assertSame(403, $r->code, 'the review refusal is no longer a 403');
        $this->assertTrue(
            DB::table('testimonials')->where('id', $r->ctx->review->id)->exists(),
            'the envelope refused the unpermissioned staff member and the review is GONE'
        );

        $this->assertAdmitted($this->drive('deletereview', 'owner'), 'deletereview', 'owner');
        $this->assertAdmitted($this->drive('deletereview', 'ownerPermitted'), 'deletereview', 'permitted owner');

        $foreign = $this->drive('deletereview', 'foreign');
        $this->assertRefused($foreign, 'deletereview', 'other tenant');
        $this->assertStringContainsString('Review not found.', $foreign->body,
            'a merchant of another tenant is no longer refused by the TENANCY predicate, so the '
            . 'permission gate has been placed above it and the door now says which reviews exist');
    }

    // ════════════════════════════════════════════════════════ UNGATED (6) -- MEASURED, NOT WANTED

    /**
     * UNGATED, and the only route of the 31 with no `custom.auth` either -- see
     * `test_only_base_url_is_reachable_without_a_token`. It discloses the upload base URL and the
     * application URL and nothing tenant-specific, which is why it is last in the ranking rather
     * than first.
     */
    public function test_base_url_is_ungated_for_unpermissioned_staff(): void
    {
        $this->assertUngatedForUnpermissionedStaff('base_url');
        $this->assertAdmitted($this->drive('base_url', 'owner'), 'base_url', 'owner');

        /* No tenancy assertion: the handler reads no store, so "another tenant" is not a question
           it can answer. Recorded rather than asserted, so the absence is deliberate. */
        $this->assertTrue($this->drive('base_url', 'foreign')->admitted,
            'premise: base_url is store-independent and serves every authenticated caller');
    }

    /**
     * GATED (was UNGATED until 2026-11-25). `Manage Product Category`, the name
     * `CategoryController::index()` uses for the same screen -> 403.
     *
     * WHAT THE PIN USED TO SAY: the store's whole category tree, paginated, to any employee.
     * Tenancy held (another tenant gets 403 through `storeAccessDenied()`) and there was no
     * permission axis -- while the SIX SIBLING list endpoints in the same controller all had one:
     * `ProductList` and `VariantList` on `Manage Products`, `CouponList` on `Manage Coupon`/`Show
     * Coupon`, `ShippingList` on `Manage Shipping Class`, `TaxList` on `Manage Tax`, `ReviewList` on
     * `Manage Testimonial`. It was a gap in one of seven, not a design the surface took.
     *
     * BOTH REFUSALS ON THIS DOOR ARE 403, so the CODE cannot tell the tenancy refusal from the
     * permission one and the MESSAGE is asserted instead: `storeAccessDenied()` says "access this
     * store", the permission gate says "perform this action". A foreign tenant must keep the former,
     * which is only true while the gate sits below the tenancy control.
     *
     * The gate is `callerMayActInStore()` and not `refuseWithoutPermission()`, which is the split the
     * six siblings already have: the three oldest use the helper with NO OWNER LIMB, which is why
     * `couponlist` and `Top_orders` below refuse the store's own BARE owner, and the three newest use
     * the owner-limbed one. The owner drive here asserts the new door took the latter.
     */
    public function test_categorylist_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('categorylist');
        $this->assertSame(403, $r->code, 'the categorylist refusal is no longer a 403');
        $this->assertStringContainsString('perform this action', $r->body,
            'the unpermissioned staff member was refused by something other than the permission '
            . 'gate, so this row is measuring the wrong control');

        $owner = $this->drive('categorylist', 'owner');
        $this->assertAdmitted($owner, 'categorylist', 'bare store owner');
        $this->assertStringContainsString($owner->ctx->category->name, $owner->body,
            'the owner was admitted and the tree came back WITHOUT their category, so the refusal '
            . 'above is not evidence that anything is being withheld');

        $this->assertAdmitted($this->drive('categorylist', 'ownerPermitted'), 'categorylist', 'permitted owner');

        $foreign = $this->drive('categorylist', 'foreign');
        $this->assertRefused($foreign, 'categorylist', 'other tenant');
        $this->assertStringContainsString('access this store', $foreign->body,
            'a merchant of another tenant is no longer refused by the TENANCY control, so the '
            . 'permission gate has been placed above it');
    }

    /**
     * GATED (was UNGATED until 2026-12-03). Every product id and name in a category.
     *
     * WHAT THE PIN USED TO SAY: that list came back to a staff member of the owning store holding
     * NO permission at all, with tenancy as the only control -- while `ProductList()`, the same
     * `products` rows unfiltered, has asked `Manage Products` since it was written. A per-category
     * projection of a gated list cannot be weaker than the list, so the door now takes the list's
     * own name. The gate sits ABOVE this handler's validator, like `AddProduct()`'s on the same
     * resource, so the refusal below cannot be a validator's.
     */
    public function test_categoryproduct_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('categoryproduct');
        $this->assertSame(403, $r->code, 'the categoryproduct refusal is no longer a 403');
        $this->assertStringContainsString('perform this action', $r->body,
            'the unpermissioned staff member was refused by something other than the permission '
            . 'gate -- the tenancy limb and the validator both answer HTTP 200 through `error()` -- '
            . 'so this row is measuring the wrong control');
        $this->assertStringNotContainsString($r->ctx->product->name, $r->body,
            'the refusal body still carries the catalogue this door serves');

        $owner = $this->drive('categoryproduct', 'owner');
        $this->assertAdmitted($owner, 'categoryproduct', 'bare store owner');
        $this->assertStringContainsString($owner->ctx->product->name, $owner->body,
            'the owner was admitted and the catalogue came back WITHOUT their product, so the '
            . 'refusal above is not evidence that anything is being withheld');

        $this->assertAdmitted($this->drive('categoryproduct', 'ownerPermitted'), 'categoryproduct', 'permitted owner');
        $this->assertRefused($this->drive('categoryproduct', 'foreign'), 'categoryproduct', 'other tenant');
    }

    /**
     * UNGATED BY DESIGN, and recorded so the census is complete rather than because it is a finding.
     * `getCountries()` takes no store and no id: it returns the `Syria` row of a reference table.
     * A token is still required (`custom.auth`).
     */
    public function test_countries_is_ungated_for_unpermissioned_staff(): void
    {
        $this->assertUngatedForUnpermissionedStaff('countries');
        $this->assertAdmitted($this->drive('countries', 'owner'), 'countries', 'owner');
        $this->assertTrue($this->drive('countries', 'foreign')->admitted,
            'premise: countries is reference data and serves every authenticated caller');
    }

    /**
     * GATED (was UNGATED until 2026-12-03). The category and variant pickers for the
     * product-create form.
     *
     * WHAT THE PIN USED TO SAY: the store's whole category tree and every `ProductVariant` row came
     * back to a staff member holding NO permission -- both of them lists this surface gates
     * elsewhere, `CategoryList()` on `Manage Product Category` and `VariantList()` on
     * `Manage Products`, so the form that bundles them was the weakest door to the same two sets.
     *
     * The name is `Create Product`, which is neither of those two on purpose: this is the API's
     * half of `ProductController::create()`, gated there on the same name its own `store()` write
     * uses, and the API's write twin `AddProduct()` asks it too. A read path must not allow what
     * the write path forbids, and an any-of gate naming the two list permissions would have been
     * WIDER than either list.
     */
    public function test_createproduct_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('createproduct');
        $this->assertSame(403, $r->code, 'the createproduct refusal is no longer a 403');
        $this->assertStringContainsString('perform this action', $r->body,
            'the unpermissioned staff member was refused by something other than the permission '
            . 'gate -- this handler answers HTTP 200 through `error()` for a missing store, an '
            . 'empty category list and a missing theme json alike -- so this row is measuring the '
            . 'wrong control');
        $this->assertStringNotContainsString($r->ctx->category->name, $r->body,
            'the refusal body still carries the category tree this door serves');
        $this->assertStringNotContainsString($r->ctx->variant->variant, $r->body,
            'the refusal body still carries the variant rows `VariantList()` refuses them');

        $owner = $this->drive('createproduct', 'owner');
        $this->assertAdmitted($owner, 'createproduct', 'bare store owner');
        $this->assertStringContainsString($owner->ctx->category->name, $owner->body,
            'the owner was admitted and the tree came back WITHOUT their category, so the refusal '
            . 'above is not evidence that anything is being withheld');
        $this->assertStringContainsString($owner->ctx->variant->variant, $owner->body,
            'the owner was admitted and the variant list came back WITHOUT their variant, so the '
            . 'second absence asserted above has no control either');

        $this->assertAdmitted($this->drive('createproduct', 'ownerPermitted'), 'createproduct', 'permitted owner');
        $this->assertRefused($this->drive('createproduct', 'foreign'), 'createproduct', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-12-03). `CreateReview` returns the id and name of every `User`
     * whose `current_store` is this store -- the merchant and their whole staff roster.
     *
     * WHAT THE PIN USED TO SAY: that roster came back to a staff member of the owning store holding
     * NO permission at all, with tenancy as the only control -- and tenancy admits every employee
     * of the merchant by design. Not shopper PII (no `customers` row is read, and no address, no
     * e-mail and no login state are served), so it was a roster disclosure and a low-severity one;
     * what made it a gap rather than a shrug is that the repository had already taken the judgement
     * on this exact data, `UserController::index()` gating the same roster on `Manage User`.
     *
     * The handler now asks that name through `callerMayActInStore()`, BELOW the tenancy control, so
     * the two refusals stay distinguishable and each leg below keys on its own: the tenancy limb
     * answers `error()` -- HTTP 200 with `{status: 0}` and `Store not found!` -- and the permission
     * gate an explicit 403. A status code alone could not tell them apart.
     */
    public function test_createreview_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('createreview');
        $this->assertSame(403, $r->code, 'the createreview refusal is no longer a 403');
        $this->assertStringContainsString('perform this action', $r->body,
            'the unpermissioned staff member was refused by something other than the permission '
            . 'gate -- the tenancy limb above answers `Store not found!` at HTTP 200 -- so this row '
            . 'is measuring the wrong control');
        $this->assertNull(json_decode($r->body, true)['data']['users'] ?? null,
            'the refusal envelope still carries the roster this door serves');
        $this->assertStringNotContainsString($r->ctx->staff->name, $r->body,
            'the refused staff member read their own name out of the refusal body');

        $owner = $this->drive('createreview', 'owner');
        $this->assertAdmitted($owner, 'createreview', 'bare store owner');
        $this->assertNotEmpty(json_decode($owner->body, true)['data']['users'] ?? [],
            'the owner was admitted and the roster came back EMPTY, so the refusal above is not '
            . 'evidence that anything is being withheld');

        $this->assertAdmitted($this->drive('createreview', 'ownerPermitted'), 'createreview', 'permitted owner');

        $foreign = $this->drive('createreview', 'foreign');
        $this->assertRefused($foreign, 'createreview', 'other tenant');
        $this->assertStringContainsString('Store not found', $foreign->body,
            'a merchant of another tenant is no longer refused by the TENANCY control, so the '
            . 'permission gate has been placed above it');
    }

    /**
     * GATED (was UNGATED until 2026-11-25), AND IT SERVES THE STORE'S BANK DETAILS.
     * `refuseUnlessMayAdministerStoreSettings()` -> 403: operator, tenant owner, or `Manage Setting`.
     *
     * WHAT THE PIN USED TO SAY: `GetBankPayment` returned `bank_transfer` -- the free-text account /
     * IBAN block a shopper is told to pay into -- plus the uploaded transfer-slip image path, to any
     * employee of the tenant. Its WRITE twin, `BankPayment`, was ALREADY gated by this exact
     * predicate, and so was the READ twin one resource over, `GetStripePayment` -- so on this one
     * resource a staff member could read the payment configuration they may not change.
     *
     * THE DISCLOSURE IS ASSERTED IN BOTH DIRECTIONS BY NAME. The refused drive must not carry
     * `BANK_DETAIL`; the owner's drive must. Without the second half, "the bank detail is absent"
     * would pass on an empty payload, a 500, or a handler that serves nobody.
     */
    public function test_get_bank_payment_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('getBankPayment');
        $this->assertSame(403, $r->code, 'the bank-reader refusal is no longer a 403');
        $this->assertStringNotContainsString(self::BANK_DETAIL, $r->body,
            "LEAK: the store's bank details reached an unpermissioned staff member");

        $owner = $this->drive('getBankPayment', 'owner');
        $this->assertAdmitted($owner, 'getBankPayment', 'owner');
        $this->assertStringContainsString(self::BANK_DETAIL, $owner->body,
            'the owner was admitted and the bank detail was NOT in the payload, so the absence '
            . 'asserted above is the fixture and not the gate');

        $this->assertAdmitted($this->drive('getBankPayment', 'ownerPermitted'), 'getBankPayment', 'permitted owner');
        $this->assertRefused($this->drive('getBankPayment', 'foreign'), 'getBankPayment', 'other tenant');
    }

    /**
     * GATED (was UNGATED until 2026-11-25). The COD payment configuration, same predicate and same
     * history as the bank reader; its write twin `CodPayment` was already gated.
     */
    public function test_get_cod_payment_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('getCodPayment');
        $this->assertSame(403, $r->code, 'the COD-reader refusal is no longer a 403');
        $this->assertStringNotContainsString('pay the driver', $r->body,
            'the COD payment configuration reached an unpermissioned staff member');

        $owner = $this->drive('getCodPayment', 'owner');
        $this->assertAdmitted($owner, 'getCodPayment', 'owner');
        $this->assertStringContainsString('pay the driver', $owner->body,
            'the owner was admitted and the COD instruction was NOT in the payload, so the absence '
            . 'asserted above is the fixture and not the gate');

        $this->assertAdmitted($this->drive('getCodPayment', 'ownerPermitted'), 'getCodPayment', 'permitted owner');
        $this->assertRefused($this->drive('getCodPayment', 'foreign'), 'getCodPayment', 'other tenant');
    }

    /**
     * STILL UNGATED ON ITS READ, AND NO LONGER A GET THAT WRITES FOR AN UNPERMISSIONED CALLER.
     * =============================================================================================
     *
     * `getCurrencyRatesApi` has a tenancy gate and no permission axis ON THE READ. When the store
     * holds no `currency_rates` rows it SEEDS THIRTEEN -- USD, EUR, SYP, LBP, IQD, EGP, JOD, SAR,
     * AED, KWD, QAR, BHD, OMR -- each with `rate_per_usd = 1` and `is_active = 1`, stamped
     * `created_by` = the caller. `rate_per_usd` is the divisor every displayed price is converted
     * through, so until 2026-11-25 a read request by a principal holding nothing established the
     * store's FX table, with the Syrian pound at parity with the dollar. THAT HALF IS NOW GATED, on
     * `StoreSettingsAccess::permits()` -- the predicate its own write twins (`update-currency-rate`,
     * `toggle-currency-status`, and the web `CurrencyRateController::update()`) already use.
     *
     * THE READ IS DELIBERATELY STILL OPEN, which is why this row keeps its UNGATED verdict rather
     * than moving to the gated list. The web twin of the read, `CurrencyRateController::index()`
     * (`routes/web.php:201`), carries `auth` and no permission at all, so a 403 here would make the
     * API narrower than a screen the merchant's staff can already open, on a path the shipped app
     * calls uncommented. Withdrawing a live capability is a separate product decision. The payload
     * discloses nothing the storefront does not already show a shopper.
     *
     * THE WRITE ONLY EVER FIRED ON AN EMPTY TABLE -- an existing rate is never overwritten -- so it
     * was a first-touch write and not a repricing, and for every store created through the product
     * the rows already exist (`StoreController:211` / `:367`). The premise below proves the table was
     * empty first; without it the assertion would pass on rows the fixture had created. The
     * permitted drive is the positive control: it proves the seeding still works, so the zero
     * asserted for the unpermissioned caller is the gate and not a handler that can no longer seed.
     */
    public function test_get_currency_rates_read_is_ungated_but_the_seeding_write_is_gated(): void
    {
        $this->assertCurrencyRatesIsMigrated();

        [$verb, $call, $observe] = $this->catalogue()['getCurrencyRates'];
        $c = $this->ctx();

        $this->assertSame(0,
            DB::table('currency_rates')->where('store_id', $c->store->id)->count(),
            'premise: the store must start with no rates, or the write below is the fixture\'s');

        [$uri] = ($call)($c);
        $response = $this->bearer($this->tokenFor($c->staff))->getJson($uri);

        $this->assertSame(1, $response->json('status'),
            'api/admin/get-currency-rates now REFUSES the unpermissioned staff member. Only its '
            . 'seeding write was meant to be gated; a refusal here is narrower than the web twin '
            . 'and is a new refusal on a path the shipped app calls: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame(0,
            DB::table('currency_rates')->where('store_id', $c->store->id)->count(),
            'the unpermissioned GET seeded the FX table. `rate_per_usd` is the divisor every '
            . 'displayed price is converted through, and this caller holds nothing');

        /* THE POSITIVE CONTROL. Same request, same fixture, same tenant; the owner differs only in
           being able to administer the store's settings, and the thirteen rows appear. */
        $owner = $this->drive('getCurrencyRates', 'owner');
        $this->assertAdmitted($owner, 'getCurrencyRates', 'owner');

        $rates = DB::table('currency_rates')->where('store_id', $owner->ctx->store->id)->get();

        $this->assertCount(13, $rates,
            'the owner was admitted and the FX table was NOT seeded, so this handler can no longer '
            . 'seed at all and the zero asserted above measures nothing');

        $this->assertEqualsWithDelta(1.0, (float) $rates->firstWhere('currency_code', 'SYP')->rate_per_usd, 0.0001,
            'premise: the seeded Syrian-pound rate really is parity with the dollar');

        $this->assertAdmitted($this->drive('getCurrencyRates', 'ownerPermitted'), 'getCurrencyRates', 'permitted owner');
        $this->assertRefused($this->drive('getCurrencyRates', 'foreign'), 'getCurrencyRates', 'other tenant');
    }

    // ═════════════════════════════════════════════════════════════════════════ GATED (25)

    /** GATED. `callerMayActInStore(['Delete Coupon','Manage Coupon'])` -> 403, above the row lookup. */
    public function test_deletecoupon_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletecoupon');
        $this->assertSame(403, $r->code, 'the coupon refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deletecoupon', 'owner'), 'deletecoupon', 'owner');
        $this->assertAdmitted($this->drive('deletecoupon', 'ownerPermitted'), 'deletecoupon', 'permitted owner');
        $this->assertRefused($this->drive('deletecoupon', 'foreign'), 'deletecoupon', 'other tenant');
    }

    /** GATED. `Delete Order` through `MerchantPermissions::allowsAny()`, with an owner limb -> 403. */
    public function test_deleteorder_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deleteorder');
        $this->assertSame(403, $r->code, 'the order-delete refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deleteorder', 'owner'), 'deleteorder', 'owner');
        $this->assertAdmitted($this->drive('deleteorder', 'ownerPermitted'), 'deleteorder', 'permitted owner');
        $this->assertRefused($this->drive('deleteorder', 'foreign'), 'deleteorder', 'other tenant');
    }

    /** GATED. `Delete Shipping Class` / `Manage Shipping Class` -> 403. */
    public function test_deleteshipping_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deleteshipping');
        $this->assertSame(403, $r->code, 'the shipping refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deleteshipping', 'owner'), 'deleteshipping', 'owner');
        $this->assertAdmitted($this->drive('deleteshipping', 'ownerPermitted'), 'deleteshipping', 'permitted owner');
        $this->assertRefused($this->drive('deleteshipping', 'foreign'), 'deleteshipping', 'other tenant');
    }

    /**
     * GATED. `Delete Tax` / `Manage Tax` -> 403, and this is the money one in the tax family:
     * `tax_methods.tax_id` is ON DELETE CASCADE against `taxes.id`, so the delete would destroy
     * every `tax_rate` beneath the application.
     */
    public function test_deletetax_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletetax');
        $this->assertSame(403, $r->code, 'the tax refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deletetax', 'owner'), 'deletetax', 'owner');
        $this->assertAdmitted($this->drive('deletetax', 'ownerPermitted'), 'deletetax', 'permitted owner');
        $this->assertRefused($this->drive('deletetax', 'foreign'), 'deletetax', 'other tenant');
    }

    /**
     * GATED, BY A PERMISSION-ONLY PREDICATE WITH NO OWNER LIMB, which is worth recording because it
     * is the one shape in this census that refuses the store's own owner.
     *
     * `MerchantPermissions::allowsAny($user, ['Edit Products'], $store->id)` with no
     * `callerIsStoreOwner()` first, so a BARE owner is refused too -- measured, and asserted below
     * so the asymmetry cannot drift silently. NOT a production defect: `Utility.php` seeds
     * `Edit Products` onto the global `admin` role every self-registered merchant holds; it is
     * visible here only because `makeMerchant()` creates a user with no role at all.
     *
     * The refusal is HTTP 200 with `{status: 0, data.message: "Permission denied."}` -- `error()`,
     * not a 403 -- so a client that reads the status code alone sees success.
     */
    public function test_deletevariant_is_gated_and_also_refuses_the_bare_owner(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletevariant');

        $this->assertSame(200, $r->code,
            'the variant refusal is no longer the HTTP-200 `error()` envelope; re-read the handler');
        $this->assertStringContainsString('Permission denied.', $r->body);

        $bare = $this->drive('deletevariant', 'owner');
        $this->assertRefused($bare, 'deletevariant', 'bare store owner');

        $this->assertAdmitted($this->drive('deletevariant', 'ownerPermitted'), 'deletevariant', 'permitted owner');
        $this->assertRefused($this->drive('deletevariant', 'foreign'), 'deletevariant', 'other tenant');
    }

    /** GATED. `refuseUnlessOperatorOwns()` then `Delete Deliveryboy` -> 403. */
    public function test_deliveryboys_destroy_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deliveryboysDestroy');
        $this->assertSame(403, $r->code, 'the driver-delete refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deliveryboysDestroy', 'owner'), 'deliveryboysDestroy', 'owner');
        $this->assertAdmitted($this->drive('deliveryboysDestroy', 'ownerPermitted'), 'deliveryboysDestroy', 'permitted owner');
        $this->assertRefused($this->drive('deliveryboysDestroy', 'foreign'), 'deliveryboysDestroy', 'other tenant');
    }

    /**
     * GATED. `Manage Customer` -> 403, above the customer lookup so the 404 branch is not an
     * existence oracle. The highest-value PII write on this surface, and it is closed.
     */
    public function test_destroy_customer_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('destroyCustomer');
        $this->assertSame(403, $r->code, 'the customer-delete refusal is no longer a 403');

        $this->assertAdmitted($this->drive('destroyCustomer', 'owner'), 'destroyCustomer', 'owner');
        $this->assertAdmitted($this->drive('destroyCustomer', 'ownerPermitted'), 'destroyCustomer', 'permitted owner');
        $this->assertRefused($this->drive('destroyCustomer', 'foreign'), 'destroyCustomer', 'other tenant');
    }

    /** GATED. `Delete Order Note` -> 403, above both lookups. */
    public function test_orders_notes_delete_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('ordersNotesDelete');
        $this->assertSame(403, $r->code, 'the note-delete refusal is no longer a 403');

        $this->assertAdmitted($this->drive('ordersNotesDelete', 'owner'), 'ordersNotesDelete', 'owner');
        $this->assertAdmitted($this->drive('ordersNotesDelete', 'ownerPermitted'), 'ordersNotesDelete', 'permitted owner');
        $this->assertRefused($this->drive('ordersNotesDelete', 'foreign'), 'ordersNotesDelete', 'other tenant');
    }

    /**
     * GATED, BY OWNER IDENTITY RATHER THAN BY A PERMISSION, and the distinction matters: the
     * handler's own predicate is `stores.created_by == $user->id`, so a staff member resolves NO
     * store and is refused with the same "Store not found or you are not authorized to delete it!"
     * envelope another tenant gets. There is no permission name anywhere on this door -- which is
     * why there is no `ownerPermitted` drive here.
     *
     * The owner's drive really does destroy the store (and its pages, orders, coupons, categories
     * and products), which is what makes the staff refusal meaningful.
     */
    public function test_deletestore_is_gated_by_owner_identity(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deletestore');
        $this->assertSame(200, $r->code,
            'the store-delete refusal is no longer the HTTP-200 `error()` envelope');

        $this->assertAdmitted($this->drive('deletestore', 'owner'), 'deletestore', 'owner');
        $this->assertRefused($this->drive('deletestore', 'foreign'), 'deletestore', 'other tenant');
    }

    /**
     * GATED. `refuseWithoutPermission(['Manage Order','Show Order'])` -> 403. No owner limb, so the
     * bare owner is refused as well; in production the global `admin` role carries `Manage Order`.
     */
    public function test_top_orders_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('Top_orders');
        $this->assertSame(403, $r->code, 'the Top_orders refusal is no longer a 403');

        $this->assertRefused($this->drive('Top_orders', 'owner'), 'Top_orders', 'bare store owner');
        $this->assertAdmitted($this->drive('Top_orders', 'ownerPermitted'), 'Top_orders', 'permitted owner');
        $this->assertRefused($this->drive('Top_orders', 'foreign'), 'Top_orders', 'other tenant');
    }

    /** GATED. `refuseWithoutPermission(['Manage Coupon','Show Coupon'])` -> 403; no owner limb. */
    public function test_couponlist_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('couponlist');
        $this->assertSame(403, $r->code, 'the couponlist refusal is no longer a 403');

        $this->assertRefused($this->drive('couponlist', 'owner'), 'couponlist', 'bare store owner');
        $this->assertAdmitted($this->drive('couponlist', 'ownerPermitted'), 'couponlist', 'permitted owner');
        $this->assertRefused($this->drive('couponlist', 'foreign'), 'couponlist', 'other tenant');
    }

    /** GATED. `Manage Customer` / `Show Customer` -> 403. Serves a full delivery address. */
    public function test_customer_orders_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('customerOrders');
        $this->assertSame(403, $r->code, 'the customer-orders refusal is no longer a 403');

        $this->assertAdmitted($this->drive('customerOrders', 'owner'), 'customerOrders', 'owner');
        $this->assertAdmitted($this->drive('customerOrders', 'ownerPermitted'), 'customerOrders', 'permitted owner');
        $this->assertRefused($this->drive('customerOrders', 'foreign'), 'customerOrders', 'other tenant');
    }

    /** GATED. `Manage Customer` alone -> 403. The whole customer book with money columns. */
    public function test_customerlist_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('customerlist');
        $this->assertSame(403, $r->code, 'the customerlist refusal is no longer a 403');

        $this->assertAdmitted($this->drive('customerlist', 'owner'), 'customerlist', 'owner');
        $this->assertAdmitted($this->drive('customerlist', 'ownerPermitted'), 'customerlist', 'permitted owner');
        $this->assertRefused($this->drive('customerlist', 'foreign'), 'customerlist', 'other tenant');
    }

    /** GATED. `Manage Deliveryboy` -> 403; the roster carries every driver's login e-mail. */
    public function test_deliveryboys_index_is_gated(): void
    {
        $r = $this->assertGatedForUnpermissionedStaff('deliveryboysIndex');
        $this->assertSame(403, $r->code, 'the driver-roster refusal is no longer a 403');

        $this->assertAdmitted($this->drive('deliveryboysIndex', 'owner'), 'deliveryboysIndex', 'owner');
        $this->assertAdmitted($this->drive('deliveryboysIndex', 'ownerPermitted'), 'deliveryboysIndex', 'permitted owner');
        $this->assertRefused($this->drive('deliveryboysIndex', 'foreign'), 'deliveryboysIndex', 'other tenant');
    }

    /**
     * THE THREE DRIVER ROUTES: GATED BY THE GUARD, AND THEY REFUSE EVERY `User`.
     * =============================================================================================
     *
     * `deliveryHome`, `DeliveryBoyOrderList` and `deliveryTransaction` each begin
     * `auth('deliveryboy')->user()` and refuse when it is null. `custom.auth` logs a token's owner
     * into the guard matching its TOKENABLE CLASS, so a `User` token -- staff, owner or another
     * tenant's merchant alike -- leaves that guard empty and is refused. The merchant refusal is
     * therefore BY DESIGN and not a defect: these are the driver app's own screens.
     *
     * A REAL `DeliveryBoy` TOKEN IS DRIVEN TOO, and that is what makes this a gate rather than a
     * handler that refuses everyone -- the one-sided reading these three would otherwise get.
     *
     * The refusal is HTTP 200 with `{status: 0}`: `deliveryHome` and `deliveryTransaction` pass
     * `401` as `error()`'s SECOND argument, so it lands in `message` and the wire stays 200. Pinned
     * as measured -- and a genuine 401 here would force a logout in the shipped app.
     */
    public function test_the_three_driver_routes_refuse_every_user_and_serve_the_driver(): void
    {
        foreach (['Home', 'deliveryOrderList', 'deliveryTransaction'] as $route) {
            foreach (['staff', 'owner', 'foreign'] as $who) {
                $r = $this->drive($route, $who);

                $this->assertRefused($r, $route, $who);
                $this->assertSame(200, $r->code,
                    "api/admin/{$route} changed its refusal code for a {$who}; a 401 here forces a "
                    . 'logout in the shipped Flutter app');
            }

            $this->assertAdmitted($this->drive($route, 'driver'), $route, 'assigned delivery driver');
        }
    }

    // ═════════════════════════════════════════════════════════════════════ THE CENSUS IS COMPLETE

    /**
     * ALL 31 ROUTES ARE ACCOUNTED FOR, AND EACH APPEARS EXACTLY ONCE.
     *
     * A census that quietly drops a row is the failure this guards against: the catalogue is the
     * single source the drives come from, so if an entry is deleted the verdict tests above stop
     * running and nothing else would notice.
     */
    public function test_the_census_covers_exactly_the_thirty_one_assigned_routes(): void
    {
        /* THREE: fourteen until 2026-11-25, six until 2026-12-03, when `createreview`,
           `categoryproduct` and `createproduct` were gated. `getCurrencyRates` is here on its
           READ; its seeding WRITE is gated, which is why its pin is named for both halves. */
        $ungated = [
            'base_url', 'countries', 'getCurrencyRates',
        ];

        /* TWENTY-EIGHT, up from seventeen: the eight rows flipped on 2026-11-25 are
           `deletecategory`, `deleteproduct`, `deleteproductbrand`, `deleteproductlable`,
           `deletereview`, `categorylist`, `getBankPayment` and `getCodPayment`, and the three
           flipped on 2026-12-03 are `createreview`, `categoryproduct` and `createproduct`. */
        $gated = [
            'categoryproduct', 'createproduct', 'createreview', 'deletecategory', 'deletecoupon', 'deleteorder', 'deleteproduct', 'deleteproductbrand',
            'deleteproductlable', 'deletereview', 'deleteshipping', 'deletetax', 'deletevariant',
            'deliveryboysDestroy', 'destroyCustomer', 'ordersNotesDelete', 'deletestore',
            'Top_orders', 'categorylist', 'couponlist', 'customerOrders', 'customerlist',
            'deliveryboysIndex', 'getBankPayment', 'getCodPayment',
            'Home', 'deliveryOrderList', 'deliveryTransaction',
        ];

        $this->assertCount(3, $ungated);
        $this->assertCount(28, $gated);

        $verdicts = array_merge($ungated, $gated);

        $this->assertSame([], array_diff($verdicts, array_keys($this->catalogue())),
            'a verdict names a route the catalogue does not drive');
        $this->assertSame([], array_diff(array_keys($this->catalogue()), $verdicts),
            'the catalogue drives a route that carries no verdict');
        $this->assertCount(31, $this->catalogue(),
            'the census no longer holds exactly the 31 assigned routes');
    }
}
