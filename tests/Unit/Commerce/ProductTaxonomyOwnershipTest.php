<?php

namespace Tests\Unit\Commerce;

use App\Models\ProductBrand;
use App\Models\ProductLabel;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\ProductTaxonomyOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LANE N ITEM 3 — THE GUARD THAT DECIDES WHICH BRAND OR LABEL ID A PRODUCT WRITER MAY STORE.
 * =================================================================================================
 *
 * `tests/Feature/Security/ProductTaxonomyApiDoorTest` drives this through the real `addproduct`
 * door, which is where the refusal shape and the permission axis belong. This file measures the two
 * things that door cannot reach:
 *
 *   THE THREE-ANSWER CONTRACT. `null` (nothing posted), an `int` (owned), and `false` (refuse) are
 *   three different instructions to the caller, and `false` must not be confused with `null` by a
 *   `if (! $answer)` anywhere: `0` is not a valid id, so the distinction is only visible with `===`.
 *
 *   THE DEFAULT-DENY ON AN EMPTY TENANT SET. `DashboardController::tenantStoreIdsOf()` cannot hand
 *   this an empty array for a store the caller was vouched against — `stores.created_by` is NOT
 *   NULL with a foreign key to `users` (`2023_12_14_090259_create_stores_table`), so the set always
 *   holds at least the vouched store. That makes the branch unreachable through HTTP and leaves a
 *   surviving mutant there with no case of its own, which is exactly the shape a unit test is for:
 *   a guard whose job is to refuse must refuse when it knows nothing, and `ownedStoreIds()` really
 *   does answer `[]` for an unauthenticated caller.
 */
class ProductTaxonomyOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_nothing_posted_is_not_a_claim_on_a_brand(): void
    {
        $mine = $this->storeOfANewTenant();

        foreach ([null, '', 'null'] as $absent) {
            $this->assertNull(ProductTaxonomyOwnership::brandId($absent, [$mine]),
                var_export($absent, true) . ' was read as a claim on a brand rather than as "no brand"');
            $this->assertNull(ProductTaxonomyOwnership::labelId($absent, [$mine]));
        }
    }

    public function test_an_owned_id_comes_back_as_an_integer(): void
    {
        $mine = $this->storeOfANewTenant();
        $brand = $this->brand($mine);
        $label = $this->label($mine);

        $this->assertSame($brand, ProductTaxonomyOwnership::brandId($brand, [$mine]));
        $this->assertSame($label, ProductTaxonomyOwnership::labelId($label, [$mine]));

        /* A STRING ID IS THE ONLY SHAPE THE SHIPPED CLIENT CAN SEND on this door — its
           `addProduct()` takes `Map<String, String> fields` — and it must come back as the int the
           column holds, not as the string it arrived as. */
        $this->assertSame($brand, ProductTaxonomyOwnership::brandId((string) $brand, [$mine]));
    }

    public function test_another_tenants_id_and_an_id_that_exists_nowhere_are_both_refused(): void
    {
        $mine = $this->storeOfANewTenant();
        $theirs = $this->storeOfANewTenant();
        $foreign = $this->brand($theirs);

        $this->assertFalse(ProductTaxonomyOwnership::brandId($foreign, [$mine]),
            'a brand belonging to another tenant\'s store was vouched for a product in this one');

        $absent = (int) DB::table('product_brands')->max('id') + 1000;

        /* ONE ANSWER FOR BOTH, deliberately: a caller that could tell "somebody else's" from
           "nowhere" would have an existence oracle over every tenant's brand ids. */
        $this->assertFalse(ProductTaxonomyOwnership::brandId($absent, [$mine]));
    }

    public function test_a_second_store_of_the_same_tenant_is_vouched(): void
    {
        $owner = $this->merchant();
        $first = $this->storeOf($owner);
        $second = $this->storeOf($owner);
        $brand = $this->brand($second);

        /* The writers stamp `store_id = getCurrentStore()`, which need not be the store named in
           the request, so the set is the tenant's and crossing between a merchant's own stores is
           not a tenancy violation. */
        $this->assertSame($brand, ProductTaxonomyOwnership::brandId($brand, [$first, $second]));
    }

    public function test_a_value_that_is_not_cleanly_an_integer_is_refused(): void
    {
        $mine = $this->storeOfANewTenant();
        $brand = $this->brand($mine);

        foreach ([$brand . 'abc', '1.9', '0x1', 0, -1, ['a'], ['id' => 1], 1.5] as $hostile) {
            $this->assertFalse(ProductTaxonomyOwnership::brandId($hostile, [$mine]),
                var_export($hostile, true) . ' was accepted; `is_numeric` would accept some of '
                . 'these and MySQL coerces `\'5abc\'` to row 5 in a `WHERE id = ?` comparison');
        }
    }

    public function test_an_empty_tenant_set_vouches_for_nothing(): void
    {
        $mine = $this->storeOfANewTenant();
        $brand = $this->brand($mine);

        $this->assertFalse(ProductTaxonomyOwnership::brandId($brand, []),
            'a guard that knows no tenant vouched for a real brand id anyway');
        $this->assertFalse(ProductTaxonomyOwnership::labelId($this->label($mine), []));

        /* AND IT IS STILL "no brand" THAT PASSES, so an empty set refuses a claim without turning
           every create into a refusal. */
        $this->assertNull(ProductTaxonomyOwnership::brandId(null, []));
    }

    /**
     * THE PREMISE: NO GLOBAL SCOPE IS DOING ANY OF THIS.
     *
     * `ProductBrand` and `ProductLabel` are absent from `config/tenancy.php`'s `scoped_models`, so
     * `StoreScope::isActiveFor()` short-circuits and a bare `find()` reaches every tenant's rows —
     * which is why the predicate inside the guard is the only control. Asserted rather than
     * asserted-about, because `getGlobalScopes()` answers `[StoreScope]` for models that filter
     * nothing and so asks the wrong question.
     */
    public function test_the_premise_that_neither_model_is_scoped(): void
    {
        $scoped = config('tenancy.scoped_models', []);

        $this->assertNotContains(ProductBrand::class, $scoped);
        $this->assertNotContains(ProductLabel::class, $scoped);

        $foreign = $this->brand($this->storeOfANewTenant());

        $this->assertNotNull(ProductBrand::find($foreign),
            'the premise failed: a bare find() no longer reaches another store\'s brand, so the '
            . 'guard may be being credited for a scope\'s work');
    }

    /** A merchant: type `admin`, so they are the root of their own tenant. */
    private function merchant(): User
    {
        return User::factory()->create([
            'type' => 'admin',
            'created_by' => 1,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);
    }

    private function storeOf(User $owner): int
    {
        $ref = uniqid();

        return (int) Store::create([
            'name' => 'Store ' . $ref,
            'email' => 'store-' . $ref . '@example.test',
            'theme_id' => 'stylique',
            'slug' => 'store-' . $ref,
            'created_by' => $owner->id,
            'is_active' => 1,
        ])->id;
    }

    /** `product_brands.store_id` carries a foreign key to `stores`, so the row has to be real. */
    private function storeOfANewTenant(): int
    {
        return $this->storeOf($this->merchant());
    }

    private function brand(int $storeId): int
    {
        return (int) DB::table('product_brands')->insertGetId([
            'name' => 'B' . $storeId . '-' . uniqid(),
            'slug' => 'b' . $storeId . '-' . uniqid(),
            'status' => 1,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function label(int $storeId): int
    {
        return (int) DB::table('product_labels')->insertGetId([
            'name' => 'L' . $storeId . '-' . uniqid(),
            'slug' => 'l' . $storeId . '-' . uniqid(),
            'status' => 1,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
