<?php

namespace Tests\Feature\Merchant;

use App\Http\Controllers\ProductCollectionController;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\User;
use App\Services\ProductCollectionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PRD-006 — THE MERCHANT'S COLLECTIONS SCREEN, DRIVEN AT THE HANDLER.
 * =================================================================================================
 *
 * EVERY CASE CALLS THE HANDLER DIRECTLY and none goes through the router, which is the project
 * rule and not a shortcut: `routes/web.php` puts these behind `['auth','xss','setlocate',…]`, and
 * a middleware that answers before the handler makes a handler-level check invisible — the gate
 * whose HTTP tests were green while `PlanController::planDisable` admitted a `Customer` typed
 * `super admin` (`GAP-307`).
 *
 * AND EVERY REFUSAL IS KEYED ON ITS REASON, never on the status. A 302 is what this controller
 * gives for "permission denied", for "that collection is not yours", and for a successful write —
 * three opposite facts with one status code. The flash message is the only thing that tells them
 * apart.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TENANCY PREMISE THESE CASES REST ON
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` carries `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the scope
 * adds NO predicate for any principal — `Product::find($id)` reaches every tenant's catalogue.
 * `ProductCollection` and its two companions are new and deliberately not in that allowlist either.
 * So every predicate in this controller is written out by hand, and the cases below are what say
 * so: a planted foreign product id, a planted foreign category id, a posted `store_id`, and a
 * foreign collection id, each of which is a door somebody will otherwise leave open.
 *
 * ALL ASSERTIONS ABOUT WHAT IS IN THE TABLE GO THROUGH `DB::table()`, not through the model. A
 * read through `ProductCollection::find()` answers against whatever tenant is resolved, so an
 * "it is gone" assertion passes whether or not the write was refused.
 */
class ProductCollectionScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProductCollectionResolver::forget();
    }

    /** @return array{0: User, 1: int} the merchant and their store id */
    private function merchant(): array
    {
        [$user, $store] = $this->makeTenant();
        $this->grantPermission($user, 'Manage Products');
        $this->grantPermission($user, 'Create Product');
        $this->grantPermission($user, 'Edit Products');
        $this->grantPermission($user, 'Delete Products');

        return [$user->fresh(), (int) $store->id];
    }

    private function product(int $storeId, string $name): int
    {
        return (int) Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId,
            'store_id' => $storeId,
            'created_by' => 1,
            'price' => 10,
            'product_stock' => 3,
            'track_stock' => 1,
            'status' => 1,
        ])->id;
    }

    private function category(int $storeId, string $name): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId,
            'store_id' => $storeId,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function request(array $input): Request
    {
        $request = Request::create('/product-collection', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    private function flash($response): string
    {
        return (string) (session('error') ?? session('success') ?? '');
    }

    // ---------------------------------------------------------------------------------------------
    // The index
    // ---------------------------------------------------------------------------------------------

    public function test_the_list_holds_this_stores_collections_and_not_another_stores(): void
    {
        [$mine, $myStore] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        ProductCollection::forceCreate([
            'store_id' => $myStore, 'name' => 'Mine', 'slug' => 'mine', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);
        ProductCollection::forceCreate([
            'store_id' => $theirStore->id, 'name' => 'Theirs', 'slug' => 'theirs', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);

        $this->actingAs($mine);

        $view = (new ProductCollectionController)->index();
        $names = $view->getData()['collections']->pluck('name')->all();

        $this->assertSame(['Mine'], $names, 'the other tenant\'s collection must not be on this list');
    }

    /**
     * THE PLATFORM OPERATOR IS REFUSED, AND THE REASON IS NOT STYLE.
     *
     * `getCurrentStore()` answers a literal `1` for a `super admin` with no `current_store` — "Default
     * store for super admin" in `app/Helper/helper.php`. Store 1 is a REAL merchant's store on any
     * populated database, so an operator limb on these handlers would not open a neutral view: it
     * would write collections into somebody's live catalogue. The sibling catalogue controller
     * (`ProductBrandController::create()`) records the same decision for its own reason.
     *
     * If a future change adds an operator limb, this case goes red and whoever did it reads this.
     */
    public function test_the_platform_operator_is_refused_and_the_reason_says_permission(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->actingAs($operator);

        $response = (new ProductCollectionController)->index();

        $this->assertSame(
            __('Permission denied.'),
            $this->flash($response),
            'the operator must be refused BY THE GATE. A 302 alone cannot tell this apart from a '
            . 'successful redirect, which is why the reason is the assertion.'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Writing
    // ---------------------------------------------------------------------------------------------

    /** A POSTED `store_id` IS NOT A TENANT CHECK: the row lands in the caller's store regardless. */
    public function test_a_posted_store_id_does_not_choose_the_store(): void
    {
        [$mine, $myStore] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $this->actingAs($mine);

        (new ProductCollectionController)->store($this->request([
            'name' => 'Summer',
            'kind' => 'manual',
            'status' => '1',
            'store_id' => (string) $theirStore->id,
        ]));

        $rows = DB::table('product_collections')->where('name', 'Summer')->get();

        $this->assertCount(1, $rows);
        $this->assertSame(
            $myStore,
            (int) $rows->first()->store_id,
            'the store must come from the authenticated principal, never from request input'
        );
    }

    /** A FOREIGN PRODUCT ID IN THE MANUAL PICKER IS DROPPED — `Product` has no scope to drop it. */
    public function test_another_stores_product_cannot_be_put_in_a_collection(): void
    {
        [$mine, $myStore] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $ours = $this->product($myStore, 'Our lamp');
        $theirs = $this->product((int) $theirStore->id, 'Their lamp');

        $this->actingAs($mine);

        (new ProductCollectionController)->store($this->request([
            'name' => 'Picks',
            'kind' => 'manual',
            'status' => '1',
            'products' => [(string) $ours, (string) $theirs],
        ]));

        $collectionId = DB::table('product_collections')->where('name', 'Picks')->value('id');
        $members = DB::table('product_collection_products')
            ->where('collection_id', $collectionId)->pluck('product_id')->all();

        $this->assertSame([$ours], array_map('intval', $members));
    }

    /** A RULE NAMING ANOTHER STORE'S CATEGORY IS DROPPED, because the edit form would print its name. */
    public function test_a_rule_naming_another_stores_category_is_dropped(): void
    {
        [$mine, $myStore] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $theirCategory = $this->category((int) $theirStore->id, 'Their secret line');
        $myCategory = $this->category($myStore, 'My line');

        $this->actingAs($mine);

        (new ProductCollectionController)->store($this->request([
            'name' => 'Smart',
            'kind' => 'smart',
            'status' => '1',
            'rule_match' => 'any',
            'rules' => [
                // `equals`, not `is`: the operator vocabulary is `CollectionRule::OPERATORS` and
                // an undeclared operator is DROPPED, so a test written with `is` would see an
                // empty rule set and read as a pass for the wrong reason. It did, first run.
                ['field' => 'category_id', 'operator' => 'equals', 'value' => (string) $theirCategory],
                ['field' => 'category_id', 'operator' => 'equals', 'value' => (string) $myCategory],
            ],
        ]));

        $rules = json_decode(
            (string) DB::table('product_collections')->where('name', 'Smart')->value('rules'),
            true
        );

        $this->assertSame(
            [$myCategory],
            array_map(static fn (array $r): int => (int) $r['value'], $rules ?: []),
            'a rule may only name a row of the caller\'s own store'
        );
    }

    public function test_update_refuses_another_stores_collection_by_reason(): void
    {
        [$mine] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $theirs = ProductCollection::forceCreate([
            'store_id' => $theirStore->id, 'name' => 'Theirs', 'slug' => 'theirs-x', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);

        $this->actingAs($mine);

        $response = (new ProductCollectionController)->update(
            $this->request(['name' => 'Stolen', 'kind' => 'manual', 'status' => '1']),
            (string) $theirs->id
        );

        $this->assertSame(__('Collection not found.'), $this->flash($response));
        $this->assertSame(
            'Theirs',
            DB::table('product_collections')->where('id', $theirs->id)->value('name'),
            'the other tenant\'s row must be untouched'
        );
    }

    public function test_destroy_refuses_another_stores_collection_by_reason(): void
    {
        [$mine] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $theirs = ProductCollection::forceCreate([
            'store_id' => $theirStore->id, 'name' => 'Theirs', 'slug' => 'theirs-y', 'kind' => 'manual',
            'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);

        $this->actingAs($mine);

        $response = (new ProductCollectionController)->destroy((string) $theirs->id);

        $this->assertSame(__('Collection not found.'), $this->flash($response));
        $this->assertSame(
            1,
            DB::table('product_collections')->where('id', $theirs->id)->count(),
            'the other tenant\'s row must still be there'
        );
    }

    /** THE THEME LINK: a placement is written for the caller's store and read back by the resolver. */
    public function test_a_placement_puts_the_collection_in_a_theme_slot(): void
    {
        [$mine, $myStore] = $this->merchant();

        $collection = ProductCollection::forceCreate([
            'store_id' => $myStore, 'name' => 'Featured', 'slug' => 'featured-' . $myStore,
            'kind' => 'manual', 'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);

        $this->actingAs($mine);

        (new ProductCollectionController)->placements($this->request([
            'theme_id' => 'stylique',
            'slots' => ['home_featured'],
            'heading' => ['home_featured' => 'Our picks'],
        ]), (string) $collection->id);

        $placements = ProductCollectionResolver::placements($myStore, 'stylique', 'home_featured');

        $this->assertCount(1, $placements);
        $this->assertSame('Our picks', $placements->first()->headingText());
    }

    // ---------------------------------------------------------------------------------------------
    // The three screens really render
    // ---------------------------------------------------------------------------------------------

    /**
     * ALL THREE VIEWS COMPILE AND CARRY THEIR CONTENT.
     *
     * THESE GO THROUGH THE ROUTER, and the other cases in this file deliberately do not. Two
     * reasons, both measured: the layout calls `\Request::route()->getName()`, which is null
     * outside a routed request, so rendering a returned view object dies in the LAYOUT rather than
     * saying anything about the screen; and a view written in the `<x-*-layout>` slot shape renders
     * perfect chrome, HTTP 200 and an EMPTY content area, because the WorkDo layouts hold zero
     * `$slot` references. So `assertOk()` alone would photograph an empty page as a pass — every
     * assertion below is on the page's CONTENT.
     */
    public function test_the_three_screens_render_with_their_content(): void
    {
        [$merchant, $myStore] = $this->merchant();
        $this->product($myStore, 'Our lamp');
        $this->category($myStore, 'Lighting');

        $collection = ProductCollection::forceCreate([
            'store_id' => $myStore, 'name' => 'Summer picks', 'slug' => 'summer-' . $myStore,
            'kind' => 'smart', 'status' => 1, 'rule_match' => 'any', 'product_sort' => 'newest',
            'rules' => [['field' => 'name', 'operator' => 'contains', 'value' => 'lamp']],
        ]);

        // `XSS::handle()` sends a principal to the updater's welcome screen unless this is
        // satisfied, which under RefreshDatabase means 98 pending migrations.
        $this->satisfyUpdaterGate();
        $this->actingAs($merchant);

        $index = $this->get(route('product-collection.index'));
        $index->assertOk();
        $this->assertStringContainsString('Summer picks', $index->getContent());
        $this->assertStringContainsString(
            __('By rule'),
            $index->getContent(),
            'a SMART collection must not print a membership count: its membership is a query, so a '
            . 'stored number would be wrong the moment a product changed'
        );

        $create = $this->get(route('product-collection.create'));
        $create->assertOk();
        $this->assertStringContainsString('name="rule_match"', $create->getContent());
        $this->assertStringContainsString('name="products[]"', $create->getContent());

        $edit = $this->get(route('product-collection.edit', $collection->id));
        $edit->assertOk();
        $content = $edit->getContent();
        $this->assertStringContainsString('Summer picks', $content);
        $this->assertStringContainsString('name="slots[]"', $content, 'the theme-placement form');
        $this->assertStringContainsString('Lighting', $content, 'the store\'s own category reference list');
    }

    /** AN UNKNOWN SLOT IS NOT WRITTEN — the slot vocabulary is a safe set, not a free string. */
    public function test_an_unknown_slot_is_not_written(): void
    {
        [$mine, $myStore] = $this->merchant();

        $collection = ProductCollection::forceCreate([
            'store_id' => $myStore, 'name' => 'Featured', 'slug' => 'featured2-' . $myStore,
            'kind' => 'manual', 'status' => 1, 'rule_match' => 'all', 'product_sort' => 'manual',
        ]);

        $this->actingAs($mine);

        (new ProductCollectionController)->placements($this->request([
            'theme_id' => 'stylique',
            'slots' => ['checkout_banner'],
        ]), (string) $collection->id);

        $this->assertSame(
            0,
            DB::table('product_collection_placements')->count(),
            'only a slot the product declares may be stored'
        );
    }
}
