<?php

namespace Tests\Feature\Saas;

use App\Models\Category;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use App\Support\Storage\StorageUsage;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;

/**
 * A plan has room for one more store, staff member or product, and two requests ask for it at the same moment.
 *
 * Every door looked at the count first and saved later, so both requests found the last place free and both got it.
 * Here the other request's row lands right after this one has looked. The same with two real requests on a real
 * server is `tests/Support/Security/bin/verify-merchant-double-click-on-mysql.php`.
 */
final class TwoRequestsForTheLastPlaceTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * The deleter of stored files works on the repository itself, so a picture that a refused product left behind can
     * only be seen there. The folders are those of stores that do not exist, and `tearDown()` removes them.
     */
    protected bool $usesTheRealThemeDisk = true;

    private const STORE = 987654;

    /** What a door answers when the plan has no room left. The staff door has a sentence of its own. */
    private const FULL = '/limit is over|you are using all of them/';

    private User $merchant;

    private Store $store;

    private Plan $plan;

    private int $roleId;

    private int $size;

    private ?int $theOther = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        $this->assertSame([], $this->folders(), 'Premise: nobody else keeps files there.');

        $this->plan = Plan::create([
            'name' => 'One left ' . $this->uniqueFixtureRef(),
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => 2,
            'max_products' => 1,
            'max_users' => 1,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);

        $merchant = $this->makeMerchant(['plan_id' => $this->plan->id, 'storage_limit' => '3.000000', 'current_store' => self::STORE]);
        $this->store = Store::unguarded(fn () => $this->makeStore($merchant, ['id' => self::STORE]));

        $this->grantPermission($merchant, 'Create Product');
        $this->roleId = (int) $this->grantPermission($merchant, 'Create User')->id;
        $this->merchant = User::findOrFail($merchant->id);

        $this->categoryIn($this->store);
        $this->size = (int) DB::table('product_attributes')->insertGetId([
            'name' => 'Size', 'slug' => 'size', 'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        array_map(File::deleteDirectory(...), $this->folders());

        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the door, the table it fills, the query after which the other request lands */
    public static function doors(): array
    {
        /* Between the old code's two looks at the count lies the search for a free address; before the new code's only one, the lock. */
        $store = ['stores', '/^select (.* from "stores" where "slug" like|"id" from "users" where "id" = \? limit 1$)/'];
        $staff = ['users', '/^select count\(\*\) .* from "users" where "type" !=/'];
        $product = ['products', '/^select count\(\*\) .* from "products" where "created_by"/'];

        return [
            'a store in the panel' => ['aStoreInThePanel', ...$store],
            'a store in the merchant app' => ['aStoreInTheApp', ...$store],
            'a staff member' => ['aStaffMember', ...$staff],
            'a product in the panel' => ['aProductInThePanel', ...$product],
            'a product with sizes in the panel' => ['aProductWithSizesInThePanel', ...$product],
            'a product in the merchant app' => ['aProductInTheApp', ...$product],
        ];
    }

    #[DataProvider('doors')]
    public function test_the_last_place_goes_to_only_one_of_two_requests(string $door, string $table, string $afterThisQuery): void
    {
        $rows = $this->rows();
        $storage = $this->storageUsed();
        $this->anotherRequestTakesThePlace($table, $afterThisQuery);

        $answer = $this->{$door}();

        $this->assertNotNull($this->theOther, 'Premise: the other request never came, so there was nothing to lose to.');
        $this->assertMatchesRegularExpression(self::FULL, $answer);

        $rows[$table]++;
        $this->assertSame($rows, $this->rows(), 'Beside the other request\'s row nothing new may be stored anywhere.');
        $this->assertSame($storage, $this->storageUsed(), 'The refused request left its pictures on the bill.');
        $this->assertSame([], $this->files(), 'The refused request left its pictures in the folder.');
    }

    #[DataProvider('doors')]
    public function test_the_last_place_can_be_taken_by_a_request_that_is_alone(string $door, string $table): void
    {
        $before = $this->rows()[$table];

        $answer = $this->{$door}();

        $this->assertDoesNotMatchRegularExpression(self::FULL, $answer);
        $this->assertSame($before + 1, $this->rows()[$table], $answer);

        [$files, $storage] = [$this->files(), $this->storageUsed()];
        $this->assertSame($table === 'products', $files !== [], 'Premise: the pictures of a product are really stored here.');

        $this->assertMatchesRegularExpression(self::FULL, $this->{$door}(), 'Premise: that really was the last place.');
        $this->assertSame($before + 1, $this->rows()[$table]);
        $this->assertSame([$files, $storage], [$this->files(), $this->storageUsed()]);
    }

    /** @return iterable<string, array{0: string, 1: ?string}> the door, the file it will not take, or none when it is the save that fails */
    public static function refusals(): iterable
    {
        foreach (['aProductInThePanel', 'aProductWithSizesInThePanel'] as $door) {
            yield "$door, refused for its cover" => [$door, 'cover_image'];
            yield "$door, refused for its video" => [$door, 'preview_video'];
            yield "$door, not saved" => [$door, null];
        }
    }

    /** The panel charges a product's files before it looks at them, and used to leave a refused product's files where they were. */
    #[DataProvider('refusals')]
    public function test_a_product_that_is_not_made_leaves_no_pictures_and_no_bill(string $door, ?string $refusedFile): void
    {
        $storage = $this->storageUsed();

        if ($refusedFile === null) {
            Product::saving(fn () => throw new \RuntimeException('as planned'));
        }

        $answer = $this->{$door}($refusedFile === null ? [] : [$refusedFile => UploadedFile::fake()->create('refused.txt', 300)]);

        $this->assertStringNotContainsString('success', $answer);
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame($storage, $this->storageUsed());
        $this->assertSame([], $this->files());
    }

    /** What the merchant app adds to is the store it names, and that store's products are the ones that count. */
    public function test_the_app_counts_the_products_of_the_store_it_adds_to(): void
    {
        $other = $this->makeStore($this->merchant);
        $this->categoryIn($other);

        $this->aRowIn('products');

        $this->assertDoesNotMatchRegularExpression(self::FULL, $this->aProductInTheApp($other), 'The open store is full, this one is empty.');
        $this->assertMatchesRegularExpression(self::FULL, $this->aProductInTheApp($other), 'This one is full now as well.');
        $this->assertSame(1, DB::table('products')->where('store_id', $other->id)->count());

        $this->merchant->current_store = $this->makeStore($this->merchant)->id;
        $this->merchant->save();

        $this->assertMatchesRegularExpression(self::FULL, $this->aProductInTheApp($other), 'The open store is empty, this one is full.');
        $this->assertSame(1, DB::table('products')->where('store_id', $other->id)->count());
    }

    /** Room for both, and one name: the address was chosen before the other store had it, and two shops answered to it. */
    public function test_two_stores_of_one_name_made_at_once_get_two_addresses(): void
    {
        foreach (['aStoreInThePanel', 'aStoreInTheApp'] as $door) {
            Plan::whereKey($this->plan->id)->first()->update(['max_stores' => 9]);
            DB::table('stores')->where('id', '!=', self::STORE)->delete();
            $came = false;
            DB::connection()->beforeStartingTransaction(function () use (&$came): void {
                if (! $came) {
                    $came = true;
                    DB::table('stores')->where('id', $this->aRowIn('stores'))->update(['slug' => 'new-store']);
                }
            });

            $this->{$door}();

            $this->assertTrue($came, 'Premise: the other request never came.');
            $slugs = DB::table('stores')->where('id', '!=', self::STORE)->orderBy('id')->pluck('slug')->all();
            $this->assertCount(2, $slugs, $door);
            $this->assertSame('new-store', $slugs[0]);
            $this->assertNotSame('new-store', $slugs[1], $door);
        }
    }

    /** Two uploads that both read the old figure each wrote their own sum, and one of the two was free. */
    public function test_an_upload_is_added_to_the_figure_as_it_stands_now(): void
    {
        $id = $this->merchant->id;
        $anotherUploadIsCharged = function () use ($id): void {
            User::find($id); // the old figure, which the model cache now holds
            DB::table('users')->where('id', $id)->update(['storage_limit' => '5.000000']);
        };

        $anotherUploadIsCharged();
        $this->assertSame(1, Utility::updateStorageLimit($id, 1048576));
        $this->assertSame('6.000000', $this->storageUsed());

        $anotherUploadIsCharged();
        StorageUsage::giveBack($id, 1048576);
        $this->assertSame('4.000000', $this->storageUsed());

        StorageUsage::giveBack($id + 1000, 1048576);
        $this->assertSame('4.000000', $this->storageUsed(), 'An account that does not exist has nothing to give back to.');
    }

    // ------------------------------------------------------------------------------------------------ the doors

    private function aStoreInThePanel(): string
    {
        return $this->inThePanel('stores.store', ['storename' => 'New store', 'theme_id' => 'stylique', 'theme_dir' => 'stylique']);
    }

    private function aStoreInTheApp(): string
    {
        return $this->inTheApp('createStoreApi', ['storename' => 'New store']);
    }

    private function aStaffMember(): string
    {
        $ref = $this->uniqueFixtureRef();

        return $this->inThePanel('users.store', [
            'name' => 'New ' . $ref,
            'email' => 'new' . $ref . '@example.test',
            'password' => 'Str0ng-passw0rd!',
            'password_confirmation' => 'Str0ng-passw0rd!',
            'role' => $this->roleId,
        ]);
    }

    private function aProductInThePanel(array $with = []): string
    {
        return $this->inThePanel('product.store', $with + $this->productForm());
    }

    private function aProductWithSizesInThePanel(array $with = []): string
    {
        return $this->inThePanel('product.store', $with + [
            'variant_product' => 1,
            'attribute_no' => [$this->size],
            'for_variation_' . $this->size => 1,
            'visible_attribute_' . $this->size => 1,
            'options' => ['S', 'M'],
            'variation_option_S' => ['manage_stock'],
            'variation_option_M' => ['manage_stock'],
        ] + $this->productForm());
    }

    private function aProductInTheApp(?Store $store = null): string
    {
        $store ??= $this->store;

        return $this->inTheApp('addproduct', ['store_id' => $store->id, 'description' => 'x'] + $this->productForm($store));
    }

    /** @return array<string, mixed> */
    private function productForm(?Store $store = null): array
    {
        return [
            'name' => 'Scarf ' . $this->uniqueFixtureRef(),
            'category_id' => Category::query()->where('store_id', ($store ?? $this->store)->id)->value('id'),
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
            'cover_image' => UploadedFile::fake()->image('cover.jpg'),
            'product_image' => [UploadedFile::fake()->image('one.jpg')],
        ];
    }

    private function categoryIn(Store $store): void
    {
        Category::forceCreate(['name' => 'Textiles', 'slug' => 'textiles-' . $store->id, 'store_id' => $store->id]);
    }

    /** What the merchant reads afterwards. */
    private function inThePanel(string $route, array $form): string
    {
        $response = $this->actingAs(User::findOrFail($this->merchant->id))->post(route($route), $form);
        $said = [session()->pull('success'), session()->pull('error'), $response->isRedirection() ? null : $response->getContent()];

        return $response->getStatusCode() . ' ' . implode(' ', array_map('json_encode', array_filter($said)));
    }

    private function inTheApp(string $path, array $form): string
    {
        $response = $this->withToken($this->merchant->createToken('auth_token')->plainTextToken)->post('/api/admin/' . $path, $form);

        return $response->getStatusCode() . ' ' . $response->getContent();
    }

    // ------------------------------------------------------------------------------------------------ the other request

    private function anotherRequestTakesThePlace(string $table, string $afterThisQuery): void
    {
        DB::listen(function (QueryExecuted $query) use ($table, $afterThisQuery): void {
            if ($this->theOther === null && preg_match($afterThisQuery, $query->sql)) {
                $this->theOther = 0; // its own queries pass here as well
                $this->theOther = $this->aRowIn($table);
            }
        });
    }

    private function aRowIn(string $table): int
    {
        return DB::table($table)->insertGetId([
            'name' => 'The other request',
            'created_by' => $this->merchant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ] + match ($table) {
            'stores' => ['slug' => 'the-other', 'email' => 'other@example.test', 'theme_id' => 'stylique'],
            'users' => ['type' => 'staff', 'email' => 'other@example.test', 'password' => 'x'],
            'products' => ['slug' => 'the-other', 'price' => 10, 'track_stock' => 0, 'store_id' => $this->store->id],
        });
    }

    // ------------------------------------------------------------------------------------------------ what is stored

    /** @return array<string, int> how many rows each table holds; signing in to the app is not what the doors are about */
    private function rows(): array
    {
        $rows = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return array_diff_key($rows, ['personal_access_tokens' => 1]);
    }

    private function storageUsed(): string
    {
        return (string) DB::table('users')->where('id', $this->merchant->id)->value('storage_limit');
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_merge(...array_map(fn (string $folder) => array_map('strval', File::allFiles($folder)), $this->folders()), ...[[]]);
    }

    /** @return list<string> the upload folders of this test's stores; a product's gallery really goes to the second one */
    private function folders(): array
    {
        return array_merge(
            glob(base_path('uploads/98765[4-6]'), GLOB_ONLYDIR) ?: [],
            glob(base_path('uploads/uploads/98765[4-6]'), GLOB_ONLYDIR) ?: [],
        );
    }
}
