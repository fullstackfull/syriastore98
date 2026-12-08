<?php
/**
 * The two rows `check-category-parent-options-live.cjs` and `check-client-server-agreement-live.cjs`
 * need, and that `database/seed-p2dev.php` does not create. Idempotent.
 *
 * THE SECOND NAME WAS `check-coupon-spend-guard-live.cjs` UNTIL 2026-12-03, AND NO SUCH FILE HAS
 * EVER EXISTED -- the coupon guard's live check lives inside `check-client-server-agreement-live.cjs`.
 * Four first-party files cited the phantom; all four were corrected on 2026-12-03. A citation to a
 * tool that is not there reads as evidence and is not, and this one was load-bearing: a reader
 * seeding these fixtures would have gone looking for the harness they are for.
 *
 *   1. A GRANDCHILD CATEGORY. The seed has `Textiles` (root) and `Scarves & Shawls` (its child),
 *      so "the self and its direct children" and "the self and its whole subtree" would be the
 *      SAME SET on this instance -- a harness run against it could not tell GAP-524's fix from a
 *      fix that disabled only direct children. A third level is what makes the transitive rule
 *      observable.
 *   2. A FLAT COUPON, so `coupon/edit` is reachable at all. The seed creates none, and the edit
 *      form is half of GAP-525: its guard was a separate copy of the create form's.
 *
 *      Its `maximum_spend` is deliberately a POSITIVE number and not zero. Owner ruling `J181`
 *      (2026-12-03) settled that a stored zero is never an unlimited ceiling, so a coupon seeded
 *      with zero would be refused on the shopper side and would make the live harness's spend
 *      rows measure the refusal instead of the rule. A fixture must not encode the ambiguous
 *      state the ruling exists to end.
 *
 * `store_id` is FORCE-FILLED on the coupon: `Coupon::$fillable` omits it (and both spend
 * columns), so a mass-assigned fixture lands with `store_id = null`, which
 * `couponIsOutsideCurrentStore()` reads as ANOTHER STORE'S and refuses with 302. Measured while
 * writing the Feature test; recorded here so the next fixture does not rediscover it.
 *
 * usage: php seed-gap524-gap525-fixtures.php <storeId>
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$self, $storeId] = array_pad($argv, 2, null);

if (! $storeId) {
    fwrite(STDERR, "usage: seed-gap524-gap525-fixtures.php <storeId>\n");
    exit(2);
}

$storeId = (int) $storeId;

$child = \App\Models\Category::withoutGlobalScopes()
    ->where('store_id', $storeId)->where('parent_id', '>', 0)->orderBy('id')->first();

if (! $child) {
    fwrite(STDERR, "NOT SEEDED: store {$storeId} has no child category to hang a grandchild from\n");
    exit(3);
}

$grandchild = \App\Models\Category::withoutGlobalScopes()
    ->where('store_id', $storeId)->where('parent_id', $child->id)->first();

if (! $grandchild) {
    $grandchild = new \App\Models\Category();
    $grandchild->forceFill([
        'name' => 'Silk Scarves',
        'slug' => 'collections/silk-scarves',
        'parent_id' => $child->id,
        'trending' => 0,
        'status' => 1,
        'store_id' => $storeId,
    ])->save();
}

$coupon = \App\Models\Coupon::withoutGlobalScopes()
    ->where('store_id', $storeId)->where('coupon_code', 'GAP525FLAT')->first();

if (! $coupon) {
    $coupon = new \App\Models\Coupon();
    $coupon->forceFill([
        'coupon_name' => 'Winter flat discount',
        'coupon_code' => 'GAP525FLAT',
        'coupon_type' => 'flat',
        'discount_amount' => 5,
        'minimum_spend' => 50,
        'maximum_spend' => 500,
        'coupon_limit' => 100,
        'coupon_limit_user' => 1,
        'coupon_expiry_date' => '2030-01-01',
        'status' => 1,
        'sale_items' => 0,
        'free_shipping_coupon' => 0,
        'store_id' => $storeId,
    ])->save();
}

/*
 * THE TWO COUPON RIGHTS THE PREVIEW PRINCIPAL DOES NOT HOLD.
 *
 * `seed-p2dev.php`'s `p2dev-owner` role carries `Manage Coupon` but NOT `Create Coupon` or
 * `Edit Coupon` (measured: `isAbleTo` answers no for both), so `coupon/index.blade.php`'s
 * `@permission('Create Coupon')` hid the trigger and both coupon forms 302'd -- and the harness
 * reported "no visible modal trigger", which reads as a missing button rather than a missing right.
 *
 * GRANTING A RIGHT IN A PREVIEW FIXTURE IS A KNOWN HAZARD IN THIS PROJECT (ledger F42: a preview
 * harness granted a permission production does not, and the screenshots were of a surface no
 * merchant sees). It is sound HERE and the distinction is worth stating: a merchant who manages
 * coupons holds these two in production, the harness ASSERTS it holds them rather than assuming,
 * and WHO may reach these forms is decided by `CouponOperatorRightsTest` / `CouponTenancyTest` /
 * `AdminApiCouponWritePermissionTest` in the suite -- never by this instance.
 */
$role = \App\Models\Role::where('name', 'p2dev-owner')->first();
$granted = [];

if ($role) {
    foreach (['Create Coupon', 'Edit Coupon'] as $name) {
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => $name, 'description' => $name]
        );

        if (! \Illuminate\Support\Facades\DB::table('permission_role')
            ->where('permission_id', $permission->id)->where('role_id', $role->id)->exists()) {
            \Illuminate\Support\Facades\DB::table('permission_role')
                ->insert(['permission_id' => $permission->id, 'role_id' => $role->id]);
            $granted[] = $name;
        }
    }
}

\Illuminate\Support\Facades\Cache::flush();

printf(
    "store=%d root=%d child=%d grandchild=%d coupon=%d granted=%s\n",
    $storeId, (int) $child->parent_id, (int) $child->id, (int) $grandchild->id, (int) $coupon->id,
    $granted === [] ? '(already held)' : implode('+', $granted)
);
