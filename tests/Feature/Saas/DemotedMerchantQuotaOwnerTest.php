<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\Store;
use App\Models\User;
use App\Support\Saas\QuotaOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P1-SEC-64b (f), ROW 2 -- WHOSE PLAN AND WHOSE STORAGE COUNTER A DEMOTED MERCHANT USES.
 *
 * The class is `User::creatorId()`: it returns `created_by` for any row whose `type` is not
 * `admin`/`super admin`, and every merchant's `created_by` is the platform operator. The product
 * supports a merchant changing their own `type` to a role name they created, so a merchant can move
 * their own `creatorId()` onto the operator. The queue's §f table records the consequence for the
 * SaaS quota: "an operator-rooted uploader mutates the operator's own storage counter and applies
 * the operator's plan", graded MEDIUM with the web surface NOT refuted.
 *
 * BOTH HALVES MEET IN ONE REQUEST, which is why this is driven through `POST /product` rather than
 * through the policy:
 *
 *   the allowance  `ProductController::store()` reads `$creator = User::find($user->creatorId())`
 *                  and then `Plan::find($creator->plan_id)`, comparing `$plan->max_products`
 *                  against `$user->countProducts()`. The COUNT resolves its owner the same way
 *                  (`PlanEntitlements::tenantRoot()`), so a demoted merchant is measured as the
 *                  operator -- zero products in their store -- against the operator's cap.
 *   the counter    `Utility::updateStorageLimit(Auth::user()->creatorId(), $bytes)` both reads the
 *                  presented account's `plans.storage_limit` and increments that account's
 *                  `users.storage_limit`, which holds CONSUMED mebibytes.
 *
 * WHAT IS AND IS NOT AT STAKE. No row crosses a tenant boundary: the product is still written into
 * the merchant's own store. What crosses is the COMMERCIAL boundary -- a paid allowance and a
 * consumed-storage figure that the operator's own account carries. That is the severity the queue
 * gives it, and this file does not inflate it.
 */
final class DemotedMerchantQuotaOwnerTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    #[Test]
    public function test_a_demoted_merchant_does_not_inherit_the_operators_product_allowance(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        [$operator, $merchant, $store] = $this->operatorAndCappedMerchant();

        // The merchant is AT their cap: one product, `max_products` = 1.
        $category = $this->categoryIn($store);
        $this->seedProduct($store, $merchant, $category);

        // `actingAs` FIRST, and it is load-bearing: `countProducts()` resolves the store through
        // `getCurrentStore()`, which reads the AUTHENTICATED user's `current_store`, so from a test
        // body with nobody signed in it counts `store_id = null`, matches nothing and answers 0 --
        // the same shape CLAUDE.md records for `module_is_active()`. A premise asserted that way
        // would have read "not at the cap" about a merchant who is.
        $this->actingAs(User::find($merchant->id));

        $this->assertSame(1, (int) User::find($merchant->id)->countProducts(),
            'PREMISE: the merchant must be at their cap before the demotion, or the refusal below '
            . 'is the ordinary "under the limit" admission and measures nothing.');

        $this->demote($merchant);
        $actor = User::find($merchant->id);

        $this->assertSame((int) $operator->id, (int) $actor->creatorId(),
            'PREMISE: the demotion must move `creatorId()` onto the operator.');

        $before = DB::table('products')->count();

        $this->actingAs($actor)->post(route('product.store'), $this->productPayload($category));

        $this->assertSame($before, DB::table('products')->count(),
            'A merchant who demoted their own `type` CREATED A PRODUCT PAST THEIR PLAN CAP: '
            . '`creatorId()` resolved the platform operator, so the door compared the operator\'s '
            . '`max_products` against the operator\'s product count in this store (zero).');
    }

    #[Test]
    public function test_a_demoted_merchants_upload_is_not_charged_to_the_operators_storage(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        [$operator, $merchant, $store] = $this->operatorAndCappedMerchant(maxProducts: 50);

        $category = $this->categoryIn($store);
        $this->demote($merchant);
        $actor = User::find($merchant->id);

        $operatorBefore = (float) User::find($operator->id)->storage_limit;
        $merchantBefore = (float) User::find($merchant->id)->storage_limit;

        $this->actingAs($actor)->post(route('product.store'), $this->productPayload($category));

        $operatorAfter = (float) User::find($operator->id)->storage_limit;
        $merchantAfter = (float) User::find($merchant->id)->storage_limit;

        $this->assertSame($operatorBefore, $operatorAfter,
            'A demoted merchant\'s upload was charged to the PLATFORM OPERATOR\'s consumed-storage '
            . 'figure (' . $operatorBefore . ' -> ' . $operatorAfter . '). `users.storage_limit` is '
            . 'what the operator\'s own plan is measured against.');

        $this->assertGreaterThan($merchantBefore, $merchantAfter,
            'And their own consumed figure never moved, so their storage allowance is unbounded in '
            . 'practice: every upload is charged to someone else.');
    }

    /**
     * CONTROL -- AN UNDEMOTED MERCHANT IS STILL REFUSED AT THEIR OWN CAP, so the case above is
     * about WHOSE cap and not about whether a cap is enforced at all.
     */
    #[Test]
    public function test_the_control_an_undemoted_merchant_is_refused_at_their_own_cap(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        [, $merchant, $store] = $this->operatorAndCappedMerchant();

        $category = $this->categoryIn($store);
        $this->seedProduct($store, $merchant, $category);

        $before = DB::table('products')->count();

        $this->actingAs(User::find($merchant->id))->post(route('product.store'), $this->productPayload($category));

        $this->assertSame($before, DB::table('products')->count(),
            'CONTROL: the plan cap is not enforced for an ordinary merchant either, so neither '
            . 'case above measures the remedy.');
    }

    /**
     * CONTROL -- AND A MERCHANT UNDER THEIR CAP STILL CREATES A PRODUCT, which is the half that
     * says the remedy is a narrowing and not a lockout. Their upload is charged to THEM.
     */
    #[Test]
    public function test_the_control_a_merchant_under_their_cap_still_creates_a_product(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        [$operator, $merchant, $store] = $this->operatorAndCappedMerchant(maxProducts: 50);

        $category = $this->categoryIn($store);
        $before = DB::table('products')->count();
        $merchantBefore = (float) User::find($merchant->id)->storage_limit;
        $operatorBefore = (float) User::find($operator->id)->storage_limit;

        $this->actingAs(User::find($merchant->id))->post(route('product.store'), $this->productPayload($category));

        $this->assertSame($before + 1, DB::table('products')->count(),
            'CONTROL: an ordinary merchant under their plan cap can no longer create a product.');
        $this->assertGreaterThan($merchantBefore, (float) User::find($merchant->id)->storage_limit,
            'CONTROL: and the upload must be charged to their own consumed-storage figure.');
        $this->assertSame($operatorBefore, (float) User::find($operator->id)->storage_limit,
            'CONTROL: never to the operator\'s.');
    }

    /**
     * CONTROL -- A STAFF MEMBER STILL TAKES THEIR MERCHANT'S PLAN AND COUNTER, which is the
     * delegation the whole `creatorId()` reading exists for and the thing a blunt actor-bound
     * remedy would break.
     */
    #[Test]
    public function test_the_control_staff_still_take_their_merchants_allowance(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        [$operator, $merchant, $store] = $this->operatorAndCappedMerchant();

        $category = $this->categoryIn($store);
        $this->seedProduct($store, $merchant, $category);

        $staff = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);
        $this->grantPermission(User::find($staff->id), 'Create Product');

        $before = DB::table('products')->count();

        $this->actingAs(User::find($staff->id))->post(route('product.store'), $this->productPayload($category));

        $this->assertSame($before, DB::table('products')->count(),
            'CONTROL: a staff member no longer takes their MERCHANT\'s cap -- either they were '
            . 'handed the operator\'s, or they were bounded to their own empty allowance.');
    }

    /**
     * THE LOCKOUT CONTROL, AND IT IS THE REASON THE RESOLVER TESTS THE OPERATOR FIRST.
     *
     * `UserPolicy::merchantTenantRoot()` is NULL for a `super admin` -- it requires the tenant root
     * to be a type-`admin` row -- so substituting it blindly for `creatorId()` would have answered
     * "no owner" for the platform operator and taken away their own allowance and their own
     * consumed-storage figure. `QuotaOwner::forActor()` admits the operator before it asks that
     * question, which is the order ten shipped sinks use.
     */
    #[Test]
    public function test_the_control_the_operator_keeps_their_own_quota(): void
    {
        $unlimited = $this->plan('Operator unlimited', -1, -1);
        $operator = $this->makePlatformAdmin(['id' => 1, 'plan_id' => $unlimited->id, 'storage_limit' => 0]);

        $this->assertSame((int) $operator->id, (int) QuotaOwner::forActor(User::find($operator->id))?->getKey(),
            'CONTROL: the platform operator no longer owns their own quota, so the resolver has '
            . 'locked them out of the allowance they pay nothing for but still consume.');

        $this->assertSame(1, (int) QuotaOwner::forPresentedId(1),
            'CONTROL: and an operator ACTING keeps the operator id they presented.');
    }

    /**
     * THE PRESENTED-ID REWRITE FIRES FOR ONE SHAPE ONLY, asserted in both directions, because a
     * resolver that rewrote an ordinary owner id would move real merchants' usage onto other rows.
     */
    #[Test]
    public function test_the_presented_id_is_returned_unchanged_for_every_ordinary_owner(): void
    {
        $this->makePlatformAdmin(['id' => 1]);
        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);

        // 1. NOBODY ACTING -- the console, a queue job, a storefront request with no panel session.
        $this->assertSame(1, (int) QuotaOwner::forPresentedId(1),
            'With no `web` principal the operator id must be left exactly as presented.');

        // 2. AN ORDINARY OWNER ID, whoever is acting. Nothing normal reaches the rewrite at all.
        $this->actingAs(User::find($staff->id));
        $this->assertSame((int) $merchant->id, (int) QuotaOwner::forPresentedId($merchant->id),
            'A merchant id was rewritten: the rewrite must fire only when the OPERATOR\'s id is '
            . 'presented, or ordinary usage moves between accounts.');

        // 3. AND A MERCHANT'S STAFF STILL RESOLVE TO THEIR MERCHANT, which is the delegation.
        $this->assertSame((int) $merchant->id, (int) QuotaOwner::forActor(User::find($staff->id))?->getKey(),
            'CONTROL: a staff member no longer resolves to their merchant, so delegated usage is '
            . 'charged to an account with no plan.');

        // 4. THE ONE SHAPE THAT DOES FIRE: a non-operator panel principal presenting the operator.
        $demoted = User::find($merchant->id);
        $this->demote($demoted);
        $this->actingAs(User::find($merchant->id));

        $this->assertSame((int) $merchant->id, (int) QuotaOwner::forPresentedId(1),
            'A self-demoted merchant presenting the operator\'s id must be charged to their own '
            . 'account.');
    }

    // ---- fixtures -----------------------------------------------------------------------------

    /**
     * The platform operator on an UNLIMITED plan, and a merchant capped at `maxProducts`.
     *
     * `max_products = -1` on the operator's plan is the shape that makes the exposure visible: the
     * door admits unconditionally on `-1`, so a demoted merchant resolving the operator inherits an
     * unlimited catalogue. The storage caps are `-1` for the same reason -- this file is about WHOSE
     * figure moves, and a storage refusal on either account would hide that.
     *
     * @return array{0: User, 1: User, 2: Store}
     */
    private function operatorAndCappedMerchant(int $maxProducts = 1): array
    {
        $unlimited = $this->plan('Operator unlimited', -1, -1);
        $capped = $this->plan('Merchant capped', $maxProducts, -1);

        $operator = $this->makePlatformAdmin(['id' => 1, 'plan_id' => $unlimited->id, 'storage_limit' => 0]);

        [$merchant, $store] = $this->makeTenant();
        $merchant->plan_id = $capped->id;
        $merchant->storage_limit = 0;
        $merchant->save();

        $this->grantPermission(User::find($merchant->id), 'Create Product');

        return [$operator, User::find($merchant->id), $store];
    }

    private function plan(string $name, int $maxProducts, int $storage): Plan
    {
        return Plan::create([
            'name' => $name . ' ' . $this->uniqueFixtureRef(),
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => -1,
            'max_products' => $maxProducts,
            'max_users' => -1,
            'storage_limit' => $storage,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    /** `categories` has NO `created_by` column -- read off the live schema. */
    private function categoryIn(Store $store): int
    {
        return (int) \App\Models\Category::forceCreate([
            'name' => 'Cat ' . $this->uniqueFixtureRef(),
            'slug' => 'cat-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id,
        ])->id;
    }

    /**
     * A product that counts against the merchant's quota the way `User::countProducts()` counts:
     * `created_by` = the tenant root, `store_id` = the store.
     */
    private function seedProduct(Store $store, User $merchant, int $categoryId): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'Seeded ' . $this->uniqueFixtureRef(),
            'slug' => 'seeded-' . $this->uniqueFixtureRef(),
            'category_id' => $categoryId,
            'track_stock' => 0,
            'created_by' => $merchant->creatorId(),
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function productPayload(int $categoryId): array
    {
        return [
            'name' => 'Quota probe ' . $this->uniqueFixtureRef(),
            'category_id' => $categoryId,
            'status' => 1,
            'variant_product' => 0,
            'price' => 10,
            'sale_price' => 0,
            'cost_price' => 5,
            'trending' => 0,
            'track_stock' => 1,
            'product_stock' => 7,
            'stock_status' => 'in_stock',
            'low_stock_threshold' => 0,
            'cover_image' => \Illuminate\Http\UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [\Illuminate\Http\UploadedFile::fake()->image('one.jpg')],
        ];
    }

    private function demote(User $user): void
    {
        $user->type = 'Shop Manager';
        $user->save();
        (new User)->flushCache();
    }
}
