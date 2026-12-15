<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Services\ProductCollectionResolver;
use App\Support\Catalogue\CollectionKind;
use App\Support\Catalogue\CollectionSort;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TWO SMART COLLECTIONS, ONE CACHE KEY: A MEASURED DEFECT IN THE MODEL-CACHING PACKAGE.
 * =================================================================================================
 *
 * FOUND WHILE BUILDING `PRD-006`, not looked for. `ProductCollectionResolverTest`'s "all and any
 * really differ" case failed with a result that was CORRECT for the other collection, and the SQL
 * it printed was right. The cause is not in this repository:
 *
 *     vendor/genealabs/laravel-model-caching/src/CacheKey.php — getNestedClauses()
 *
 *         return "-" . strtolower($where["type"]) . $this->getWhereClauses($where["query"]->wheres);
 *
 * The nested group's TYPE is written into the key and the BOOLEAN that joins it is not. So a group
 * of `A AND B` and a group of `A OR B` produce the same key. Measured 2026-12-05, keys printed and
 * compared byte for byte — they were identical:
 *
 *     genealabs:laravel-model-caching:sqlite::memory::products:appmodelsproduct
 *       -products.store_id_=_101-nested-nested-products.price_<_20
 *       -nested-products.name_like_%whale%_orderBy_products.name_asc
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT IS WORTH A TEST OF ITS OWN
 * -------------------------------------------------------------------------------------------------
 *
 * Because it is a WRONG SHOP FRONT rather than a slow one: a merchant's "Summer" row showing the
 * products of their "Clearance" row, on a public page, for as long as the cache lives. It is worse
 * in production than in the suite — `CACHE_STORE=database` outlives the request while
 * `CACHE_STORE=array` dies with it.
 *
 * And because `ProductCollectionResolver::uncachedProducts()` is a line that looks like a
 * performance choice and is not. Without this file, the next reader deletes it as noise. With it,
 * deleting it fails a test that says why.
 *
 * BOTH DIRECTIONS ARE ASSERTED, which is what keeps the negative from decaying: the first case
 * reproduces the collision against the raw cached builder, and the second proves the resolver is
 * not subject to it. If the package is ever fixed, the FIRST case fails — and that is the signal
 * to delete the opt-out and this file together, rather than carrying a note nobody can re-check.
 */
class ProductCollectionCacheTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 707;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['Red kite', 5], ['Blue whale', 500]] as [$name, $price]) {
            Product::forceCreate([
                'name' => $name,
                'slug' => \Illuminate\Support\Str::slug($name),
                'store_id' => self::STORE,
                'created_by' => 1,
                'price' => $price,
                'product_stock' => 5,
                'track_stock' => 1,
                'status' => 1,
            ]);
        }
    }

    /** @return array{0: ProductCollection, 1: ProductCollection} the `all` and the `any` collection */
    private function twoCollections(): array
    {
        $rules = [
            ['field' => 'price', 'operator' => 'less_than', 'value' => '20'],
            ['field' => 'name', 'operator' => 'contains', 'value' => 'whale'],
        ];

        $make = fn (string $name, string $match): ProductCollection => ProductCollection::forceCreate([
            'store_id' => self::STORE,
            'name' => $name,
            'slug' => strtolower($name) . '-' . self::STORE,
            'kind' => CollectionKind::SMART,
            'status' => 1,
            'rule_match' => $match,
            'product_sort' => CollectionSort::NAME,
            'rules' => $rules,
        ]);

        return [$make('All', 'all'), $make('Any', 'any')];
    }

    /**
     * THE PREMISE AND THE DEFECT IN ONE CASE: the two queries are different SQL, and the CACHED
     * builder answers the second with the first's rows.
     *
     * Driven through `Product::query()` directly — the shape any other caller in this codebase
     * would write — rather than through the resolver, because the resolver is the thing that
     * avoids it and would prove nothing here.
     */
    public function test_the_model_cache_cannot_tell_an_and_group_from_an_or_group(): void
    {
        [$all, $any] = $this->twoCollections();

        $andSql = Product::query()->where('products.store_id', self::STORE)
            ->where(function ($g) {
                $g->where(fn ($c) => $c->where('products.price', '<', '20'))
                    ->where(fn ($c) => $c->where('products.name', 'like', '%whale%'));
            })->orderBy('products.name')->toSql();

        $orSql = Product::query()->where('products.store_id', self::STORE)
            ->where(function ($g) {
                $g->orWhere(fn ($c) => $c->where('products.price', '<', '20'))
                    ->orWhere(fn ($c) => $c->where('products.name', 'like', '%whale%'));
            })->orderBy('products.name')->toSql();

        $this->assertNotSame(
            $andSql,
            $orSql,
            'PREMISE: the two queries really are different SQL. If they were not, the collision '
            . 'below would be correct behaviour and this whole file would be about nothing.'
        );

        /*
         * The AND query first, through the CACHED builder. It correctly matches nothing.
         *
         * THE `orderBy` IS ON BOTH AND IS LOAD-BEARING. The first draft left it off the AND query
         * and the two keys then differed — `_orderBy_products.name_asc` IS written into the key —
         * so the collision did not reproduce and this case passed for the wrong reason. The two
         * queries must differ in the BOOLEAN and in nothing else, which is what makes the answer
         * attributable to the boolean.
         */
        $first = Product::query()->where('products.store_id', self::STORE)
            ->where(function ($g) {
                $g->where(fn ($c) => $c->where('products.price', '<', '20'))
                    ->where(fn ($c) => $c->where('products.name', 'like', '%whale%'));
            })->orderBy('products.name')->pluck('name')->all();

        $this->assertSame([], $first, 'PREMISE: no product is both cheap and a whale.');

        // The OR query second, same builder. It must match BOTH products.
        $second = Product::query()->where('products.store_id', self::STORE)
            ->where(function ($g) {
                $g->orWhere(fn ($c) => $c->where('products.price', '<', '20'))
                    ->orWhere(fn ($c) => $c->where('products.name', 'like', '%whale%'));
            })->orderBy('products.name')->pluck('name')->all();

        $this->assertSame(
            [],
            $second,
            'THE DEFECT. If this now returns the two products, `CacheKey::getNestedClauses()` has '
            . 'been fixed upstream — write the boolean into the key, or otherwise. That is good '
            . "news: delete `ProductCollectionResolver::uncachedProducts()`'s opt-out, delete this "
            . 'file, and say in the commit which package version fixed it. Do NOT re-point this '
            . 'assertion to the new answer: it exists to say the collision is still there.'
        );

        // And the rows really are reachable, so "it returned nothing" is the cache and not the data.
        (new Product)->flushCache();

        $this->assertSame(
            ['Blue whale', 'Red kite'],
            Product::query()->where('products.store_id', self::STORE)
                ->where(function ($g) {
                    $g->orWhere(fn ($c) => $c->where('products.price', '<', '20'))
                        ->orWhere(fn ($c) => $c->where('products.name', 'like', '%whale%'));
                })->orderBy('products.name')->pluck('name')->all(),
            'after a flush the same query answers correctly, which is what makes the empty answer '
            . 'above a CACHE reading rather than a query or a fixture problem'
        );

        unset($all, $any);
    }

    /** THE OTHER DIRECTION: the resolver is not subject to it, in the same process, same order. */
    public function test_the_resolver_answers_each_collection_with_its_own_products(): void
    {
        [$all, $any] = $this->twoCollections();

        $this->assertSame(
            [],
            ProductCollectionResolver::products($all)->pluck('name')->all(),
            'no product is both cheap and a whale'
        );

        $this->assertSame(
            ['Blue whale', 'Red kite'],
            ProductCollectionResolver::products($any)->pluck('name')->all(),
            'THE REGRESSION GUARD. If this comes back empty, the cache opt-out in '
            . '`ProductCollectionResolver::uncachedProducts()` has been removed or stopped '
            . 'working, and two of a merchant\'s collections are now showing each other\'s '
            . 'products on their shop front.'
        );
    }

    /**
     * A MANUAL collection is exposed to the same thing through a DIFFERENT door, so it gets its own
     * case: `sync()` writes the PIVOT, which fires no event on `Product` at all.
     */
    public function test_changing_a_manual_collections_membership_is_visible_at_once(): void
    {
        $collection = ProductCollection::forceCreate([
            'store_id' => self::STORE,
            'name' => 'Picks',
            'slug' => 'picks-' . self::STORE,
            'kind' => CollectionKind::MANUAL,
            'status' => 1,
            'rule_match' => 'all',
            'product_sort' => CollectionSort::MANUAL,
        ]);

        $kite = DB::table('products')->where('name', 'Red kite')->value('id');
        $whale = DB::table('products')->where('name', 'Blue whale')->value('id');

        $collection->products()->sync([
            $kite => ['store_id' => self::STORE, 'position' => 0],
        ]);

        $this->assertSame(['Red kite'], ProductCollectionResolver::products($collection)->pluck('name')->all());

        // Now change the membership the way the merchant's form does, and read again.
        $collection->products()->sync([
            $whale => ['store_id' => self::STORE, 'position' => 0],
        ]);

        $this->assertSame(
            ['Blue whale'],
            ProductCollectionResolver::products($collection)->pluck('name')->all(),
            'a pivot write fires no event on Product, so a cached read would still answer with '
            . 'the previous membership — a merchant removing a product from a collection and '
            . 'watching it stay there.'
        );
    }
}
