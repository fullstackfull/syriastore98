<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Support\Search\ProductNameIndex;
use App\Support\Search\SynonymRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CUST-003` / owner decision `J38` — «مرادفات»: A SHOPPER FINDS A PRODUCT BY A SYNONYM OF ITS NAME.
 * =================================================================================================
 *
 * The orthographic fold (`ProductNameIndex`) unifies different SPELLINGS of one word; this is the
 * third clause of «بحث ذكي ومرادفات وفلاتر ديناميكية» — a curated dictionary that also matches a
 * different WORD for the same thing: `tv`/`television`, «جوال»/«هاتف». Wired into the one shared
 * predicate every name-search door uses (`ProductNameIndex::applyNameFilter()`), so it reaches the
 * web typeahead, both API branches and the no-JavaScript catalogue page at once.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CONFIG IS CONTROLLED HERE, ON PURPOSE
 * -------------------------------------------------------------------------------------------------
 *
 * The shipped `config/search_synonyms.php` is a REPLACEABLE working default (`J38`), so these cases
 * inject their own small dictionary rather than depending on its exact content. That the shipped
 * default is present and wired is asserted separately, structurally, in
 * `test_the_shipped_default_dictionary_is_wired_at_a_real_door`.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW A TEST OF THIS PASSES FOR THE WRONG REASON — each handled below
 * -------------------------------------------------------------------------------------------------
 *
 *  - **THE MATCH MUST BE THROUGH THE SYNONYM, NOT THE TYPED WORD.** Every needle product is named by
 *    the SYNONYM only and never contains the typed term as a substring, so a match can only come
 *    from expansion. A premise asserts the typed term matches nothing under today's raw predicate.
 *  - **`Product` HAS NO EFFECTIVE GLOBAL SCOPE** (in `StoreScope`'s registry, absent from
 *    `config/tenancy.php`'s `scoped_models`), so each handler's own `store_id` is the whole
 *    isolation and an ungrouped synonym `orWhere` would annihilate it. A second store holds an
 *    identically named, PUBLISHED decoy for every case; it must stay out.
 *  - **`GAP-351` CLOSED THE STATUS LEAK** at these doors. An unpublished sibling with the same name
 *    is present for every case; the synonym limb must not reopen it.
 *  - **`ApiResponser::error()` ANSWERS HTTP 200** with `{status: 0}`, so the API cases assert the
 *    success flag as a premise and read ids off the payload.
 */
final class CuratedSynonymSearchTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /* A small controlled dictionary: an English synonym pair and an Arabic one. */
        config(['search_synonyms.groups' => [
            ['tv', 'television'],
            ['جوال', 'هاتف', 'موبايل'],
        ]]);

        SynonymRegistry::forget();
        ProductNameIndex::forgetStored();
    }

    protected function tearDown(): void
    {
        SynonymRegistry::forget();
        parent::tearDown();
    }

    /* ======================================================================== fixtures */

    private function makeStoreWithCategory(string $tag): array
    {
        [$merchant, $store] = $this->makeTenant();

        $category = Category::forceCreate([
            'name' => $tag . '-cat', 'slug' => $tag . '-cat-' . $this->uniqueFixtureRef(),
            'store_id' => $store->id, 'status' => 1,
        ]);

        return [$merchant, $store, $category];
    }

    private function makeProduct($store, $merchant, Category $category, string $name, int $status = 1): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'price' => 100.00, 'sale_price' => 100.00,
            'product_stock' => 10, 'track_stock' => 0, 'variant_product' => 0,
            'status' => $status, 'stock_status' => 'in_stock',
            'category_id' => $category->id, 'average_rating' => 4,
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Synonym', 'last_name' => 'Shopper',
            'email' => 'syn-' . $this->uniqueFixtureRef() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /**
     * One store with the needle, a PUBLISHED same-named decoy in a SECOND store, and an UNPUBLISHED
     * same-named sibling in the first store. The decoys are what make the grouping of the synonym
     * `OR` testable: an ungrouped limb annihilates the `store_id` and `status` predicates.
     *
     * @return array{0: Store, 1: Product, 2: Product, 3: Product} store, needle, foreign, unpublished
     */
    private function sceneWithDecoys(string $tag, string $storedName): array
    {
        [$merchant, $store, $category] = $this->makeStoreWithCategory($tag);

        $needle = $this->makeProduct($store, $merchant, $category, $storedName);
        $unpublished = $this->makeProduct($store, $merchant, $category, $storedName, 0);

        [$otherMerchant, $otherStore, $otherCategory] = $this->makeStoreWithCategory($tag . 'o');
        $foreign = $this->makeProduct($otherStore, $otherMerchant, $otherCategory, $storedName);

        return [$store, $needle, $foreign, $unpublished];
    }

    /* ======================================================================== the doors */

    /** @return list<string> names the web typeahead answered with */
    private function typeahead(Store $store, string $term): array
    {
        $response = $this->get('/' . $store->slug . '/search-product?product=' . urlencode($term));

        $this->assertSame(200, $response->status(),
            'premise: the typeahead answered. Body: ' . $response->getContent());

        return array_column((array) $response->json(), 'name');
    }

    /** @return list<int> product ids the API answered with */
    private function apiSearchIds(Store $store, Customer $shopper, array $payload): array
    {
        $token = $shopper->createToken('synonym-search')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/search', $payload);

        $this->assertNotSame(404, $response->status(),
            'premise: api/{slug}/search exists. An absence assertion is satisfied by a 404.');

        $this->assertSame(1, (int) $response->json('status'), sprintf(
            'premise: the search SUCCEEDED. `ApiResponser::error()` answers HTTP 200 with status 0. '
            . 'Body: %s', $response->getContent()
        ));

        return array_map('intval', array_column((array) $response->json('data.data'), 'id'));
    }

    /* ======================================================================== 1 — English synonym */

    public function test_an_english_synonym_reaches_a_product_named_only_by_its_synonym(): void
    {
        /* "Sahara Television" — contains `television`, NOT the substring `tv`. */
        $stored = 'Sahara Television';

        $this->assertStringNotContainsStringIgnoringCase('tv', $stored,
            'premise: the stored name must NOT contain the typed term `tv`, so a match can only come '
            . 'from synonym expansion and not from the raw limb.');

        [$store, $needle, $foreign, $unpublished] = $this->sceneWithDecoys('en', $stored);
        $shopper = $this->shopper($store);

        /* Premise: under today's raw predicate, `tv` matches nothing. */
        $rawHits = Product::query()->withoutGlobalScopes()
            ->where('store_id', $store->id)->where('status', 1)
            ->where('name', 'LIKE', '%tv%')->count();
        $this->assertSame(0, $rawHits,
            'premise: `tv` matches no product by the raw name, so the matches below are the synonym.');

        /* --- web typeahead */
        $this->assertContains($needle->name, $this->typeahead($store, 'tv'),
            'a shopper searching `tv` did not reach a product named `Television`.');

        /* --- API product_search */
        $search = $this->apiSearchIds($store, $shopper, ['type' => 'product_search', 'name' => 'tv']);
        $this->assertContains((int) $needle->id, $search, 'the API typeahead did not expand `tv`.');
        $this->assertNotContains((int) $foreign->id, $search,
            'ANOTHER STORE\'S product came back. The synonym `orWhere` escaped the `store_id` group '
            . '— the GAP-341 shape.');
        $this->assertNotContains((int) $unpublished->id, $search,
            'an UNPUBLISHED product came back. The synonym limb reopened the GAP-351 status leak.');

        /* --- API product_filter */
        $filter = $this->apiSearchIds($store, $shopper, ['type' => 'product_filter', 'name' => 'tv']);
        $this->assertContains((int) $needle->id, $filter, 'the API filter did not expand `tv`.');
        $this->assertNotContains((int) $foreign->id, $filter, 'cross-store leak on the filter branch.');
        $this->assertNotContains((int) $unpublished->id, $filter, 'status leak on the filter branch.');
    }

    /* ======================================================================== 2 — Arabic synonym */

    public function test_an_arabic_synonym_reaches_a_product_named_only_by_its_synonym(): void
    {
        /* Stored as «هاتف سامسونج»; the shopper types «جوال», a different WORD for a phone. */
        $stored = 'هاتف سامسونج';
        $typed = 'جوال';

        [$store, $needle, $foreign, $unpublished] = $this->sceneWithDecoys('ar', $stored);
        $shopper = $this->shopper($store);

        $rawHits = Product::query()->withoutGlobalScopes()
            ->where('store_id', $store->id)->where('status', 1)
            ->where('name', 'LIKE', '%' . $typed . '%')->count();
        $this->assertSame(0, $rawHits,
            'premise: «جوال» matches no product by the raw name, so the matches are the synonym.');

        $this->assertContains($needle->name, $this->typeahead($store, $typed),
            'a shopper searching «جوال» did not reach a product named «هاتف سامسونج».');

        $search = $this->apiSearchIds($store, $shopper, ['type' => 'product_search', 'name' => $typed]);
        $this->assertContains((int) $needle->id, $search, 'the API typeahead did not expand «جوال».');
        $this->assertNotContains((int) $foreign->id, $search, 'cross-store leak on the Arabic synonym path.');
        $this->assertNotContains((int) $unpublished->id, $search, 'status leak on the Arabic synonym path.');

        /* And the other direction: searching «هاتف» reaches a product stored «جوال». */
        [$store2, $needle2] = $this->sceneWithDecoys('ar2', 'جوال نوكيا');
        $this->assertContains((int) $needle2->id,
            $this->apiSearchIds($store2, $this->shopper($store2), ['type' => 'product_search', 'name' => 'هاتف']),
            'the relationship is symmetric: «هاتف» must reach a product named «جوال».');
    }

    /* ======================================================================== 3 — unknown word unchanged */

    /**
     * **AN UNLISTED WORD BEHAVES EXACTLY AS BEFORE.** Computed from today's raw predicate against the
     * same rows, not an expectation list — the control, like `ArabicProductSearchTest`'s Latin one.
     */
    public function test_an_unknown_word_still_behaves_exactly_as_before(): void
    {
        [$merchant, $store, $category] = $this->makeStoreWithCategory('unk');

        foreach (['Zephyr Blender', 'Zephyr Mixer', 'Brass Kettle'] as $name) {
            $this->makeProduct($store, $merchant, $category, $name);
        }

        $shopper = $this->shopper($store);

        /* `blender`, `kettle`, `zephyr` are in NO group, so expansion must add nothing. */
        foreach (['blender', 'kettle', 'zephyr', 'mixer'] as $term) {
            $expected = Product::query()->withoutGlobalScopes()
                ->where('store_id', $store->id)->where('status', 1)
                ->where('name', 'LIKE', '%' . $term . '%')
                ->orderBy('id')->pluck('id')->map('intval')->all();

            $search = $this->apiSearchIds($store, $shopper, ['type' => 'product_search', 'name' => $term]);
            sort($search);

            $this->assertSame($expected, $search,
                'an unlisted word `' . $term . '` changed what search returns — expansion must be a '
                . 'no-op for a word not in the dictionary.');
        }
    }

    /* ======================================================================== 4 — synonym path keeps the leak closed */

    /**
     * A SEARCH WHOSE SYNONYM MATCH IS ONLY AN UNPUBLISHED PRODUCT FINDS NOTHING.
     *
     * Distinct from case 1's decoy: here the ONLY product a synonym could reach is unpublished, so
     * the status predicate is the sole reason the answer is empty.
     */
    public function test_the_synonym_path_does_not_offer_an_unpublished_product(): void
    {
        [$merchant, $store, $category] = $this->makeStoreWithCategory('leak');

        /* Only an UNPUBLISHED "Television"; a search for `tv` must not surface it. */
        $unpublished = $this->makeProduct($store, $merchant, $category, 'Orion Television', 0);
        $shopper = $this->shopper($store);

        $names = $this->typeahead($store, 'tv');
        $this->assertNotContains($unpublished->name, $names,
            'the synonym path offered an unpublished product. GAP-351 must stay closed on this path.');

        $ids = $this->apiSearchIds($store, $shopper, ['type' => 'product_filter', 'name' => 'tv']);
        $this->assertNotContains((int) $unpublished->id, $ids,
            'the API filter branch surfaced an unpublished product via the synonym limb.');
    }

    /* ======================================================================== 5 — the shipped default is wired */

    /**
     * THE SHIPPED DEFAULT, DRIVEN AT A REAL DOOR (no injected config).
     *
     * Structural rather than content-coupled: take the first group the shipped file declares, name a
     * product by its FIRST member, search by its SECOND, and require the product back. So the default
     * can be replaced wholesale and this still proves it is present and wired.
     */
    public function test_the_shipped_default_dictionary_is_wired_at_a_real_door(): void
    {
        /* Drop the test override; read the real shipped file. */
        config(['search_synonyms' => require base_path('config/search_synonyms.php')]);
        SynonymRegistry::forget();

        $groups = SynonymRegistry::groups();
        $this->assertNotSame([], $groups, 'premise: the shipped dictionary is non-empty.');

        $first = $groups[0];
        $this->assertGreaterThanOrEqual(2, count($first), 'premise: the first group has two members.');

        [$merchant, $store, $category] = $this->makeStoreWithCategory('ship');
        $needle = $this->makeProduct($store, $merchant, $category, 'Acme ' . $first[0]);

        $names = $this->typeahead($store, $first[1]);

        $this->assertContains($needle->name, $names, sprintf(
            'the SHIPPED default is not wired: a product named with the first member of the first '
            . 'group (%s) was not found by a search for its second member (%s).', $first[0], $first[1]
        ));
    }
}
