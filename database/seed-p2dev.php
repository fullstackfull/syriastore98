<?php
use App\Models\{User, Store, Role, Permission, Product, Order};
use Illuminate\Support\Facades\{DB, Hash, Schema};

// NO REAL CUSTOMER DATA. Every value below is invented; the brief forbids production
// data in screenshots and the #120 dump is not on this branch.

/*
 * AND THE "DEV-ONLY" PART IS NOW ENFORCED RATHER THAN DOCUMENTED. This file creates a
 * `super admin` with the password `password` a few lines below; it is only ever invoked by hand
 * against `database/p2dev.sqlite`, so the risk is theoretical today, but a claim that holds only
 * because nobody has run it elsewhere is the kind this project has been bitten by. Raised by the
 * independent review of P2-05-4.
 */
if (! app()->environment(['local', 'testing'])) {
    throw new \RuntimeException(
        'seed-p2dev.php is a development fixture and refuses to run outside local/testing. '
        . 'It creates a super-admin account with a known password.'
    );
}

/*
 * `currency_rates` HAS NO MIGRATION (GATE F), so a fresh preview database does not have it — and
 * `SettingController::settingForm()` seeds default rows into it BEFORE it dispatches on the tab.
 * Without the table every settings tab answers "something went wrong" and renders nothing, which
 * is why no harness in `docs/development/phase-2/tools/` has ever screenshotted a settings panel.
 *
 * MEASURED: on this instance `POST /setting-form` returned `is_success: false` for every tab,
 * including ones no change in this phase has touched.
 *
 * Created here as a DEV FIXTURE, not as a migration: GATE F is an owner decision and
 * `docs/GATE-F-VERIFIED-SCHEMA.md` records the fifteen unmanaged tables. The shape matches the
 * one `ChatgptKeyDisclosureTest` creates for the same reason.
 */
if (! Schema::hasTable('currency_rates')) {
    Schema::create('currency_rates', function ($t) {
        $t->id();
        $t->unsignedBigInteger('store_id')->nullable();
        $t->string('currency_code');
        $t->string('currency_name')->nullable();
        $t->string('symbol')->nullable();
        $t->decimal('rate_per_usd', 20, 8)->default(1);
        $t->boolean('is_active')->default(1);
        $t->unsignedBigInteger('created_by')->nullable();
        $t->timestamps();
    });
    echo "created currency_rates (GATE F: no migration exists)\n";
}

/*
 * `otp_integrations` IS THE SECOND GATE F TABLE THIS FIXTURE NEEDS, for the same reason as
 * `currency_rates`: it has no migration, so a fresh preview database does not have it, and the
 * OTP settings tab answers "something went wrong" and renders nothing. MEASURED on this
 * instance, before and after the panel was migrated — it failed identically both times, so it
 * is the fixture and not the panel.
 *
 * The shape is copied from the production dump recorded in `docs/GATE-F-VERIFIED-SCHEMA.md`,
 * not invented. Created as a DEV FIXTURE only: GATE F is an owner decision.
 */
if (! Schema::hasTable('otp_integrations')) {
    Schema::create('otp_integrations', function ($t) {
        $t->bigIncrements('id');
        $t->unsignedBigInteger('store_id')->unique();
        $t->string('base_url')->default('https://otp.lynomia.com');
        $t->text('api_secret')->nullable();
        $t->string('otp_channel', 20)->default('sms');
        $t->boolean('sms_enabled')->default(0);
        $t->string('sms_mode', 50)->nullable();
        $t->string('sms_device')->nullable();
        $t->string('sms_gateway')->nullable();
        $t->unsignedTinyInteger('sms_sim')->nullable();
        $t->unsignedTinyInteger('sms_priority')->default(0);
        $t->boolean('whatsapp_enabled')->default(0);
        $t->string('whatsapp_account')->nullable();
        $t->boolean('is_active')->default(0);
        $t->timestamps();
    });
    echo "created otp_integrations (GATE F: no migration exists)\n";
}

$op = User::firstOrCreate(['email' => 'operator@example.test'], [
    'name' => 'Platform Operator', 'type' => 'super admin', 'password' => Hash::make('password'),
    'is_active' => 1, 'email_verified_at' => now(), 'created_by' => null, 'language' => 'en',
]);

$merchant = User::firstOrCreate(['email' => 'merchant@example.test'], [
    'name' => 'Amina Haddad', 'type' => 'admin', 'password' => Hash::make('password'),
    'is_active' => 1, 'email_verified_at' => now(), 'created_by' => $op->id, 'plan_id' => 1, 'language' => 'en',
]);

$store = Store::where('created_by', $merchant->id)->first();
if (! $store) {
    $store = Store::create([
        'name' => 'Damascus Textiles', 'email' => 'shop@example.test', 'slug' => 'damascus-textiles',
        'theme_id' => 'stylique', 'created_by' => $merchant->id, 'is_active' => 1, 'default_language' => 'en',
    ]);
}
$second = Store::where('created_by', $merchant->id)->where('slug', 'aleppo-soap')->first();
if (! $second) {
    $second = Store::create([
        'name' => 'Aleppo Soap Co', 'email' => 'soap@example.test', 'slug' => 'aleppo-soap',
        'theme_id' => 'stylique', 'created_by' => $merchant->id, 'is_active' => 1, 'default_language' => 'en',
    ]);
}
$merchant->current_store = $store->id;
$merchant->save();

// A role holding the merchant permissions, so the sidebar and the screens render.
$role = Role::where('name', 'p2dev-owner')->first();
if (! $role) {
    $role = Role::forceCreate([
        'name' => 'p2dev-owner', 'display_name' => 'Owner', 'guard_name' => 'web',
        'created_by' => $merchant->id, 'store_id' => $store->id,
    ]);
}
foreach ([
    'Manage Dashboard','Manage Order','Show Order','Manage Products','Create Product','Edit Product','Delete Product',
    // THE PLURAL NAMES ARE THE ONES THE CONTROLLER ACTUALLY CHECKS, and the singular ones above are
    // not synonyms for them. `ProductController::update()` gates on `isAbleTo('Edit Products')` and
    // `destroy()` on `'Delete Products'` -- both defined in `app/Models/Utility.php` and granted to a
    // real tenant owner there. The fixture held only `Edit Product` / `Delete Product`, so the
    // merchant could open the editor and never save: the update answered a `redirect()->back()` from
    // the permission gate, which the page showed as nothing at all. Measured, and the same class of
    // fixture gap as F33 -- a missing permission reads exactly like a broken button.
    'Edit Products','Delete Products',
    'Manage Product Category','Manage Product Brand','Manage Customer','Manage User','Manage Role',
    // P2-05-1 grants the EDIT permissions the four converted toggles now require, plus the
    // label and customer-status ones the lists gate their switches on. All five are seeded in
    // app/Models/Utility.php and granted to a real tenant owner's role there, so this brings
    // the dev fixture in line with production rather than loosening anything -- measured: the
    // fixture merchant got 403 on /product-brand-status and was redirected off /product-label.
    'Edit Product Brand','Manage Product Label','Edit Product Label','Status Customer',
    'Manage Store Setting','Manage Reports','Manage Order Reports','Manage Stock Reports','Manage Coupon',
    // P2-04-6. The order detail page gates its ENTIRE notes panel on `Manage Order Note`, and
    // the fixture merchant did not hold it -- so seeding 35 notes changed nothing on screen and
    // the panel still rendered as absent. All three are granted to a real tenant owner's role in
    // `app/Models/Utility.php:2874-2876`, so this brings the fixture in line with production
    // rather than loosening it. Measured: `isAbleTo('Manage Order Note')` was false for the
    // fixture merchant while `Show Order` was true, which is why the page opened at all.
    'Manage Order Note','Create Order Note','Delete Order Note',
    /*
     * P2-05-4. THE FIXTURE COULD NOT REACH EITHER SCREEN THIS SLICE CONVERTS, and it failed in
     * the most misleading way available.
     *
     * `Manage Attributes` was absent, so `/product-attributes` answered `redirect()->back()` --
     * which landed on the PREVIOUS screen in the harness's own loop. The run then measured the
     * category list while labelling every line `attributes`, and reported contrast failures
     * naming `#ORD-2047`, an order reference, on a screen with no orders on it. The harness now
     * asserts the URL it landed on before anything else; this closes the other half.
     *
     * The Edit/Delete permissions were absent too, which matters now that the row actions are
     * gated to match their handlers: without them the live check sees zero controls and cannot
     * measure the thing it exists to measure.
     *
     * All eleven are granted to the `admin` role -- a real tenant owner -- in
     * `app/Models/Utility.php:3080ff`, so this brings the dev fixture in line with production
     * rather than loosening anything.
     */
    'Create Product Category','Edit Product Category','Delete Product Category',
    'Manage Attributes','Create Attributes','Edit Attributes','Delete Attributes',
    'Manage Attributes Option','Create Attributes Option','Edit Attributes Option','Delete Attributes Option',
    /*
     * P2-05-5. THE STAFF AND ROLE WRITE PERMISSIONS, and the live check is what demanded them.
     *
     * The fixture held only `Manage User` / `Manage Role` -- enough to OPEN both lists, not enough
     * to act on a row. Once P2-05-5 gated the row actions to match their handlers
     * (`UserController::edit` on `Edit User`, `::destroy` on `Delete User`, and the role
     * equivalents), `check-row-actions-live.cjs` reported **0 actions per row on the staff list in
     * all four configurations**. That was the gate working, not breaking: the handler would have
     * refused this merchant anyway, so the controls correctly vanished.
     *
     * All seven are granted to the `admin` role -- a real tenant owner -- in `Utility.php`, so
     * this brings the fixture in line with production rather than loosening it. Same shape as
     * F127: a fixture that cannot reach the thing under test turns every assertion about it into
     * a free pass or, here, a confusing failure.
     */
    'Create User','Edit User','Delete User','Reset Password',
    'Create Role','Edit Role','Delete Role',
] as $name) {
    $p = Permission::firstOrCreate(['name' => $name], ['display_name' => $name]);
    if (! $role->hasPermission($name)) { $role->givePermission($p); }
}
if (! $merchant->hasRole($role->name)) { $merchant->addRole($role); }

