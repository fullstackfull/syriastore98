<?php

namespace App\Listeners;

use App\Events\CompanyMenuEvent;
use App\Models\Plan;
use Illuminate\Support\Facades\Cache;

class CompanyMenuListener
{
    /**
     * Handle the event.
     */
    public function handle(CompanyMenuEvent $event): void
    {
        $module = 'Base';
        $menu = $event->menu;
        $setting = getAdminAllsetting();
        if (auth()->user()) {
            $plan = Plan::find(auth()->user()->plan_id);
        }

        $menu->add([
            'title' => __('Dashboard'),
            'icon' => 'home',
            'name' => 'admin_dashboard',
            'parent' => null,
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Dashboard'
        ]);

        $menu->add([
            'title' => __('Dashboard'),
            'icon' => 'home',
            'name' => 'dashboard',
            'parent' => 'admin_dashboard',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'dashboard',
            'module' => $module,
            'permission' => 'Manage Dashboard'
        ]);

        $menu->add([
            'title' => __('Store Analytics'),
            'icon' => '',
            'name' => 'store-analytics',
            'parent' => 'admin_dashboard',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'theme_analytic',
            'module' => $module,
            'permission' => 'Manage Store Analytics'
        ]);


        $menu->add([
            'title' => __('Theme Customize'),
            'icon' => 'rotate',
            'name' => 'themecustomize',
            'parent' => null,
            'order' => 21,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'theme.index',
            'module' => $module,
            'permission' => 'Manage Themes'
        ]);



        $menu->add([
            'title' => __('Store Setting'),
            'icon' => 'settings-automation',
            'name' => 'storesetting',
            'parent' => null,
            'order' => 40,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'app-setting.index',
            'module' => $module,
            'permission' => 'Manage Store Setting'
        ]);

        /*
         * `P01-LEDGER-SEC-32` (c) — DOMAIN VERIFICATION, owner decision `D-07`.
         *
         * DIRECTLY AFTER `Store Setting` AND ON THE SAME PERMISSION, because the two are one task
         * in the merchant's head: the Domain tab (in the vendored `Marketing` module, which must
         * not be edited) is where the host is saved, and this is where the DNS record to publish
         * is shown. A merchant refused the switch-on with a message about a TXT record has to be
         * able to FIND the record, and `CLAUDE.md`'s rule that a built screen nobody can reach is
         * not delivered applies to the merchant side exactly as it does to the operator's.
         *
         * `certificate` IS THE SUBJECT — proving a claim — and deliberately NOT a padlock or a
         * tick: the screen's commonest state is "not verified yet", and a glyph asserting
         * verification beside that row would say the opposite of the row. It resolves in the
         * pinned `tabler-icons.min.css`.
         *
         * `order 50` sits between `Store Setting` (40) and `Mobile App Settings` (60), both of
         * which are left alone, so nothing renumbers and no other entry moves.
         */
        $menu->add([
            'title' => __('Domain verification'),
            'icon' => 'certificate',
            'name' => 'domainverification',
            'parent' => null,
            'order' => 50,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'domain.verification.index',
            'module' => $module,
            'permission' => 'Manage Store Setting'
        ]);

        $menu->add([
            'title' => __('Mobile App Settings'),
            'icon' => 'settings-automation',
            'name' => 'mobilescreensetting',
            'parent' => null,
            'order' => 60,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'mobilescreen.content',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Staff'),
            'icon' => 'users',
            'name' => 'staff',
            'parent' => null,
            'order' => 80,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage User'
        ]);

        $menu->add([
            'title' => __('Roles'),
            'icon' => '',
            'name' => 'roles',
            'parent' => 'staff',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'roles.index',
            'module' => $module,
            'permission' => 'Manage Role'
        ]);

        $menu->add([
            'title' => __('User'),
            'icon' => '',
            'name' => 'user',
            'parent' => 'staff',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'users.index',
            'module' => $module,
            'permission' => 'Manage User'
        ]);

        $menu->add([
            'title' => __('Delivery Boy'),
            'icon' => 'truck',
            'name' => 'deliveryboy',
            'parent' => null,
            'order' => 100,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'deliveryboy.index',
            'module' => $module,
            'permission' => 'Manage Deliveryboy'
        ]);


        /** Products Start */
        $menu->add([
            'title' => __('Products'),
            'icon' => 'shopping-cart',
            'name' => 'products',
            'parent' => null,
            'order' => 120,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        $menu->add([
            'title' => __('Brand'),
            'icon' => 'home',
            'name' => 'productBrand',
            'parent' => 'products',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product-brand.index',
            'module' => $module,
            'permission' => 'Manage Product Brand'
        ]);

        $menu->add([
            'title' => __('Label'),
            'icon' => 'home',
            'name' => 'productLabel',
            'parent' => 'products',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product-label.index',
            'module' => $module,
            'permission' => 'Manage Product Label'
        ]);

        $menu->add([
            'title' => __('Category'),
            'icon' => 'home',
            'name' => 'category',
            'parent' => 'products',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'category.index',
            'module' => $module,
            'permission' => 'Manage Product Category'
        ]);

        /*
         * `PRD-002` — THE COLLECTIONS FEATURE'S ONLY WAY IN.
         *
         * Added 2026-12-05 because it was missing: `product-collection.index`, `.create` and
         * `.edit` were named ONLY by each other and by their own controller, so the three screens
         * linked among themselves and nothing in the application led to any of them — a delivered
         * feature a merchant could reach only by typing its uri.
         * `DeliveredScreenReachabilityTest::test_every_delivered_feature_has_an_entry_point_from_outside_itself`
         * calls that the KYC shape and it was RED on the integrated tree; it is the only thing
         * that says so, since every screen renders and every isolated test of the feature passes.
         *
         * `'order' => 4` puts it between Category and Product, which is where it belongs in the
         * reading: Brand, Label, Category, Collection, then the products themselves. 4 was the one
         * free slot in that run (1, 2, 3, 5-12 are taken), so no sibling moved.
         *
         * `Manage Products` is the permission the handler itself gates `index()` on
         * ({@see \App\Http\Controllers\ProductCollectionController::refuseUnless()}), and it is
         * one `Utility::addNewData()` really seeds -- a name absent from that seed can be held by
         * no role and would hide the item from everybody, the tenant owner included. The three
         * write handlers gate on `Create Product` / `Edit Product` / `Delete Product`, so a
         * principal who can open this screen may still be refused on a button; that is the same
         * arrangement every other catalogue screen here has.
         *
         * The handler ALSO refuses when {@see \App\Services\ProductCollectionResolver::available()}
         * is false -- a schema-presence check over three tables, not a feature flag -- so an
         * unmigrated environment shows the entry and answers "Product collections are not
         * available yet." That is the behaviour of a missing migration, and gating the menu on a
         * `hasTable()` round trip per page view is the cost the resolver's own memoisation note
         * exists to avoid.
         */
        $menu->add([
            'title' => __('Collection'),
            'icon' => 'home',
            'name' => 'productCollection',
            'parent' => 'products',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product-collection.index',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        /*
         * `PRICE-002` — THE PRICE LISTS FEATURE'S ONLY WAY IN.
         *
         * Added 2026-12-12 at the L12 consolidation because it was missing: `price-lists.index`
         * (and its store/update/destroy siblings) were named ONLY by their own controller and
         * view, so the first-party price-list management screen was a delivered feature a merchant
         * could reach only by typing its uri. `DeliveredScreenReachabilityTest` called it the KYC
         * shape and it was RED on the consolidated tree — the same failure `product-collection`
         * had above, and the only thing that reports it (every isolated PRICE-002 test passes).
         *
         * `Manage Product` is the permission `PriceListController` gates `index()` on (operator →
         * tenant-owner → this permission; the owner limb is what keeps it reachable for a merchant
         * created before the name existed), the product/pricing permission `Utility` seeds. The
         * same owner-reachable arrangement every other catalogue screen here has. `order => 13`
         * appends it after the twelve existing product-submenu items (1-12 are taken), so no
         * sibling moves. `__('Price Lists')` is already translated in en.json and ar.json.
         */
        $menu->add([
            'title' => __('Price Lists'),
            'icon' => 'home',
            'name' => 'priceLists',
            'parent' => 'products',
            'order' => 13,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'price-lists.index',
            'module' => $module,
            'permission' => 'Manage Product'
        ]);

        /*
         * `PRICE-002` — MARKETS, the price-list feature's fourth axis, and its only way in.
         *
         * Registered HERE AND NOT ONLY IN `routes/web.php` for the reason the entry above records:
         * a screen named only by its own controller and view is a delivered feature a merchant can
         * reach solely by typing its uri, and `DeliveredScreenReachabilityTest` is the only thing in
         * this repository that reports it — every isolated PRICE-002 test passes either way.
         *
         * Same permission as Price Lists, because a staff member who may set prices must be able to
         * name the regions those prices are for; otherwise the price screen offers a market dropdown
         * they cannot populate. `order => 14` appends it after Price Lists (13), so no sibling moves.
         */
        $menu->add([
            'title' => __('Markets'),
            'icon' => 'home',
            'name' => 'storeMarkets',
            'parent' => 'products',
            'order' => 14,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'store-markets.index',
            'module' => $module,
            'permission' => 'Manage Product'
        ]);

        $menu->add([
            'title' => __('Product'),
            'icon' => 'home',
            'name' => 'product',
            'parent' => 'products',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product.index',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        /*
         * `P04-P4-02` / `INV-001` — THE WAREHOUSE DIMENSION'S WAY IN.
         *
         * Beside Product and on the SAME permission, because this screen says where a product's
         * units are and the product screen says how many there are. `Manage Products` is one
         * `Utility::addNewData()` really seeds; a name absent from it can be held by no role and
         * would hide the item from everybody including the tenant owner.
         *
         * A CHILD ENTRY, so `'icon' => 'home'` matches its five siblings rather than introducing a
         * glyph — `menu-tree.blade.php` emits the `<i>` only for a top-level entry, and
         * `NavigationIconGlyphsResolveTest` asserts every icon this application asks for exists in
         * the bundled Tabler font.
         *
         * `order` IS 10, THE NEXT FREE SLOT, AND NOT 6 BESIDE Product. `menuTree()` sorts on this
         * number, so inserting at 6 means renumbering Attributes, Tax, Testimonial and Question
         * Answer — four unrelated entries moved for a cosmetic gain, and the first attempt at it
         * put Attributes on 7 where Tax already sat, which `menuTree()` resolves by array position
         * rather than by anything a reader would predict. The free slot costs nothing and moves
         * nobody.
         */
        $menu->add([
            'title' => __('Warehouses'),
            'icon' => 'home',
            'name' => 'warehouses',
            'parent' => 'products',
            'order' => 10,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'warehouses.index',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        /*
         * `INV-002` / `INV-009` — STOCK LEVELS.
         *
         * Beside Warehouses and on the SAME permission, for the same reason: this screen says how
         * many units a product really has (recorded, promised to orders, available to sell) and the
         * one above says where those units sit. `Manage Products` is one `Utility::addNewData()`
         * really seeds; a name absent from it can be held by no role and would hide the item from
         * everybody, the tenant owner included.
         *
         * `order` IS 11, THE NEXT FREE SLOT AFTER WAREHOUSES AT 10, which is the pairing this
         * entry's own argument asks for. `menuTree()` sorts on this number, so inserting beside
         * Product would renumber four unrelated entries — and the first attempt at that for the
         * sibling above put two entries on the same number, which `menuTree()` resolves by array
         * position rather than by anything a reader would predict.
         *
         * TWO LANES CLAIMED SLOT 11 ON THE SAME DAY AND THE COLLISION WAS SETTLED HERE, in the
         * merge, by exactly the rule both of their comments had already written down: a tie is
         * resolved by array position, so a tie must never be left. This entry keeps 11 because it
         * pairs with Warehouses at 10; `Sales channels` below takes 12. Neither lane could have
         * seen the clash -- each read 11 as the next free slot against a tree in which it was.
         *
         * `'icon' => 'home'` to match its siblings: `menu-tree.blade.php` emits the `<i>` only for a
         * top-level entry, and `NavigationIconGlyphsResolveTest` asserts every icon this application
         * asks for exists in the bundled Tabler font.
         */
        $menu->add([
            'title' => __('Stock levels'),
            'icon' => 'home',
            'name' => 'inventory',
            'parent' => 'products',
            'order' => 11,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'inventory.index',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        /*
         * `P04-CH-01` / `CHAN-001`…`CHAN-004` — THE CHANNEL DIMENSION'S WAY IN.
         *
         * Beside Product and Warehouses and on the SAME permission, for the reason the warehouse
         * entry above gives: these screens answer questions about one catalogue — Product says what
         * a store sells, Warehouses says where the units are, Stock levels says how many there are,
         * and this says which channels may sell it and at what price. `Manage Products` is a name
         * `Utility::addNewData()` really seeds, and the skill is explicit that gating on a name no
         * row exists for is a permanent 403 that would hide the item from everybody including the
         * tenant owner.
         *
         * AND IT IS WHAT MAKES THE SCREEN REACHABLE AT ALL. `DeliveredScreenReachabilityTest`
         * refuses a delivered feature with no entry point from outside itself; it once reported
         * `merchant.announcements` as a screen that NO FILE IN THE APPLICATION NAMED, with handler,
         * view, service and tests all passing and the uri the only way in.
         *
         * `order` IS 12 AND WAS 11 UNTIL THIS MERGE — see the note on `Stock levels` above, which
         * arrived on another lane claiming the same slot. Not 6 beside Product: `menuTree()` sorts
         * on this number, so inserting lower means renumbering Attributes, Tax, Testimonial,
         * Question Answer and Warehouses — five unrelated entries moved for a cosmetic gain, and
         * the warehouse entry's own comment records a first attempt at that producing a collision
         * `menuTree()` resolves by array position.
         *
         * A CHILD ENTRY, so `'icon' => 'home'` matches its siblings rather than introducing a
         * glyph: `menu-tree.blade.php` emits the `<i>` only for a top-level entry, and
         * `NavigationIconGlyphsResolveTest` asserts every icon this application asks for exists in
         * the bundled Tabler font.
         */
        $menu->add([
            'title' => __('Sales channels'),
            'icon' => 'home',
            'name' => 'salesChannels',
            'parent' => 'products',
            'order' => 12,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'merchant.channels',
            'module' => $module,
            'permission' => 'Manage Products'
        ]);

        $menu->add([
            'title' => __('Attributes'),
            'icon' => 'home',
            'name' => 'attributes',
            'parent' => 'products',
            'order' => 6,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product-attributes.index',
            'module' => $module,
            'permission' => 'Manage Attributes'
        ]);
        if(isset($setting['taxes']) && $setting['taxes'] == 'on' && isset($plan) && $plan->enable_tax == 'on') {
            $menu->add([
                'title' => __('Tax'),
                'icon' => 'home',
                'name' => 'tax',
                'parent' => 'products',
                'order' => 7,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'taxes.index',
                'module' => $module,
                'permission' => 'Manage Tax'
            ]);
        }


        $menu->add([
            'title' => __('Testimonial'),
            'icon' => 'home',
            'name' => 'Testimonial',
            'parent' => 'products',
            'order' => 8,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'testimonial.index',
            'module' => $module,
            'permission' => 'Manage Testimonial'
        ]);

        $menu->add([
            'title' => __('Question Answer'),
            'icon' => 'home',
            'name' => 'question_answer',
            'parent' => 'products',
            'order' => 9,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'product-question.index',
            'module' => $module,
            'permission' => 'Manage Product Question'
        ]);
        /** Products End */

        /**shipping start */




if (
    auth()->user() &&
    !empty(trim((string) auth()->user()->deliverysyria_secret))
) {
    $menu->add([
        'title' => __('Delivery Syria'),
        'icon' => 'truck-delivery',
        'name' => 'delivery_syria',
        'parent' => null,
        'order' => 165,
        'ignore_if' => [],
        'depend_on' => [],
        'route' => 'delivery-syria.index',
        'module' => $module,

        // خليه فارغ إذا ما عندك صلاحية خاصة
        'permission' => '',
    ]);
}




        $menu->add([
            'title' => __('Shipping'),
            'icon' => 'truck-delivery',
            'name' => 'shipping',
            'parent' => null,
            'order' => 140,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Shipping'
        ]);
        $menu->add([
            'title' => __('Shipping Class'),
            'icon' => '',
            'name' => 'shipping class',
            'parent' => 'shipping',
            'order' => 34,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'shipping.index',
            'module' => $module,
            'permission' => 'Manage Shipping Class'
        ]);
        $menu->add([
            'title' => __('Shipping Zone'),
            'icon' => '',
            'name' => 'shipping zone',
            'parent' => 'shipping',
            'order' => 35,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'shipping-zone.index',
            'module' => $module,
            'permission' => 'Manage Shipping Zone'
        ]);
        /** shipping end */

        /** order start */
        $menu->add([
            'title' => __('Orders'),
            'icon' => 'briefcase',
            'name' => 'orders',
            'parent' => null,
            'order' => 160,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        $menu->add([
            'title' => __('Orders'),
            'icon' => 'user',
            'name' => 'order',
            'parent' => 'orders',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'order.index',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        /*
         * `ORD-009` -- THE "NEEDS FOLLOW-UP" CENTRE, NAMED IN THE MENU.
         *
         * Without an entry here the screen is built, guarded, tested and reachable by nobody: the
         * project's own standard is that *"Backend code, an unreachable screen, or a passing
         * isolated test is not complete product delivery"*, and `E13`/`D-32` records
         * `OrderReplacement` shipping fully tested with NO VIEW RENDERING A TRIGGER for any of it.
         *
         * `order => 2` puts it directly under Orders, because an order waiting on a decision is
         * more urgent than the refund queue below it. `Manage Order` is the permission the list
         * itself carries and the one the handler re-checks, so the menu cannot offer a screen the
         * controller will refuse.
         */
        $menu->add([
            'title' => __('Needs follow-up'),
            'icon' => 'briefcase',
            'name' => 'order-follow-up',
            'parent' => 'orders',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'order.followup',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        /*
         * `INV-008` — THE DISPATCH QUEUE, NAMED IN THE MENU IN THE SAME CHANGE AS ITS ROUTE.
         *
         * `DeliveredScreenReachabilityTest` refuses a delivered screen with no entry point from
         * outside itself, and the project's own standard is that *"Backend code, an unreachable
         * screen, or a passing isolated test is not complete product delivery"*. The parcel queue
         * is the one surface `INV-008` lacked: both write doors sit on the order detail screen, so
         * recording a parcel was reachable and FINDING the parcels waiting to go out was not.
         *
         * `order => 4`, THE NEXT FREE SLOT, and the refund request at 3 is deliberately not moved:
         * `menuTree()` sorts on this value, and renumbering a sibling to make room is a change to a
         * screen this slice is not about. The same reasoning `Warehouses` records for taking 10
         * rather than 6.
         *
         * `Manage Order` is the permission the handler re-checks through `permits()`, so the menu
         * cannot offer a screen the controller will refuse — and it is the name the order list
         * already carries, not a new one. A permission absent from `Utility::addNewData()` is held
         * by nobody.
         */
        $menu->add([
            'title' => __('Parcels to dispatch'),
            'icon' => 'truck',
            'name' => 'order-shipment-queue',
            'parent' => 'orders',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'order.shipment.queue',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        /*
         * `RET-002` — THE RETURNS WORKLIST, NAMED IN THE MENU IN THE SAME CHANGE AS ITS ROUTE.
         *
         * `DeliveredScreenReachabilityTest` refuses a delivered screen with no entry point from
         * outside itself, and the project's own standard is that *"Backend code, an unreachable
         * screen, or a passing isolated test is not complete product delivery"*. The inspection
         * worklist is the one surface `RET-002` lacked: its write door sits on the refund-request
         * detail screen, so recording a verdict was reachable only for a line somebody had already
         * asked for money back on, and FINDING the returned goods waiting to be examined was not
         * reachable at all. `App\Support\Orders\ReturnInspectionQueue`'s header carries the three
         * measurements.
         *
         * `order => 5`, THE NEXT FREE SLOT, and the refund request at 3 is again deliberately not
         * moved: `menuTree()` sorts on this value, and renumbering a sibling to make room is a
         * change to a screen this slice is not about — the same reasoning the dispatch queue above
         * records for taking 4.
         *
         * `Manage Order` AND NOT `Manage Order Refund Request`, even though the sibling below holds
         * the latter: this screen's controls post to `order.return.inspection`, whose handler checks
         * `OrderPolicy::updateStatus`, i.e. `Manage Order`. A menu entry keyed on the refund
         * permission would offer the screen to a holder of that permission alone, whose every press
         * would then be refused — a screen wider than the door whose controls it offers, which is
         * `P4-F033`'s shape and what the dispatch queue's mutation roster caught. It is also not a
         * new name: a permission absent from `Utility::addNewData()` is held by nobody.
         */
        $menu->add([
            'title' => __('Returns to inspect'),
            /* `package`, MEASURED PRESENT in the shipped `public/assets/fonts/tabler-icons.min.css`.
               `package-import` would have read better and is NOT in that file — a Tabler name the
               bundled font does not carry renders an empty box, which no status assertion sees. */
            'icon' => 'package',
            'name' => 'order-return-queue',
            'parent' => 'orders',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'order.return.queue',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        /* INTEGRATION (mendel) 2026-12-06: lanes p-d-money (COD cash reconciliation) and the
           p-c-fulfil queues (dispatch/returns) both inserted orders-submenu entries around the
           refund request. All four are kept with distinct `order` values: cod-reconciliation 3,
           order-shipment-queue 4, order-return-queue 5, order-refund-request moved 3 -> 6 (it was
           at 3 on HEAD and 4 on p-d-money; 6 is the next free slot after the two queues). menuTree()
           sorts on `order`, so file order is immaterial; only the values must be distinct. */

        /*
         * `P04-COD-01` -- THE CASH RECONCILIATION SCREEN, NAMED IN THE MENU.
         *
         * Same reason as its neighbour above: recording and settlement were both built and no
         * surface totalled them, so the question the workflow exists for -- *is the cash I am
         * holding the cash my orders say I should be holding* -- had no screen. A screen nobody can
         * find is not delivered.
         *
         * `order => 3`, between the follow-up centre and the refund queue: reconciling a driver's
         * cash bag is a daily task and a refund request is an exception. `Manage Order` is the
         * permission the handler asks and the one the RECORDING door already asks, so the menu
         * cannot offer a screen the controller will refuse -- and a reader is not gated more
         * tightly than the writer.
         */
        $menu->add([
            'title' => __('Cash collection reconciliation'),
            'icon' => 'wallet',
            'name' => 'cod-reconciliation',
            'parent' => 'orders',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'cod.reconciliation',
            'module' => $module,
            'permission' => 'Manage Order'
        ]);

        $menu->add([
            'title' => __('Order Refund Request'),
            'icon' => 'user',
            'name' => 'order-refund-request',
            'parent' => 'orders',
            'order' => 6,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'refund-request.index',
            'module' => $module,
            'permission' => 'Manage Order Refund Request'
        ]);
        /** order end */



$menu->add([
    'title' => __('Finance'),
    'icon' => 'wallet',
    'name' => 'finance',
    'parent' => null,
    'order' => 165,
    'ignore_if' => [],
    'depend_on' => [],
    'route' => 'finance.index',
    'module' => $module,
    'permission' => null
]);





        /** customer start */
        $menu->add([
            'title' => __('Customers'),
            'icon' => 'user',
            'name' => 'customers',
            'parent' => null,
            'order' => 180,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'customer.index',
            'module' => $module,
            'permission' => 'Manage Customer'
        ]);

        /*
         * MKT-004 — Customer Segments.
         *
         * A SIBLING AND NOT A CHILD, deliberately. `Customers` above carries its own `route`, and
         * every parent in this file that has children (`reports`, `order_reports`) has
         * `'route' => ''` instead -- so turning `Customers` into a parent would mean taking its
         * route away and changing navigation every merchant already knows. An additive sibling at
         * order 181 sits immediately beneath it and changes nothing that exists.
         *
         * The permission is the one the ROUTE enforces. Naming a different one here would either
         * hide the screen from people who may open it or advertise it to people who may not -- this
         * file's own note on the report entries says so, and it was written after P1-SEC-09, where
         * the menu was the ONLY place a report permission was enforced.
         */
        $menu->add([
            'title' => __('Customer Segments'),
            'icon' => 'users',
            'name' => 'customer_segments',
            'parent' => null,
            'order' => 181,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'customer-segments.index',
            'module' => $module,
            'permission' => 'Manage Customer'
        ]);

        /*
         * MKT-007 — the recovery queue. A sibling of Customers for the same reason Customer Segments
         * is one: `Customers` carries its own route, and every parent with children in this file has
         * `'route' => ''`, so making it a parent would change navigation every merchant knows.
         *
         * `Abandon Cart` is the permission the ROUTE enforces. Naming a different one here would
         * either hide the screen from people who may open it or advertise it to people who may not.
         */
        $menu->add([
            'title' => __('Recovery Queue'),
            'icon' => 'shopping-cart',
            'name' => 'recovery_queue',
            'parent' => null,
            'order' => 182,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'recovery-queue.index',
            'module' => $module,
            'permission' => 'Abandon Cart'
        ]);
        /** customer end */

        /**Reports Start */
        $menu->add([
            'title' => __('Reports'),
            'icon' => 'chart-bar',
            'name' => 'reports',
            'parent' => null,
            'order' => 200,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Reports'
        ]);

        /*
         * P5-4 — THE MERCHANT ANALYTICS SCREEN. First under Reports because it is the overview the
         * others break down, and `order => 0` keeps it there without renumbering its siblings.
         *
         * `Manage Reports` MATCHES THE ROUTE'S OWN GATE, which matters in this codebase specifically:
         * the report permissions were once enforced ONLY here in the menu, so a staff member with no
         * report role received a byte-identical report body by URL (P1-SEC-09). The menu is a
         * convenience, never the control — `ReportPermission` on the route is — but naming a
         * DIFFERENT permission here would hide the screen from people who may open it, which is the
         * same class of bug seen from the other side.
         */
        $menu->add([
            'title' => __('Analytics'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 0,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'analytics.index',
            'module' => $module,
            'permission' => 'Manage Reports'
        ]);

        /*
         * `ANA-003`(b) — CUSTOM REPORTS, directly under Analytics because it is the same figures
         * the merchant has chosen to cut differently. `Manage Reports` MATCHES THE ROUTE'S OWN
         * GATE, for the reason the note above gives: naming a different permission here would hide
         * the screen from people who may open it, which is P1-SEC-09 seen from the other side.
         */
        $menu->add([
            'title' => __('Custom Reports'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'analytics.reports',
            'module' => $module,
            'permission' => 'Manage Reports'
        ]);

        /*
         * ANA-001. The permission named here is the one the ROUTE enforces -- `View Finance Dashboard`
         * -- because naming a different one would either hide the screen from people who may open it
         * or advertise it to people who may not, and this file's own note above says so.
         */
        $menu->add([
            'title' => __('Finance Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.finance',
            'module' => $module,
            'permission' => 'View Finance Dashboard'
        ]);

        $menu->add([
            'title' => __('Customer Reports'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.index',
            'module' => $module,
            'permission' => 'Manage Reports'
        ]);

        $menu->add([
            'title' => __('Order Reports'),
            'icon' => 'home',
            'name' => 'order_reports',
            'parent' => 'reports',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Order Reports'
        ]);

        $menu->add([
            'title' => __('Sales Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.order_report',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Sales Product Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.order_product_report',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Sales Category Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.order_category_report',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Sales Downloadable Product'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.order_downloadable_report',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Sales Brand Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.order_brand_report',
            'module' => $module,
            'permission' => ''
        ]);
        $menu->add([
            'title' => __('Country Based Order Report'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 6,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.orderCountryReport',
            'module' => $module,
            'permission' => ''
        ]);
        $menu->add([
            'title' => __('Top Sales Reports'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.top_product',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Order Status Reports'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'order_reports',
            'order' => 7,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.orderStatusReport',
            'module' => $module,
            'permission' => ''
        ]);

        $menu->add([
            'title' => __('Stock Reports'),
            'icon' => 'home',
            'name' => '',
            'parent' => 'reports',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'reports.stock_report',
            'module' => $module,
            'permission' => 'Manage Stock Reports'
        ]);
        /**Reports End */

        /**Marketing Start */
        $menu->add([
            'title' => __('Marketing'),
            'icon' => 'confetti',
            'name' => 'marketing',
            'parent' => null,
            'order' => 220,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Marketing'
        ]);

        /*
         * `MKT-001` (c). THE SECTION'S OWN LANDING PAGE, as its FIRST CHILD rather than by giving
         * the parent a route.
         *
         * The parent above carries `'route' => ''` and that is left exactly as it was, on purpose:
         * it is a collapsible with five children, and pointing a parent at a route changes how the
         * sidebar treats it. An additive first child cannot. It is also the shape every other
         * WorkDo section uses, so nothing about the menu's behaviour is new.
         *
         * `order => 0` so it sorts above Coupon and is the first thing a merchant meets, which is
         * `MKT-002`'s *«تجربة بسيطة افتراضياً»*.
         *
         * `Manage Marketing` -- THE PARENT'S OWN NAME, reused and not invented. The project skill:
         * *"a permission that no row exists for can be held by no role, so gating on it is a
         * permanent 403."* This one is seeded by `Utility::addNewData()`, which runs on every
         * successful login.
         *
         * A CHILD AND NOT A TOP-LEVEL ENTRY, which also keeps `MenuZoneCoverageTest` meaningful:
         * that test filters the registry to `parent => null` (its M3 mutation proves the filter is
         * what makes the subject set the right one), and `config/merchant-navigation.php` places
         * parents. A new top-level name would have to be mapped to a zone; a child inherits
         * `marketing`'s place in `grow`, which is where this requirement wants it.
         */
        $menu->add([
            'title' => __('Overview'),
            'icon' => 'confetti',
            'name' => 'marketing_overview',
            'parent' => 'marketing',
            'order' => 0,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'marketing.overview',
            'module' => $module,
            'permission' => 'Manage Marketing'
        ]);

        /*
         * `P05-09`. THE CAMPAIGN COMPOSER, as the second child, directly after the overview.
         *
         * `order => 1` AND COUPON MOVES TO 2, which is a reordering rather than an append: a
         * campaign is the thing a merchant comes to "Marketing" to do, and `MKT-002`'s
         * «تجربة بسيطة افتراضياً» is why it is met before the discount mechanics. Nothing keys on
         * these numbers but the sort.
         *
         * `Manage Marketing` -- THE PARENT'S OWN NAME, reused and not invented, and it is the name
         * the handler enforces through `MarketingScreenAccess::refusal()`. `CompanyMenuListener`'s
         * own note on naming a different permission here applies: it *"would either hide the screen
         * from people who may open it or advertise it to people who may not"*, and
         * `MarketingSectionRegistryTest` compares this entry with the overview tile in both
         * directions so the two cannot drift.
         */
        /*
         * `MKT-005`. THE REFERRAL PROGRAMME REPORT, after the campaign composer and before the
         * discount mechanics: a merchant looking for "how is my referral programme doing" has had
         * nowhere to go since the money path shipped, and the vendored affiliate screens exist only
         * where that module is in the plan.
         */
        $menu->add([
            'title' => __('Referral programme'),
            'icon' => 'users',
            'name' => 'marketing_referrals',
            'parent' => 'marketing',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'marketing.referrals.index',
            'module' => $module,
            /* See `ReferralProgrammeController::PERMISSION` for why this is not `Manage Marketing`. */
            'permission' => 'Manage Referrals'
        ]);

        $menu->add([
            'title' => __('Campaigns'),
            'icon' => 'send',
            'name' => 'marketing_campaigns',
            'parent' => 'marketing',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'marketing.campaigns.index',
            'module' => $module,
            /* See `MarketingCampaignController::PERMISSION` for why this is not `Manage Marketing`. */
            'permission' => 'Manage Campaigns'
        ]);

        /*
         * `MKT-005` — «نقاط ولاء». THE LOYALTY RULES, BESIDE THE REFERRAL PROGRAMME.
         *
         * Third rather than appended, because the three reward programmes -- campaigns, referrals,
         * loyalty -- belong together above the older coupon and newsletter screens a merchant
         * reaches for a one-off. Every order below it moved up by one; the orders are a total
         * ordering and leaving a gap would have put loyalty after Abandon Cart.
         */
        $menu->add([
            'title' => __('Loyalty points'),
            'icon' => 'award',
            'name' => 'marketing_loyalty',
            'parent' => 'marketing',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'marketing.loyalty.index',
            'module' => $module,
            /* See `LoyaltyProgrammeController::PERMISSION` for why this is not `Manage Marketing`. */
            'permission' => 'Manage Loyalty'
        ]);

        /*
         * `MKT-003`. THE PROMOTION, BEFORE COUPONS, because that is the order the basket resolves
         * them in: a free item comes off first and a coupon then applies to what is left to pay.
         * The five items below each moved down one so that the menu reads in the order a shopper's
         * basket is priced. `Manage Promotions` and not `Manage Marketing` -- see
         * `BogoPromotionController::PERMISSION`.
         */
        $menu->add([
            'title' => __('Buy and get free'),
            'icon' => 'gift',
            'name' => 'marketing_promotions',
            'parent' => 'marketing',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'marketing.promotions.index',
            'module' => $module,
            'permission' => 'Manage Promotions'
        ]);

        $menu->add([
            'title' => __('Coupon'),
            'icon' => 'home',
            'name' => 'coupon',
            'parent' => 'marketing',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'coupon.index',
            'module' => $module,
            'permission' => 'Manage Coupon'
        ]);

        $menu->add([
            'title' => __('Newsletter'),
            'icon' => 'home',
            'name' => 'newsletter',
            'parent' => 'marketing',
            'order' => 6,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'newsletter.index',
            'module' => $module,
            'permission' => 'Manage Newsletter'
        ]);
        $menu->add([
            'title' => __('Flash Sale'),
            'icon' => 'home',
            'name' => 'flashsale',
            'parent' => 'marketing',
            'order' => 7,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'flash-sale.index',
            'module' => $module,
            'permission' => 'Manage Flash Sale'
        ]);

        $menu->add([
            'title' => __('Wishlist'),
            'icon' => 'home',
            'name' => 'wishlist',
            'parent' => 'marketing',
            'order' => 8,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'wishlist.index',
            'module' => $module,
            'permission' => 'Manage Wishlist'
        ]);

        $menu->add([
            'title' => __('Abandon Cart'),
            'icon' => 'home',
            'name' => 'abandon_cart',
            'parent' => 'marketing',
            'order' => 9,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'abandon.carts.handled',
            'module' => $module,
            'permission' => 'Manage Cart'
        ]);
        /**Marketing End */

        /**WooCommerce Start */
        if(isset($setting['woocommerce_setting_enabled']) && $setting['woocommerce_setting_enabled'] == 'on')
        {
            $menu->add([
                'title' => __('WooCommerce'),
                'icon' => 'letter-w',
                'name' => 'WooCommerce',
                'parent' => null,
                'order' => 240,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => '',
                'module' => $module,
                'permission' => 'Manage Woocommerce'
            ]);

            $menu->add([
                'title' => __('Category'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'WooCommerce',
                'order' => 1,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'woocom_category.index',
                'module' => $module,
                'permission' => 'Manage Woocommerce Category'
            ]);

            $menu->add([
                'title' => __('Product'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'WooCommerce',
                'order' => 3,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'woocom_product.index',
                'module' => $module,
                'permission' => 'Manage Woocommerce Product'
            ]);

            $menu->add([
                'title' => __('Customer'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'WooCommerce',
                'order' => 4,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'woocom_customer.index',
                'module' => $module,
                'permission' => 'Manage Woocommerce Customer'
            ]);

            $menu->add([
                'title' => __('Coupon'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'WooCommerce',
                'order' => 5,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'woocom_coupon.index',
                'module' => $module,
                'permission' => 'Manage Woocommerce Coupon'
            ]);
        }

        /** WooCommerce End */
        /**Shopify Start */
        if(isset($setting['shopify_setting_enabled']) && $setting['shopify_setting_enabled'] == 'on')
        {
            $menu->add([
                'title' => __('Shopify'),
                'icon' => 'letter-s',
                'name' => 'shopify',
                'parent' => null,
                'order' => 260,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => '',
                'module' => $module,
                'permission' => 'Manage Shopify'
            ]);

            $menu->add([
                'title' => __('Category'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'shopify',
                'order' => 1,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'shopify_category.index',
                'module' => $module,
                'permission' => 'Manage Shopify Category'
            ]);

            $menu->add([
                'title' => __('Product'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'shopify',
                'order' => 3,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'shopify_product.index',
                'module' => $module,
                'permission' => 'Manage Shopify Product'
            ]);

            $menu->add([
                'title' => __('Customer'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'shopify',
                'order' => 4,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'shopify_customer.index',
                'module' => $module,
                'permission' => 'Manage Shopify Customer'
            ]);

            $menu->add([
                'title' => __('Coupon'),
                'icon' => 'home',
                'name' => '',
                'parent' => 'shopify',
                'order' => 5,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'shopify_coupon.index',
                'module' => $module,
                'permission' => 'Manage Shopify Coupon'
            ]);
        }
        /**Shopify End */

        /**Support ticket start */
        $menu->add([
            'title' => __('Support Ticket'),
            'icon' => 'ticket',
            'name' => 'support_ticket.index',
            'parent' => null,
            'order' => 280,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'support_ticket.index',
            'module' => $module,
            'permission' => 'Manage Support Ticket'
        ]);

        /**
         * `SUPPORT-001` — SUPPORT TEAMS. A SIBLING OF THE TICKET DESK RATHER THAN A CHILD OF IT.
         *
         * Making the ticket entry a parent would change how it renders — the theme draws a parent
         * as a group header, and the parent's own `route` stops being the thing a click opens — so
         * a merchant's most-used screen would gain a step. 281 puts this immediately under it.
         *
         * THE SAME PERMISSION AS THE DESK, on purpose: a merchant who may triage tickets is the
         * merchant who decides who triages them, and a second permission name would be a second
         * thing to grant for one job. The handler's own refusal is `Manage Support Ticket` too, so
         * the menu and the door cannot disagree.
         *
         * `'users'` is in the PINNED tabler build (`public/assets/fonts/tabler-icons.min.css`) —
         * grepped, not guessed, because `NavigationIconGlyphsResolveTest` fails on a name that
         * build does not carry and `users-group` and `user-cog` are both absent from it.
         */
        $menu->add([
            'title' => __('Support Teams'),
            'icon' => 'users',
            'name' => 'support_team.index',
            'parent' => null,
            'order' => 281,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'support_team.index',
            'module' => $module,
            'permission' => 'Manage Support Ticket'
        ]);
        /**
         * `SUPPORT-001` — THE SUPPORT QUEUE. A third sibling at 282, under the teams entry.
         *
         * A SIBLING AND NOT A CHILD, for the reason the teams entry records: the theme draws a
         * parent as a group header and the parent's own `route` stops opening anything, so making
         * the ticket desk a parent would add a step to a merchant's most-used screen.
         *
         * THE SAME PERMISSION AGAIN, `Manage Support Ticket`. The handler's own refusal asks for
         * it too, so the menu never offers a screen its door would turn away — and a third
         * permission name would be a third thing to grant for one job.
         */
        $menu->add([
            'title' => __('Support Queue'),
            'icon' => 'list-check',
            'name' => 'support_queue.index',
            'parent' => null,
            'order' => 282,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'support_queue.index',
            'module' => $module,
            'permission' => 'Manage Support Ticket'
        ]);
        /**Support queue End */
        /**Support team End */
        /**Support ticket End */
        /**POS start */
        $menu->add([
            'title' => __('POS'),
            'icon' => 'layers-difference',
            'name' => 'pos',
            'parent' => null,
            'order' => 300,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'pos.index',
            'module' => $module,
            'permission' => 'Manage Pos'
        ]);
        /**POS End */
        /**CMS start */
        $menu->add([
            'title' => __('CMS'),
            'icon' => 'layout-cards',
            'name' => 'cms',
            'parent' => null,
            'order' => 320,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage CMS'
        ]);

        $menu->add([
            'title' => __('Menu'),
            'icon' => 'home',
            'name' => 'menu',
            'parent' => 'cms',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'menus.index',
            'module' => $module,
            'permission' => 'Manage Menu'
        ]);

        $menu->add([
            'title' => __('Pages'),
            'icon' => 'home',
            'name' => 'pages',
            'parent' => 'cms',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'pages.index',
            'module' => $module,
            'permission' => 'Manage Page'
        ]);

        $menu->add([
            'title' => __('Blog Section'),
            'icon' => 'home',
            'name' => 'blog_section',
            'parent' => 'cms',
            'order' => 3,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => '',
            'module' => $module,
            'permission' => 'Manage Blog'
        ]);

        $menu->add([
            'title' => __('Blog'),
            'icon' => '',
            'name' => 'blog',
            'parent' => 'blog_section',
            'order' => 1,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'blog.index',
            'module' => $module,
            'permission' => 'Manage Blog'
        ]);

        $menu->add([
            'title' => __('Blog Category'),
            'icon' => '',
            'name' => 'blog-category',
            'parent' => 'blog_section',
            'order' => 2,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'blog-category.index',
            'module' => $module,
            'permission' => 'Manage Blog Category'
        ]);

        $menu->add([
            'title' => __('Faqs'),
            'icon' => 'home',
            'name' => 'faq',
            'parent' => 'cms',
            'order' => 4,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'faqs.index',
            'module' => $module,
            'permission' => 'Manage Faqs'
        ]);

        $menu->add([
            'title' => __('Tag'),
            'icon' => 'home',
            'name' => 'tag',
            'parent' => 'cms',
            'order' => 5,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'tag.index',
            'module' => $module,
            'permission' => 'Manage Tag'
        ]);

        $menu->add([
            'title' => __('Contact Us'),
            'icon' => 'home',
            'name' => 'contact-us',
            'parent' => 'cms',
            'order' =>  6,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'contacts.index',
            'module' => $module,
            'permission' => 'Manage Contact Us'
        ]);
        /**CMS End */

        /*
         * SAAS-001 / SAAS-002 — THE MERCHANT'S OWN SUBSCRIPTION, BESIDE THE PLAN CATALOGUE AND NOT
         * INSTEAD OF IT. `plan` below is "what could I buy"; this is "what am I on, until when,
         * what am I using of it, what have I paid". Both are Administration, and this sorts first
         * because a merchant arrives at the catalogue FROM their own account rather than the other
         * way round.
         *
         * THE PERMISSION IS THE EXISTING `Manage Plan`. A name no `permissions` row exists for can
         * be held by no role, so an invented one would hide this entry from every merchant;
         * `Utility::addNewData()` seeds `Manage Plan` into the merchant `admin` role, and
         * `SubscriptionController` gates on the same name with the operator tested first.
         *
         * `name` IS `subscription`, THE ROUTE'S OWN FIRST DOT SEGMENT, which is also the
         * `ContextualHelp` surface key and the `config/merchant-navigation.php` zone item. Those
         * three agreeing is what `MenuZoneCoverageTest` and `ContextualHelpPanelCoverageTest`
         * check, in opposite directions.
         */
        $menu->add([
            'title' => __('Subscription'),
            'icon' => 'receipt',
            'name' => 'subscription',
            'parent' => null,
            'order' => 335,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'subscription.index',
            'module' => $module,
            'permission' => 'Manage Plan'
        ]);

        $menu->add([
            'title' => __('Plan'),
            'icon' => 'trophy',
            'name' => 'plan',
            'parent' => null,
            'order' => 340,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'plan.index',
            'module' => $module,
            'permission' => 'Manage Plan'
        ]);

        /*
         * `KYC-001` / `GAP-379` — THE MERCHANT'S OWN VERIFICATION SCREEN GETS AN ENTRY POINT.
         *
         * `GET verification` (`kyc.index`) was named only by `kyc/queue.blade.php` and
         * `kyc/access-log.blade.php`, both INSIDE KYC, so nothing led a merchant to the screen
         * where they upload their own identity papers. `NAV-004` paid the operator half of that
         * debt (`kyc.queue` is in `SuperAdminMenuListener`'s platform group); this is the merchant
         * half, which `DeliveredScreenReachabilityTest` cannot express because its allowance is
         * keyed per CONTROLLER and one principal's entry point answered for both.
         *
         * WHY IT IS BUILT NOW AND WAS CORRECTLY REFUSED BEFORE. `GAP-379`'s disposition says *"DO
         * NOT ADD A MERCHANT NAV ENTRY YET"* and gives two reasons, both of which were about the
         * FEATURE rather than the navigation: `config('kyc.document_kinds')` shipped empty, so every
         * upload was refused, and the staff permission was seeded by nobody. The first is spent —
         * owner decision `J31` (2026-11-30) named four document kinds for `individual` and five for
         * `company` under the `store_syria` authority, so a merchant who reaches this screen can
         * really upload — and the second is paid in the same change as this one (`Utility::
         * addNewData()` now creates the permission ROW; it grants it to nobody).
         *
         * THE GATE IS THE DOOR'S OWN PREDICATE AND NOT A PERMISSION STRING, which is the whole
         * design decision here. `KycVerificationController::index()` admits the platform operator,
         * the merchant who OWNS the store, and staff holding `Manage Store Verification` for THAT
         * store — ownership, not a permission, is what admits the merchant. So:
         *
         *   - `'permission' => 'Manage Store Verification'` would be invisible to everyone,
         *     including the merchant, because `Menu::permits()` asks `isAbleTo()` and nothing
         *     grants that name to the shared `admin` role. That is `GAP-379`'s first horn.
         *   - `'permission' => ''` would show the entry to every staff member in the panel and
         *     `index()` answers `abort(403)` — a link that refuses. That is the second horn.
         *   - Asking `KycAccess::permitsOwnDocuments()` here makes the entry appear for exactly the
         *     principals the handler admits, so the sidebar and the door cannot disagree, and a
         *     later change to the door moves the entry with it.
         *
         * `ownStore()` DERIVES THE STORE FROM THE PRINCIPAL. CLAUDE.md records a request-supplied
         * store predicate producing four separate defects; nothing here reads the request. The
         * operator never reaches this listener (`getMenu()` sends `type === 'super admin'` to
         * `SuperAdminMenuEvent`), so the operator limb of the predicate is unreachable from here
         * and that is correct -- the operator's entry point is `kyc.queue`.
         *
         * `license` AND NOT `id-badge-2`, `shield-check` OR `user-check`. The first does not
         * resolve in the pinned `public/assets/fonts/tabler-icons.min.css` at all (`GAP-377`'s
         * class, measured here before choosing); the other two assert a verified state, and this
         * screen's commonest state is "nothing submitted yet", so a tick beside the label would say
         * the opposite of the row -- the same reasoning the `Domain verification` entry above
         * records for choosing `certificate` over a padlock.
         *
         * `order 345` SITS BETWEEN `Plan` (340) AND `Settings` (360), so nothing renumbers, and the
         * title is the screen's OWN `page-title` (`Verification`) rather than a second name for it,
         * which is what keeps `MerchantPageDirectory`'s search result and the screen agreeing.
         */
        $kycUser = auth()->user();
        $kycStoreId = \App\Services\Kyc\KycAccess::ownStore($kycUser);

        if ($kycStoreId !== null && \App\Services\Kyc\KycAccess::permitsOwnDocuments($kycUser, $kycStoreId)) {
            $menu->add([
                'title' => __('Verification'),
                'icon' => 'license',
                'name' => 'storeverification',
                'parent' => null,
                'order' => 345,
                'ignore_if' => [],
                'depend_on' => [],
                'route' => 'kyc.index',
                'module' => $module,
                'permission' => ''
            ]);
        }

        $menu->add([
            'title' => __('Settings'),
            'icon' => 'settings',
            'name' => 'settings',
            'parent' => null,
            'order' => 360,
            'ignore_if' => [],
            'depend_on' => [],
            'route' => 'setting.index',
            'module' => $module,
            'permission' => 'Manage Setting'
        ]);

    }
}