/*
 * STAFF AND A SECOND ROLE, so the two screens P2-05-5 converts have something on them.
 *
 * Measured before adding this: the fixture had **0 users of type `staff` and 1 role**, so the
 * staff list rendered an empty table and the roles list a single row. Every per-row assertion in
 * a live check is satisfied for free by an empty table -- that is F102/F103 exactly, where a
 * harness reported names and contrast as PASSING on a table the delete tests had emptied. A
 * premise that cannot be met is worse than a missing check, because it reads as a pass.
 *
 * BOTH STATES OF THE LOGIN TOGGLE ARE SEEDED, so neither arm of `users/action.blade.php` goes
 * unrendered and unmeasured.
 *
 * AND THE THIRD STATE THE VIEW USED TO BRANCH ON DOES NOT EXIST. That view tested
 * `is_enable_login == 0 && $user->password == null`, and `users.password` is `string` NOT NULL as
 * migrated (`create_users_table:21`, no later migration relaxes it) -- the insert here refused
 * with "NOT NULL constraint failed: users.password" when this fixture first tried to create such
 * a user. So that condition was unsatisfiable, not merely duplicated. Scoped claim: that is true
 * of the MIGRATED schema; production's is not verified here, and CLAUDE.md's standing warning is
 * that the migrations are not the schema. The branch was collapsed on the independent ground
 * that it was byte-identical to its `@else`, which holds either way.
 */
$staffRole = Role::where('name', 'p2dev-staff')->first();
if (! $staffRole) {
    $staffRole = Role::forceCreate([
        'name' => 'p2dev-staff', 'display_name' => 'Shop Assistant', 'guard_name' => 'web',
        'created_by' => $merchant->id, 'store_id' => $store->id,
    ]);
}
foreach (['Manage Dashboard', 'Manage Order', 'Show Order', 'Manage Products'] as $name) {
    $p = Permission::firstOrCreate(['name' => $name], ['display_name' => $name]);
    if (! $staffRole->hasPermission($name)) { $staffRole->givePermission($p); }
}

foreach ([
    ['email' => 'staff.rami@example.test',  'name' => 'Rami Haddad',  'login' => 1],
    ['email' => 'staff.lina@example.test',  'name' => 'Lina Khoury',  'login' => 0],
    ['email' => 'staff.jad@example.test',   'name' => 'Jad Mansour',  'login' => 1],
] as $row) {
    $member = User::firstOrCreate(['email' => $row['email']], [
        'name' => $row['name'],
        'type' => 'staff',
        'password' => Hash::make('password'),
        'is_active' => 1,
        'email_verified_at' => now(),
        'created_by' => $merchant->id,
        'current_store' => $store->id,
        'language' => 'en',
    ]);

    /*
     * SET UNCONDITIONALLY, AND THAT IS NOT BELT-AND-BRACES. The first version guarded this with
     * `if ((int) $member->is_enable_login !== (int) $row['login'])` and the guard was always
     * FALSE on a freshly created row: `firstOrCreate()` does not read column defaults back into
     * the model instance, so `$member->is_enable_login` was NULL in memory -- `(int) null === 0`
     * -- while the database row carried the column's own default of '1'. Every staff member came
     * out enabled and the seeder reported success.
     *
     * Caught by querying the raw table rather than trusting the seeder's own output: the Eloquent
     * read and the `DB::table()` read AGREED here, so this was a stale in-memory attribute rather
     * than the `Cachable` trap -- but it is the same family of false reading, and checking the
     * table is what separates them.
     */
    $member->is_enable_login = $row['login'];
    $member->save();

    if (! $member->hasRole($staffRole->name)) { $member->addRole($staffRole); }
}
$merchant->flushCache();

// Products, with a deliberate mix of stock states so the list shows real badges.
$rows = [
    ['Damask Cotton Scarf', 24.00, 48, 0],
    ['Hand-loomed Table Runner', 65.00, 3, 5],
    ['Brocade Cushion Cover', 32.50, 0, 5],
    ['Linen Tea Towel Set', 18.00, 120, 10],
    ['Silk Wall Hanging', 180.00, 7, 5],
];
/*
 * P2-06-4 NEEDS MORE THAN ONE PAGE. `check-table-prefs-live.cjs` asserts that a restored page
 * NUMBER is dropped, and with five rows there is no page two -- `t.page(1)` is a no-op, `start`
 * stays 0, and that assertion passes against a feature that stores nothing. Measured: the first
 * version of that check passed with the sanitiser disabled, which is exactly the vacuous shape
 * this project keeps catching. Thirty-two rows gives two pages at a length of 25.
 *
 * "Panel" is in every generated name ON PURPOSE, so a search can match many rows while matching
 * FEWER THAN ALL of them -- a filtered count that differs from the total is what makes
 * "the search term was dropped" measurable rather than assumed.
 */
for ($i = 1; $i <= 27; $i++) {
    $rows[] = [sprintf('Woven Panel No. %02d', $i), 12.00 + $i, ($i % 7) * 4, 5];
}

foreach ($rows as [$name, $price, $stock, $low]) {
    // forceCreate: `created_by` is NOT NULL in the schema and NOT in Product's $fillable,
    // so a mass-assigned create drops it and the insert fails on the constraint.
    $slug = \Illuminate\Support\Str::slug($name);
    if (Product::where('slug', $slug)->where('store_id', $store->id)->exists()) { continue; }
    Product::forceCreate([
        'slug' => $slug, 'store_id' => $store->id,
        'name' => $name, 'description' => 'A sample catalogue row for Phase 02 screenshots.',
        'price' => $price, 'sale_price' => 0, 'track_stock' => 1, 'product_stock' => $stock,
        'low_stock_threshold' => $low, 'status' => 1, 'product_type' => null,
        'variant_product' => 0, 'created_by' => $merchant->id,
        'stock_status' => $stock > 0 ? 'in_stock' : 'out_of_stock',
    ]);
}

/*
 * P2-05-1 fixtures: brands, labels and customers, so the three toggles that became POST can be
 * driven in a real browser. Invented data only -- the brief forbids production data in
 * screenshots and the #120 dump is not on this branch.
 *
 * `created_by` and `store_id` are set EXPLICITLY on every row: neither is in the models'
 * $fillable, so a mass-assigned create drops them and the row becomes invisible to the store
 * predicates the handlers now carry.
 */
foreach ([['Damascene Silk', 1, 1], ['Aleppo Weave', 1, 0], ['Homs Cotton', 0, 0]] as [$bname, $bstatus, $bpopular]) {
    $bslug = \Illuminate\Support\Str::slug($bname);
    if (! \App\Models\ProductBrand::where('slug', $bslug)->where('store_id', $store->id)->exists()) {
        \App\Models\ProductBrand::forceCreate([
            'name' => $bname, 'slug' => $bslug, 'logo' => null,
            'status' => $bstatus, 'is_popular' => $bpopular,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
    }
}

foreach ([['New Arrival', 1], ['Clearance', 1], ['Limited', 0]] as [$lname, $lstatus]) {
    $lslug = \Illuminate\Support\Str::slug($lname);
    if (! \App\Models\ProductLabel::where('slug', $lslug)->where('store_id', $store->id)->exists()) {
        \App\Models\ProductLabel::forceCreate([
            'name' => $lname, 'slug' => $lslug, 'status' => $lstatus,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
    }
}

foreach ([['Layla', 'Haddad', 1], ['Omar', 'Khalil', 1], ['Nour', 'Saleh', 0]] as [$first, $last, $cstatus]) {
    $email = strtolower($first . '.' . $last) . '@example.test';

    /*
     * RESTORE A SOFT-DELETED FIXTURE CUSTOMER rather than skip it, and the reason is a measured
     * trap rather than tidiness.
     *
     * `withoutGlobalScopes()` drops the SoftDeletingScope along with StoreScope, so an ARCHIVED
     * customer still satisfies `exists()` and the create below was skipped -- permanently. Driving
     * the customer list's delete control archived all three fixture customers, and from then on
     * every reseed left the screen empty while reporting success. A live browser check then
     * measured an empty list and passed its accessible-name and contrast assertions **vacuously**,
     * which is the exact failure mode CLAUDE.md warns about: the fixture was gone, not the defect
     * fixed.
     *
     * `customers.deleted_at` is the only thing to undo -- `CustomerController::destroy` soft
     * deletes -- so the row comes back with its own id, and anything referencing it still resolves.
     */
    $archived = \App\Models\Customer::withoutGlobalScopes()
        ->where('email', $email)
        ->whereNotNull('deleted_at')
        ->first();

    if ($archived !== null) {
        \DB::table('customers')->where('id', $archived->id)->update([
            'deleted_at' => null,
            'status' => $cstatus,
            'regiester_date' => $archived->regiester_date ?: now()->subDays(30),
            'updated_at' => now(),
        ]);
    }

    if (! \App\Models\Customer::withoutGlobalScopes()->where('email', $email)->exists()) {
        /*
         * `regiester_date` (sic -- the column is misspelled in the schema) is REQUIRED for the
         * status switch to render: customer/status.blade.php wraps it in
         * `@if ($customer->regiester_date != null)`. Measured -- without it the customer list
         * showed three raw zeros where the switch belongs, which read as a defect and was a
         * fixture gap.
         */
        \App\Models\Customer::forceCreate([
            'first_name' => $first, 'last_name' => $last, 'email' => $email,
            'password' => Hash::make('password'), 'status' => $cstatus,
            'regiester_date' => now()->subDays(30),
            'store_id' => $store->id,
        ]);
    }
}

// Orders across the statuses the dashboard partitions, including 7 and 8 -- the two
// values that are NOT fulfilment states (ledger F0), so the preview's three-reading
// presentation has something real to show.
$orders = [
    ['ORD-2041', 0, 'Unpaid', 148.00],
    ['ORD-2042', 4, 'Paid', 65.00],
    ['ORD-2043', 6, 'Paid', 212.50],
    ['ORD-2044', 1, 'Paid', 36.00],
    ['ORD-2045', 2, 'Unpaid', 180.00],
    ['ORD-2046', 7, 'Partially Paid', 97.00],
    ['ORD-2047', 8, 'Unpaid', 54.00],
];

/*
 * `orders.product_id` IS WHAT THE DASHBOARD'S BEST-SELLING BLOCK READS, not `product_json`.
 * `HomeController` plucks `product_id`, splits it on commas and counts the ids. Leaving it at
 * its default of '0' meant `topSellingProductIds` was `[0]`, nothing matched, and the block
 * rendered its EMPTY state while looking perfectly healthy -- so the feature was built, shipped
 * and never once seen with data in it. Found by driving the dashboard and reading the card.
 *
 * The lists below give the orders overlapping products, so one is genuinely the best seller
 * rather than every product tying at one.
 */
$ssOrderProducts = [
    'ORD-2041' => '1,4',
    'ORD-2042' => '1,2',
    'ORD-2043' => '1,3',
    'ORD-2044' => '2,4',
    'ORD-2045' => '1',
    'ORD-2046' => '2',
    'ORD-2047' => '5',
];

foreach ($orders as [$ref, $status, $pay, $total]) {
    if (Order::where('product_order_id', $ref)->exists()) { continue; }
    Order::create([
        'product_order_id' => $ref,
        'order_date' => now()->subDays(random_int(0, 20)),
        'customer_id' => 0, 'is_guest' => 1,
        'product_json' => json_encode([
            ['product_id' => 1, 'name' => 'Damask Cotton Scarf', 'qty' => 2, 'price' => 24.00,
             'total_orignal_price' => 48.00, 'final_price' => 48.00],
            ['product_id' => 4, 'name' => 'Linen Tea Towel Set', 'qty' => 1, 'price' => 18.00,
             'total_orignal_price' => 18.00, 'final_price' => 18.00],
        ]),
        // `product_price` is what order_detail() reports as the SUBTOTAL
        // (Order.php:516, `SetNumber($order->product_price)`). Leaving it unset made the
        // panel show "Subtotal $0,00" beside real line items -- a fixture artifact, found in
        // a screenshot of the running application.
        'product_price' => 66.00,
        // See the note above the list: this, not product_json, is what the dashboard counts.
        'product_id' => $ssOrderProducts[$ref] ?? '1',
        'tax_price' => 0, 'delivery_price' => 0, 'coupon_price' => 0,
        'final_price' => $total, 'payment_type' => 'cod', 'payment_status' => $pay,
        'delivered_status' => $status, 'store_id' => $store->id,
    ]);
}

/*
 * THE ORDER DETAIL PAGE'S THREE EMPTY BLOCKS.
 * =================================================================================================
 *
 * `/order-view/{id}` renders a shipping card, a billing card and an order-notes panel, and NONE of
 * them has ever been seen with content in it: `order_billing_details` and `order_notes` were both
 * EMPTY in this fixture, and so were `countries`, `states` and `cities`, which the two address
 * cards resolve their state/country/city through. Every field rendered blank and the notes panel
 * rendered nothing at all.
 *
 * That is P2-02-9's defect on a second page. An empty block looks exactly like a healthy block
 * with nothing to show, which is what it is for -- so a screenshot of a blank card is not evidence
 * that the card is wrong, and it is not evidence that it is right either. Seeding these before the
 * design-system pass is the only way the pass gets reviewed against the page merchants see.
 *
 * ONE ROW PER ORDER, and ONE NOTE OF EACH OF THE FIVE KINDS, because the notes panel styles them
 * differently and the five branches had already drifted apart (two carry `text-white` on the
 * delete icon and three do not). All five have to be on screen at once to see that.
 */
$ssCountry = DB::table('countries')->where('name', 'Syria')->value('id')
    ?: DB::table('countries')->insertGetId(['name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);

$ssState = DB::table('states')->where('name', 'Damascus Governorate')->value('id')
    ?: DB::table('states')->insertGetId([
        'name' => 'Damascus Governorate', 'country_id' => $ssCountry,
        'created_at' => now(), 'updated_at' => now(),
    ]);

$ssCity = DB::table('cities')->where('name', 'Damascus')->value('id')
    ?: DB::table('cities')->insertGetId([
        'name' => 'Damascus', 'country_id' => $ssCountry, 'state_id' => $ssState,
        'created_at' => now(), 'updated_at' => now(),
    ]);

/*
 * NOT REAL PEOPLE AND NOT REAL CONTACT DETAILS. The brief forbids real customer data in a
 * screenshot, and this fixture exists to be screenshotted. The name is invented, the address is a
 * street that is not one, and the mailbox and phone are in the reserved ranges
 * (`example.test`, +963 9XX XXX XXX with an all-zero subscriber part).
 */
foreach (Order::where('store_id', $store->id)->get() as $ssOrder) {
    if (DB::table('order_billing_details')->where('order_id', $ssOrder->id)->exists()) { continue; }

    DB::table('order_billing_details')->insert([
        'order_id' => $ssOrder->id,
        'product_order_id' => $ssOrder->product_order_id,
        'first_name' => 'Rana', 'last_name' => 'Khalil',
        'email' => 'rana.khalil@example.test',
        'telephone' => '+963 900 000 000',
        'company_name' => '',
        'address' => '12 Souk Al-Hamidiyah', 'postcode' => '11001',
        'country' => $ssCountry, 'state' => $ssState, 'city' => $ssCity,
        'delivery_address' => '12 Souk Al-Hamidiyah', 'delivery_postcode' => '11001',
        'delivery_country' => $ssCountry, 'delivery_state' => $ssState, 'delivery_city' => $ssCity,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/*
 * The five note kinds, on EVERY order rather than on one.
 *
 * The first attempt put them on `orderBy('id')->first()` and the browser check opened the order
 * the LIST shows first, which is a different one -- so the panel was still empty and the run
 * still reported `notes=0`. Rather than guess which order a reviewer will open, or encode the
 * list's sort order here where it would silently go stale, every order carries the set. Five
 * notes on seven orders is a fixture, not a dataset.
 *
 * The `status` / `note_type` pairs are the ones `order/view.blade.php` branches on, read from
 * the view rather than invented -- otherwise the fixture would exercise a sixth branch that
 * does not exist and leave one of the five real ones unseen.
 */
foreach (Order::where('store_id', $store->id)->get() as $ssNoteOrder) {
    if (\App\Models\OrderNote::where('order_id', $ssNoteOrder->id)->exists()) { continue; }

    /*
     * THE FIRST FIVE ARE THE SHAPES `order/view.blade.php` HAS BRANCHES FOR. The last three are
     * the shapes its OTHER writers produce, and they are in the fixture because the page DROPS
     * them -- F180. Measured, not reasoned: with all eight rows present for one order, the page
     * renders five.
     *
     *   `OrderNote::addOrderNote()` writes 'Order Created' / 'Stock Manage' /
     *   'Order status change', which the view knows. But `OrderController::store()` writes
     *   'Order created' with a LOWERCASE c, `Api\DashboardController` writes the same, and it
     *   also writes 'Customer note' / 'customer', which matches no branch at all. Those notes are
     *   stored and never shown.
     *
     * They stay in the fixture so that any later probe of this page sees the drop rather than a
     * tidy five-note timeline, and so the fix -- when it is taken as its own slice -- has
     * something to measure against.
     */
    foreach ([
        ['Stock Manage',        null,            'Stock reduced by 2 for Damask Cotton Scarf.'],
        ['Order Created',       null,            'Order placed from the storefront.'],
        ['Order status change', null,            'Status changed to Confirmed.'],
        ['',                    'private_note',  'Customer asked for delivery after 5pm. Not visible to them.'],
        ['',                    'to_customer',   'Your order is being prepared and ships tomorrow.'],
        // F180: written by OrderController::store() and never rendered.
        ['Order created',       'created',       'Order created manually by admin.'],
        // F180: written by Api\DashboardController and never rendered.
        ['Order created',       'system',        'Order created via Admin API.'],
        ['Customer note',       'customer',      'Please leave the parcel with the concierge.'],
    ] as [$ssStatus, $ssType, $ssText]) {
        \App\Models\OrderNote::create([
            'order_id' => $ssNoteOrder->id,
            // NULL, not 0: `order_notes.customer_id` carries a FOREIGN KEY to `customers`, and
            // SQLite enforces it, so 0 fails the insert. These notes are written by staff and
            // have no customer anyway -- which is the same reason the page cannot attribute
            // them to anyone (there is no author column at all).
            'customer_id' => null,
            'notes' => $ssText,
            'note_type' => $ssType,
            'status' => $ssStatus,
            'store_id' => $store->id,
        ]);
    }
}

/*
 * A PLAN, because the product editor cannot save without one.
 *
 * `ProductController::store()` gates on the merchant's plan:
 *
 *     $plan = Plan::find(User::find($user->creatorId())->plan_id);
 *     ... $total_products < $plan->max_products || $plan->max_products == -1
 *
 * The fixture merchant carries `plan_id = 1` and the `plans` table was EMPTY, so `$plan` was
 * null and the save died with
 *
 *     {"flag":"error","msg":"Attempt to read property \"max_products\" on null"}
 *
 * -- store()'s own try/catch returning the exception text verbatim to the browser. Another
 * fixture gap that reads exactly like a broken save button (the F33 lesson), and the last one
 * standing between this fixture and a product that actually saves.
 *
 * `max_products = -1` is the unlimited sentinel the gate itself names, so the fixture does not
 * silently cap itself at an arbitrary number.
 */
if (\App\Models\Plan::count() === 0) {
    \App\Models\Plan::forceCreate([
        'id' => 1,
        'name' => 'P2 Dev Plan',
        'price' => 0,
        'duration' => 'Unlimited',
        'themes' => '',
        'max_stores' => -1,
        'max_products' => -1,
        'max_users' => -1,
        'storage_limit' => '-1',
        'enable_domain' => 0,
        'enable_subdomain' => 0,
        'trial' => 0,
        'trial_days' => 0,
        'is_disable' => 0,
        'modules' => '',
    ]);
}

/*
 * CATEGORIES, TAGS AND A TAX, so the product editor can actually be SAVED.
 *
 * WHY THIS WAS MISSING AND WHAT IT COST. `ProductController::store()` validates
 * `category_id` as required, and `create()` fills the picker from
 * `Category::where('store_id', getCurrentStore())`. The fixture seeded 32 products but no
 * categories, so the picker held nothing but its placeholder and EVERY attempt to create a
 * product from the UI answered
 *
 *     {"flag":"error","msg":"The category id field is required."}
 *
 * which looks exactly like a broken save button. It is the F33 lesson again: the first browser
 * run reported failures that were all fixture gaps, and reading them as product defects would
 * have produced a wrong fix. `tags` and `taxes` were empty for the same reason -- `tag_id[]`
 * carries the HTML `required` attribute on the create form with zero options to satisfy it.
 *
 * INVENTED DATA ONLY, like everything else in this file.
 */
$categories = [];
foreach ([
    ['name' => 'Textiles',  'slug' => 'textiles'],
    ['name' => 'Soaps',     'slug' => 'soaps'],
    ['name' => 'Homeware',  'slug' => 'homeware'],
] as $row) {
    $categories[] = \App\Models\Category::firstOrCreate(
        ['slug' => $row['slug'], 'store_id' => $store->id],
        [
            'name' => $row['name'],
            'parent_id' => 0,
            'trending' => 0,
            'status' => 1,
            'store_id' => $store->id,
        ]
    );
}

/*
 * A CHILD CATEGORY, so the parent-category select actually has a hierarchy in it.
 *
 * P2-05-4 needs it to demonstrate a property that only exists once a category has a parent:
 * `buildCategoryTree()` emits `&nbsp;` indent markup AND the merchant-written name into one
 * string that eight views print raw, so the name has to be escaped while the indent stays live.
 * With three flat categories the live check reported "4 options, 0 indented" -- every assertion
 * about the indent passing because there was no indent to get wrong.
 */
\App\Models\Category::firstOrCreate(
    ['slug' => 'textiles-scarves', 'store_id' => $store->id],
    [
        'name' => 'Scarves & Shawls',
        'parent_id' => $categories[0]->id,
        'trending' => 0,
        'status' => 1,
        'store_id' => $store->id,
    ]
);

/*
 * `tags.slug` is NOT NULL, which was worth knowing beyond this fixture. Of the FOUR places
 * ProductController creates a Tag from an unresolved posted value, two set the slug and two
 * did not -- the two variant branches, store():639 and update():1696. Those two hit the same
 * constraint this seeder did. They are now fixed (F62); the comment is kept because the
 * asymmetry is the kind a later edit re-introduces, and because the earlier version of this
 * note said "update() passes NO slug", which was true of one of its two tag blocks and false
 * of the other.
 */
foreach (['handmade', 'damascus', 'cotton'] as $tagName) {
    if (! \App\Models\Tag::where('name', $tagName)->where('store_id', $store->id)->exists()) {
        /* forceCreate: `created_by` is NOT NULL and is not in the model's $fillable, so a
           mass-assigned create drops it and the insert fails on the constraint. */
        \App\Models\Tag::forceCreate([
            'name' => $tagName,
            'slug' => $tagName,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);
    }
}

if (\Illuminate\Support\Facades\Schema::hasTable('taxes')
    && \App\Models\Tax::where('store_id', $store->id)->count() === 0) {
    /* Columns asserted against the live table rather than assumed: `taxes` has no `type` here,
       and a seeder that guesses a schema fails the way this one first did. */
    $taxColumns = \Illuminate\Support\Facades\Schema::getColumnListing('taxes');
    $tax = array_filter([
        'name' => 'Standard',
        'rate' => 10,
        'status' => 1,
        'store_id' => $store->id,
        'created_by' => $merchant->id,
    ], static fn ($k) => in_array($k, $taxColumns, true), ARRAY_FILTER_USE_KEY);
    \App\Models\Tax::forceCreate($tax);
}

/* Give the existing products a category, so the list's category column and its filter have
   something to show and the fixture is self-consistent. */
$catIds = array_map(static fn ($c) => $c->id, $categories);
if ($catIds) {
    foreach (\App\Models\Product::where('store_id', $store->id)->get() as $i => $p) {
        if (empty($p->category_id)) {
            $p->category_id = $catIds[$i % count($catIds)];
            $p->save();
        }
    }
}

/* ---------------------------------------------------------------------------------------
 * P2-03-4. ATTRIBUTES, VARIANTS AND IMAGES.
 *
 * Without these the media and variant halves of the product editor CANNOT BE DRIVEN AT ALL,
 * which is what the first survey of them measured: `product_attributes`,
 * `product_attribute_options`, `product_variants` and `product_images` were all at 0 rows, so
 * `#attribute_id` rendered with zero options and stayed invisible even with the variant toggle
 * on, and the existing-image gallery had nothing to show. Same class as the categories/Plan/
 * permission gaps that blocked P2-03-3 (ledger F33): a fixture that cannot reach the screen.
 *
 * THE ENCODING IS COPIED FROM THE CONTROLLER, NOT INVENTED. `ProductController::store():189-216`
 * builds `products.attribute_id` as `implode(',', $request->attribute_no)` and
 * `products.product_attribute` as a JSON array of
 *   { attribute_id, values[], visible_attribute_<id>, for_variation_<id> }
 * so a fixture that guessed a different shape would exercise a product the application could
 * never have produced.
 * ------------------------------------------------------------------------------------------ */

$attrSpec = [
    /* `M/L` IS A DELIBERATE CANARY, not a typo. F72: the variant key the application builds from
       these terms becomes a jQuery class SELECTOR, and only spaces are stripped -- so a term
       containing any CSS-special character (`/`, `.`, `#`, `:`) produced
       `.down_product_M/L-Natural`, an invalid selector that THREW and aborted the handler, so the
       downloadable / virtual / manage-stock toggles stopped working for every variant on the page.
       `product_attribute_options.terms` is validated `required` and nothing else, so this is an
       ordinary thing for a merchant to type. Keeping one in the fixture means any future page-error
       check exercises it instead of discovering it again. */
    'Size'   => ['S', 'M', 'L', 'M/L'],
    'Colour' => ['Natural', 'Indigo'],
];
$attrIds = [];
foreach ($attrSpec as $attrName => $terms) {
    $attr = \App\Models\ProductAttribute::where('name', $attrName)->where('store_id', $store->id)->first();
    if (! $attr) {
        // `slug` is NOT NULL with no default on this table too.
        $attr = \App\Models\ProductAttribute::forceCreate([
            'name' => $attrName,
            'slug' => \Illuminate\Support\Str::slug($attrName),
            'store_id' => $store->id,
        ]);
    }
    $attrIds[$attrName] = $attr->id;

    foreach ($terms as $order => $term) {
        $exists = \App\Models\ProductAttributeOption::where('attribute_id', $attr->id)
            ->where('terms', $term)->where('store_id', $store->id)->exists();
        if (! $exists) {
            // `order` is NOT NULL default '0'; it is set explicitly so the terms have a
            // stable sequence rather than insertion order.
            \App\Models\ProductAttributeOption::forceCreate([
                'attribute_id' => $attr->id,
                'terms' => $term,
                'order' => $order,
                'store_id' => $store->id,
            ]);
        }
    }
}

/* A product that really is a variant product, so the combination table has something to
 * render. `variant`, `sku` and `price` are NOT NULL with no default on product_variants. */
$variantProduct = Product::where('store_id', $store->id)->orderBy('id')->first();
if ($variantProduct) {
    /* The flag and the rows are seeded INDEPENDENTLY. An earlier version wrapped both in
       `if ((int) $variantProduct->variant_product !== 1)`, so once the flag was set a re-run
       skipped the variant ROWS entirely -- and after the rows were deleted to correct their
       separator, re-seeding reported `variants=0` and the variant UI had nothing to show again.
       A fixture has to be idempotent per THING, not per flag. */
    $optionRows = [];
    foreach ($attrSpec as $attrName => $terms) {
        $id = $attrIds[$attrName];
        $optionRows[] = [
            'attribute_id' => (string) $id,
            'values' => $terms,
            'visible_attribute_' . $id => 'on',
            'for_variation_' . $id => 'on',
        ];
    }
    $variantProduct->variant_product = 1;
    $variantProduct->attribute_id = implode(',', array_values($attrIds));
    $variantProduct->product_attribute = json_encode($optionRows);
    $variantProduct->save();

    $i = 0;
    foreach ($attrSpec['Size'] as $size) {
        foreach ($attrSpec['Colour'] as $colour) {
            /* THE SEPARATOR IS THE APPLICATION'S OWN, NOT A GUESS. ProductController builds the
               variant key as `$str .= '-' . str_replace(' ', '', $item)` (`:1766-1768`), so a
               Size/Colour product really is `S-Natural`. The first version of this fixture used
               `/` and produced a page error the UI could never have caused -- a jQuery selector
               `.down_product_S/Natural`. An unfaithful fixture manufactures its own defects. */
            $label = $size . '-' . $colour;
            /*
             * RESTORE A MUTATED VARIANT ROW rather than skip it, for the same reason the customer
             * block above restores an archived customer -- and this one was caught the same way.
             *
             * MEASURED: driving an ordinary product save on a variant product whose
             * `product_attribute` marks an attribute as used for variations zeroed 11 of 12
             * `variation_price` values (D-09 / F82-F83, the corrected diagnosis). Reseeding then
             * reported success and left every price at 0, because `exists()` was true. A later
             * price measurement would have started from a corrupted baseline and read as a defect
             * -- or, worse, as a pass.
             *
             * The row is UPDATED to the figures this fixture declares, not deleted and recreated:
             * its id is referenced by `products.default_variant_id` and by any cart or order line
             * the fixture produced, so recreating it would break those while looking tidy.
             */
            $existing = \App\Models\ProductVariant::where('product_id', $variantProduct->id)
                ->where('variant', $label)->first();

            if ($existing !== null) {
                \DB::table('product_variants')->where('id', $existing->id)->update([
                    'price' => 39 + ($i * 2),
                    'variation_price' => null,
                    'stock' => 4 + $i,
                    'low_stock_threshold' => 2,
                    'stock_status' => 'in_stock',
                    'updated_at' => now(),
                ]);
                (new \App\Models\ProductVariant)->flushCache();
                $i++;
                continue;
            }
            \App\Models\ProductVariant::forceCreate([
                'product_id' => $variantProduct->id,
                'variant' => $label,
                'sku' => 'SKU-' . strtoupper(substr(md5($variantProduct->id . $label), 0, 8)),
                'price' => 39 + ($i * 2),
                'stock' => 4 + $i,
                'low_stock_threshold' => 2,
                'stock_status' => 'in_stock',
                'store_id' => $store->id,
            ]);
            $i++;
        }
    }

    /*
     * PRUNE VARIANTS THIS FIXTURE DID NOT DECLARE, so the variant set is deterministic.
     *
     * Driving the product editor's rebuild path creates variants from whatever option set the
     * browser posted -- a run that posted only the Size terms left four single-dimension rows
     * (`S`, `M`, `L`, `M/L`) beside the eight Size-Colour ones. They are probe residue, not
     * fixture rows, and leaving them makes "how many variants does this product have" depend on
     * what was last driven against it. A measurement that cannot state its own starting point is
     * not a measurement.
     *
     * SAFE, and checked rather than assumed: nothing references them. Verified before writing
     * this -- 0 rows in `products.default_variant_id` and 0 in `carts.variant_id` pointed at the
     * four strays. The delete is still scoped by BOTH product_id and the declared label set, so
     * it can only ever remove rows for this one fixture product.
     */
    $declared = [];
    foreach ($attrSpec['Size'] as $size) {
        foreach ($attrSpec['Colour'] as $colour) {
            $declared[] = $size . '-' . $colour;
        }
    }

    $pruned = \App\Models\ProductVariant::where('product_id', $variantProduct->id)
        ->whereNotIn('variant', $declared)
        ->delete();

    if ($pruned > 0) {
        (new \App\Models\ProductVariant)->flushCache();
    }
}

/* Gallery images, with REAL FILES on disk, because the gallery renders an <img> and a broken
 * one is indistinguishable from a missing affordance when you are surveying the screen.
 * `/public/uploads/` is gitignored, so nothing here is committed. */
/* The path must be `uploads/<storeId>/...`. P1-SEC-28's StoredPathPolicy refuses anything
   whose first segment under `uploads/` is not the owning store's folder, and it refused this
   fixture's first attempt at `uploads/p2dev/` -- the control working exactly as designed, on a
   fixture rather than on an attacker. */
/* THE FIXTURE MUST WRITE WHERE THE APPLICATION WRITES, or the dev environment is not faithful.
   `Utility::upload_file()` stores through the `theme` disk, whose root is `base_path()` -- so a
   real upload lands at `<repo>/uploads/<store>/...`, and all 337 tracked upload files in this
   repository are at that same repo-root path (0 under `public/uploads/`). This line used
   `public/uploads/`, so the SEEDED images resolved over HTTP while images the application itself
   uploaded did not, and a harness checking "the new cover renders" failed against working code.
   The stored DB path is unchanged -- `uploads/<store>/p2dev/...`, which is what `get_file()`
   expects -- only the disk location is corrected to match it. */
$uploadDir = dirname(__DIR__) . '/uploads/' . $store->id . '/p2dev';
if (! is_dir($uploadDir)) { @mkdir($uploadDir, 0775, true); }
$swatches = ['a' => [196, 164, 132], 'b' => [ 72, 101, 128], 'c' => [140, 120, 150]];
foreach ($swatches as $key => $rgb) {
    $file = $uploadDir . '/swatch-' . $key . '.png';
    if (file_exists($file)) { continue; }
    if (function_exists('imagecreatetruecolor')) {
        $im = imagecreatetruecolor(240, 240);
        imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
        imagepng($im, $file);
        imagedestroy($im);
    } else {
        // 1x1 PNG, so the path at least resolves where GD is absent
        file_put_contents($file, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='));
    }
}
$galleryTargets = Product::where('store_id', $store->id)->orderBy('id')->limit(2)->get();
foreach ($galleryTargets as $gp) {
    /* A COVER IMAGE TOO, because its absence was mistaken for a defect. The edit view renders
       `<img id="upcoverImg" src="{{ get_file($product->cover_image_path) }}">` and the fixture left
       `cover_image_path` NULL, so a survey of the editor reported "the existing cover is not
       previewed" against code that renders it correctly -- `get_file(null)` simply returns null.
       Seeding one means the media half of the editor can be driven with an existing cover rather
       than only with a freshly chosen file. Written through Eloquent, not a raw update, because
       `Product` paths go through StoredPathPolicy on `saving` (P1-SEC-28) and a raw write would
       skip the control this fixture should be exercising.
       THIS SITS ABOVE THE `$have >= 3` GUARD ON PURPOSE: the first version put it after, so the
       `continue` skipped it for exactly the products that already had their gallery -- which is
       every product on a second run -- and the cover stayed NULL. */
    if (empty($gp->cover_image_path)) {
        $coverPath = 'uploads/' . $store->id . '/p2dev/swatch-a.png';
        $gp->cover_image_path = $coverPath;
        $gp->cover_image_url = $coverPath;
        $gp->save();
    }

    $have = \App\Models\ProductImage::where('product_id', $gp->id)->count();
    if ($have >= 3) { continue; }
    foreach (array_keys($swatches) as $key) {
        $path = 'uploads/' . $store->id . '/p2dev/swatch-' . $key . '.png';
        if (\App\Models\ProductImage::where('product_id', $gp->id)->where('image_path', $path)->exists()) { continue; }
        \App\Models\ProductImage::forceCreate([
            'product_id' => $gp->id,
            'image_path' => $path,
            'image_url' => $path,
            'store_id' => $store->id,
        ]);
    }

}

/*
 * ONE REFUND REQUEST (P2.5-WAVE-11). `order_refunds` was empty in this fixture, so
 * `/refund-request/{id}` and `order/refund_details.blade.php` could not be rendered at all:
 * `OrderRefundController::show()` dereferences `product_refund_id` on `OrderRefund::first()`,
 * which was null. One idempotent row for the first store order. `product_refund_id` names
 * product 4 (Linen Tea Towel Set, a NON-variant, so `Product::find()->name` resolves without a
 * `ProductVariant` lookup that would throw). Status `Processing` is the initial pending state the
 * refund-detail view renders with its full action set; `attachments` is an empty array so the
 * evidence-image block is correctly skipped rather than pointing at a missing upload.
 */
$ssRefundOrder = Order::where('store_id', $store->id)->orderBy('id')->first();
if ($ssRefundOrder && ! \App\Models\OrderRefund::where('order_id', $ssRefundOrder->id)->exists()) {
    \App\Models\OrderRefund::create([
        'order_id' => $ssRefundOrder->id,
        'refund_status' => 'Processing',
        'refund_reason' => 'Item arrived with a damaged seam',
        'custom_refund_reason' => '',
        'attachments' => json_encode([]),
        'product_refund_id' => json_encode([
            ['product_refund_id' => 4, 'quantity' => 1, 'return_price' => '18.00'],
        ]),
        'product_refund_price' => '18.00',
        'refund_amount' => 18.00,
        'store_id' => $store->id,
    ]);
}

/*
 * THE CUSTOMER TIMELINE'S SEVEN EVENT TYPES (P2.5-WAVE-16b).
 *
 * `activity_logs` was EMPTY, so /customer-timeline/{id} rendered nothing at all -- which is how
 * the missing empty state was found, but it also meant the seven coloured date pills
 * (.register-timeline ... .order-timeline, custom.css:1972-1997) could not be rendered and so
 * their contrast could not be MEASURED in either theme. A live reading returned no elements.
 *
 * One row per `log_type` the view branches on, so every branch and every pill colour is on screen
 * at once. The `remark` payload carries EVERY key any branch decodes (date, order_date, order_id,
 * payment_type, price, product, variant) rather than a per-type shape: a branch that finds a key
 * missing throws on `->` and takes the whole screen with it, and this is a fixture, not a model of
 * what the application writes.
 *
 * product 4 is NON-variant (Linen Tea Towel Set) and variant 1 exists, so ActivityLog::products()
 * and ::variants() both resolve to a real name instead of null.
 */
$ssTimelineCustomer = \App\Models\Customer::withoutGlobalScopes()
    ->where('store_id', $store->id)->orderBy('id')->first();

if ($ssTimelineCustomer && ! \App\Models\ActivityLog::where('customer_id', $ssTimelineCustomer->id)->exists()) {
    $ssRemark = json_encode([
        'date' => now()->subDays(6)->format('Y-m-d H:i:s'),
        'order_date' => now()->subDays(2)->format('Y-m-d'),
        'order_id' => 'ORD-2041',
        'payment_type' => 'cod',
        'price' => '48.00',
        'product' => 4,
        'variant' => 1,
    ]);

    $ssLogTypes = ['register', 'last login', 'add wishlist', 'delete wishlist',
                   'add to cart', 'remove to cart', 'place order'];

    foreach ($ssLogTypes as $ssI => $ssType) {
        \App\Models\ActivityLog::create([
            'customer_id' => $ssTimelineCustomer->id,
            'log_type' => $ssType,
            'remark' => $ssRemark,
            'store_id' => $store->id,
            'created_at' => now()->subDays(7 - $ssI),
            'updated_at' => now()->subDays(7 - $ssI),
        ]);
    }
}

echo "seeded: merchant={$merchant->id} store={$store->id}"
    . " categories=" . \App\Models\Category::where("store_id", $store->id)->count()
    . " tags=" . \App\Models\Tag::where("store_id", $store->id)->count()
    . " products=" . Product::where('store_id', $store->id)->count()
   . " orders=" . Order::where('store_id', $store->id)->count()
   . " refunds=" . \App\Models\OrderRefund::where('store_id', $store->id)->count()
   . " billing=" . DB::table('order_billing_details')->count()
   . " notes=" . \App\Models\OrderNote::where('store_id', $store->id)->count()
   . " attrs=" . \App\Models\ProductAttribute::where('store_id', $store->id)->count()
   . " attrOptions=" . \App\Models\ProductAttributeOption::where('store_id', $store->id)->count()
   . " variants=" . \App\Models\ProductVariant::where('store_id', $store->id)->count()
   . " images=" . \App\Models\ProductImage::where('store_id', $store->id)->count() . "\n";

/*
 * ONE PLATFORM COUPON, SO THE OPERATOR'S EDIT DIALOG EXISTS AT ALL.
 * =================================================================================================
 *
 * GAP-179 slice 3. `plan_coupons` was EMPTY on this fixture, so `/plan-coupon`'s grid had no rows,
 * no `action.blade.php` ever rendered, and therefore no `data-ajax-popup` trigger for
 * `plan-coupon.edit` existed on any page. The live contrast harness can only open a Tier C
 * fragment by clicking its trigger on the parent screen, so `plan-coupon/edit.blade.php` was
 * UNMEASURABLE rather than clean -- and it carried the 2.58:1 primary button slice 1 existed to
 * close, plus the same 3.07:1 `btn-outline-primary` as its create twin.
 *
 * That is the slice-2 finding again: `plans/edit.blade.php` was missed the same way. A missing
 * FIXTURE ROW and a missing SURFACE LIST ENTRY hide a defect identically, and neither shows up as
 * a failure.
 *
 * Written through Eloquent, not `DB::table()`: `PlanCoupon` is `Cachable`, and a raw insert leaves
 * every Eloquent read -- route-model binding included -- serving the pre-write state.
 * Invented data; no real customer or merchant value appears here.
 */
if (\App\Models\PlanCoupon::count() === 0) {
    \App\Models\PlanCoupon::create([
        'name' => 'P2 Dev Launch Coupon',
        'code' => 'P2DEVLAUNCH',
        'discount' => 10.00,
        'limit' => '25',
        'description' => 'Dev fixture only. Makes /plan-coupon render a row so the edit dialog has a trigger.',
    ]);
    echo "seeded: plan_coupons=1 (so plan-coupon/edit.blade.php is reachable as a Tier C surface)\n";
}

/*
 * ONE COUPON REDEMPTION, SO THE OPERATOR'S COUPON-DETAIL GRID IS NOT EMPTY.
 * =================================================================================================
 *
 * GAP-179 slice 3, and this row is the SECOND half of a finding whose first half was the coupon
 * above. With `plan_user_coupons` empty, `/plan-coupon/{id}` rendered its grid with no data row --
 * so the "Order ID" column's cell was never built, and `PlanCouponDetailDataTable`'s raw-HTML
 * `<div class="btn btn-primary btn-sm">` wrapper around the order reference measured as NOTHING.
 * With one row it measures 2.58:1 in dark, which is the named defect slice 1 existed to close.
 *
 * An empty grid hides a cell defect exactly as an absent surface hides a screen, and neither
 * reads as a failure. It also hid a capability question: the Bulk Delete button and its row
 * checkbox are both rendered by the shared helpers, so the destructive control is only really
 * observable once a selectable row exists.
 *
 * Eloquent, not `DB::table()`: `PlanUserCoupon` is `Cachable`. Invented data; `user_id` is the
 * fixture merchant and `order` is a made-up reference.
 */
if (\App\Models\PlanUserCoupon::count() === 0 && \App\Models\PlanCoupon::count() > 0) {
    \App\Models\PlanUserCoupon::create([
        'user_id' => $merchant->id,
        'coupon_id' => \App\Models\PlanCoupon::first()->id,
        'order' => 'P2DEV-ORD-1',
    ]);
    echo "seeded: plan_user_coupons=1 (so the coupon-detail grid renders a data row)\n";
}

/*
 * ROWS FOR THE THREE OPERATOR QUEUES, SO THEY ARE MEASURABLE RATHER THAN MERELY REACHABLE.
 * =================================================================================================
 *
 * NAV-004. `platform/verification`, `platform/approvals` and `platform/incidents` all render an
 * EMPTY STATE with no rows -- a sentence and nothing else. Measured on this fixture before these
 * rows existed: the verification queue and the incident log each reported ZERO contrast findings
 * across every combination, and that figure was about an empty-state paragraph, not about the
 * table, the status pills, the row actions or the decision forms that are the whole of what an
 * operator looks at.
 *
 * THAT IS THE SLICE-3 FINDING AGAIN, in a third place. `/plan-coupon/{id}` was "clean" because
 * `plan_coupons` was empty, so no trigger rendered anywhere and the 2.58:1 button the slice
 * existed to close could not be seen. An EMPTY GRID and an ABSENT SURFACE hide a defect
 * identically, and neither reads as a failure. The note above the coupon rows says exactly this;
 * these three are the same lesson applied before the measurement rather than after it.
 *
 * WRITTEN THROUGH THE REAL WRITER WHERE ONE EXISTS. `PlatformIncidentLog::open()` mints the
 * reference, sets the opening status and writes the first history event, so a hand-built incident
 * row would be a shape the product cannot produce -- and the show screen reads that history. The
 * other two have no host writer that can run outside a request, so they are `forceFill`ed with the
 * columns their tables declare NOT NULL.
 *
 * ALL VALUES INVENTED. No real merchant, customer or document appears here, and the KYC document
 * row deliberately names a file that does not exist on any disk: the queue screen lists metadata
 * and links to the download, and a dev fixture must not put a plausible identity paper on disk.
 * `KycVerification`, `KycDocument`, `OperatorActionApproval` and `PlatformIncident` are among the
 * models that are NOT `Cachable`, so an Eloquent read sees these immediately either way.
 */
if (\App\Models\KycVerification::count() === 0) {
    $kyc = new \App\Models\KycVerification();
    $kyc->forceFill([
        'store_id' => $store->id,
        'authority' => \App\Services\Kyc\KycAuthority::STORE_SYRIA,
        'subject_type' => \App\Models\KycVerification::COMPANY,
        'status' => \App\Models\KycVerification::SUBMITTED,
        'submitted_at' => now()->subDays(2),
        'created_by' => $merchant->id,
    ])->save();

    $document = new \App\Models\KycDocument();
    $document->forceFill([
        'kyc_verification_id' => $kyc->id,
        'store_id' => $store->id,
        'authority' => \App\Services\Kyc\KycAuthority::STORE_SYRIA,
        'document_kind' => 'commercial_register',
        'disk' => 'local',
        'storage_name' => 'kyc/p2dev/not-a-real-file.pdf',
        'original_name' => 'commercial-register.pdf',
        'mime' => 'application/pdf',
        'size_bytes' => 48128,
        'sha256' => str_repeat('0', 64),
        'issued_on' => now()->subYear()->toDateString(),
        'status' => \App\Models\KycDocument::PENDING,
        'uploaded_by' => $merchant->id,
    ])->save();

    echo "seeded: kyc_verifications=1 kyc_documents=1 (so platform/verification renders a row)\n";
}

/*
 * A SECOND PLATFORM OPERATOR, BECAUSE THE TWO-PERSON APPROVAL FEATURE CANNOT BE SEEN WITH ONE.
 * =================================================================================================
 *
 * `platform/approvals` renders ONE of two branches per row, chosen by `requested_by === auth()->id()`:
 * the requester sees the sentence "You requested this. A different operator must approve it.", and
 * anybody else sees the `Approve and perform` button. With a single operator in the fixture, every
 * row is the viewer's own, so THE PRIMARY ACTION ON THE SCREEN NEVER RENDERS AT ALL -- measured
 * 2026-11-27: the four-combination harness reported `/platform/approvals` with zero failing
 * controls, and the moment the row's requester was changed to another user the same run reported
 * `button.btn.btn-sm.btn-primary` "Approve and perform" at 2.58:1 in dark. The screen was
 * UNMEASURABLE, not clean, which is the slice-3 coupon finding a fourth time.
 *
 * AND A ROW REQUESTED BY A NON-OPERATOR WOULD NOT HAVE DONE. The writer records the requesting
 * OPERATOR's id, so pointing `requested_by` at the merchant would be a shape the product cannot
 * produce -- a fixture that lies about the data is worse than one that is thin. Two operators is
 * what the feature requires to work at all: its own screen says "distinct platform operators are
 * required".
 *
 * IT IS A NEW ROW IN `users` AND THAT IS VISIBLE TO OTHER HARNESSES. `/users` and `/stores` show
 * one more row than they did; nothing in the PHPUnit suites reads this fixture (they run on
 * `:memory:`), so the effect is on the committed capture logs under
 * `docs/development/phase-6/evidence/`, which should be retaken rather than assumed.
 *
 * Invented, and deliberately NOT granted the production `super admin` role: this account exists to
 * be a NAME on a request, never to sign in. `tests/Support/bin/grant-dev-operator-role.php` grants
 * that role to `operator@example.test` alone and is unchanged.
 */
$secondOperator = User::firstOrCreate(['email' => 'operator.two@example.test'], [
    'name' => 'Second Platform Operator',
    'type' => 'super admin',
    'password' => Hash::make('password'),
    'language' => 'en',
    'created_by' => null,
    'is_active' => 1,
    'email_verified_at' => now(),
]);

if (\App\Models\OperatorActionApproval::count() === 0) {
    /*
     * TWO ROWS, ONE PER BRANCH, so both halves of the screen are on the page at once: the pending
     * request somebody else made (which renders `Approve and perform`) and the pending request the
     * viewing operator made (which renders the refusal sentence instead). A fixture that renders
     * one branch measures half a screen.
     */
    foreach ([
        ['store.delete', $secondOperator->id, 'p2dev-store-delete-'],
        ['user.delete', $op->id, 'p2dev-user-delete-'],
    ] as [$action, $requestedBy, $saltPrefix]) {
        $approval = new \App\Models\OperatorActionApproval();
        $approval->forceFill([
            'action' => $action,
            'payload' => ['store_id' => $store->id],
            'fingerprint' => hash('sha256', $saltPrefix . $store->id),
            'state' => \App\Models\OperatorActionApproval::STATE_PENDING,
            'requested_by' => $requestedBy,
        ])->save();
    }

    echo "seeded: operator_action_approvals=2 (one per branch of platform/approvals)\n";
}

if (\App\Models\PlatformIncident::count() === 0) {
    $log = app(\App\Services\PlatformIncidentLog::class);

    $incident = $log->open(
        'Queue worker stopped consuming the default queue',
        \App\Support\Operations\IncidentSeverity::MAJOR,
        'Dev fixture only. Invented incident so the log, its status pills and its history render.',
        \Carbon\CarbonImmutable::now()->subHours(6),
        $op->id,
    );

    $log->note($incident, 'Dev fixture note, so the history block is not empty.', $op->id);

    echo "seeded: platform_incidents=1 (+history, so platform/incidents renders a row)\n";
}

/**
 * `SUPPORT-004` — THREE LIVE, CONSENTED SUPPORT-ACCESS GRANTS, ONE PER SERVED SCOPE.
 * =================================================================================================
 *
 * THE SCOPED SUPPORT CONSOLE CANNOT BE SEEN WITHOUT ONE, AND NEITHER CAN THE QUEUE'S CARDS. This is
 * the `platform/approvals` finding again, which this file already records two blocks above: a
 * screen whose primary content renders only for a row that the fixture does not have is
 * UNMEASURABLE rather than clean. `/platform/support-access` has been on the contrast harness's
 * TIER_A since `SUPPORT-004` (b) shipped and the fixture had no grant at all, so every run measured
 * its three empty states and none of its cards, badges or controls.
 *
 * NARROW SCOPES AND NOT `full`, which is the point of the surface they exist to render:
 * `SupportAccessScope::covers()` makes `full` satisfy every request, so ONE `full` grant would open
 * all three slices with one row — and it would also be the one scope that authorises impersonation,
 * which is not what this fixture is for. Three narrow grants render the feature as the requirement
 * describes it, and a `full` grant would render a shortcut.
 *
 * SEEDED THROUGH THE REAL WRITERS, never `forceFill`. `SupportAccessGrants::request()` derives
 * `merchant_id` from the store's own owner and refuses a grantee who is not a platform operator;
 * `::consent()` refuses anybody but that merchant and writes the two columns the model deliberately
 * omits from `$fillable`. A fixture assembled by hand could produce a row the product cannot, which
 * is worse than a thin fixture — the note on the second operator above says so in those words.
 *
 * THE IDS ARE 1, 2 AND 3 ON A FRESH FIXTURE and the contrast harness's TIER_A names them, the same
 * assumption `/plan-coupon/1` and `/platform/incidents/1` already make. They are echoed below so a
 * run against a dirty database can see they are not what the list says.
 *
 * THE WINDOW IS RELATIVE (`now + ceiling`), so the grants are live whenever the fixture is seeded
 * and dead some time after. That is the mechanism working: `SupportAccessGate::grantIsActive()`
 * re-asks expiry on every hit, so a stale fixture renders the console's empty state rather than a
 * page the product would refuse. Re-seed before measuring.
 */
if (\App\Models\SupportAccessGrant::count() === 0) {
    $grantIds = [];

    foreach ([
        [\App\Support\SupportAccess\SupportAccessScope::ORDERS,
            'Dev fixture only. Invented request so the orders slice of the support console renders.'],
        [\App\Support\SupportAccess\SupportAccessScope::CATALOGUE,
            'Dev fixture only. Invented request so the products slice of the support console renders.'],
        [\App\Support\SupportAccess\SupportAccessScope::CUSTOMERS,
            'Dev fixture only. Invented request so the customers slice of the support console renders.'],
    ] as [$scope, $reason]) {
        $grant = \App\Support\SupportAccess\SupportAccessGrants::request(
            $op,
            (int) $store->id,
            \App\Support\SupportAccess\AccessKind::SUPPORT,
            $scope,
            $reason,
            \App\Support\SupportAccess\AccessKind::maxDurationMinutes(
                \App\Support\SupportAccess\AccessKind::SUPPORT
            ),
            $op,
        );

        \App\Support\SupportAccess\SupportAccessGrants::consent($grant, $merchant);

        $grantIds[$scope] = (int) $grant->id;
    }

    echo "seeded: support_access_grants=3, consented and live (orders="
        . $grantIds[\App\Support\SupportAccess\SupportAccessScope::ORDERS]
        . " catalogue=" . $grantIds[\App\Support\SupportAccess\SupportAccessScope::CATALOGUE]
        . " customers=" . $grantIds[\App\Support\SupportAccess\SupportAccessScope::CUSTOMERS]
        . "), so platform/support-console and the queue's cards render\n";
}

/**
 * `P06-06` — TWO HOST CLAIMS AND ONE RECORDED RELEASE, so `/platform/host-claims` renders its
 * register rather than two empty states.
 * =================================================================================================
 *
 * THE SAME FINDING AS `platform/approvals`, `plan-coupon/edit` AND THE SUPPORT GRANTS ABOVE, which
 * this file now records for the fourth time: a screen whose primary content renders only for a row
 * the fixture does not have is UNMEASURABLE, not clean. `/platform/host-claims` has been on the
 * contrast harness's TIER_A since `P01-LEDGER-SEC-32` shipped, and every run of it measured an
 * empty claims table, an empty trail, and none of the five badge tones, the `dir="ltr"` host runs
 * or the stacked-table treatment that carry this screen's colour.
 *
 * ONE CLAIM LIVE AND ONE HELD BUT SWITCHED OFF, deliberately: those are the two states the
 * "Serving" column distinguishes, and a fixture with only the first renders one badge and hides the
 * other. `enable_domain` is the flag `HostClaims::row()` requires for a claim to count as live, so
 * the second store's claim is saved with the flag absent — which is exactly what a merchant who
 * saved a domain and then switched it off leaves behind.
 *
 * INVENTED HOSTS. `acme-dev.example` and `fixture.example` are in the IANA-reserved `example` TLD
 * and resolve nowhere; no real customer domain is in this repository.
 *
 * THE TRAIL ROW IS WRITTEN AS AN `AuditLog`, which is what `SuperAdminHostClaimsController::index`
 * reads, and with the key shape the view prints (`old_values.host`,
 * `old_values.previous_holder_store_name`, `new_values.new_holder`, `new_values.reason`). It is NOT
 * put through `HostClaimRelease::release()`: that writer would have to TAKE a claim away to record
 * one, so using it would delete the very rows seeded above. A fixture that cannot be assembled by
 * the real writer is stated as such rather than left looking like product output.
 */
if (DB::table('settings')->whereIn('name', ['domains', 'subdomain'])->whereNotNull('store_id')->count() === 0) {
    $claimStoreId = (int) $store->id;

    DB::table('settings')->insert([
        ['name' => 'domains', 'value' => 'acme-dev.example', 'store_id' => $claimStoreId,
            'created_by' => $op->id, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'enable_domain', 'value' => 'on', 'store_id' => $claimStoreId,
            'created_by' => $op->id, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'subdomain', 'value' => 'fixture.example', 'store_id' => $claimStoreId,
            'created_by' => $op->id, 'created_at' => now(), 'updated_at' => now()],
    ]);

    \App\Models\AuditLog::create([
        'action' => \App\Services\HostClaimRelease::ACTION_RELEASED,
        'auditable_type' => 'setting',
        'auditable_id' => 0,
        'user_id' => $op->id,
        'old_values' => [
            'host' => 'old-dev.example',
            'name' => 'domains',
            'previous_holder_store_id' => $claimStoreId,
            'previous_holder_store_name' => (string) $store->name,
        ],
        'new_values' => [
            'new_holder' => null,
            'reason' => 'Dev fixture only. Invented release so the trail table renders a row.',
        ],
    ]);

    echo "seeded: host claims=2 (one live, one switched off) + 1 release in the trail, so "
        . "platform/host-claims renders its register\n";
}
