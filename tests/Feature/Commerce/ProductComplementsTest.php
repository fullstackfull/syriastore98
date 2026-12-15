<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductComplements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-005` — COMPLEMENTARY PRODUCTS («منتجات مكملة»), THE SERVICE.
 * =================================================================================================
 *
 * `App\Services\ProductComplements` is the only reader and writer of `product_complements`, so
 * every tenancy predicate the feature has is in this one class and every case below is really a
 * question about one of them.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DOOR THIS FILE IS ABOUT
 * -------------------------------------------------------------------------------------------------
 *
 * `Product` registers `StoreScope` and is **NOT** in `config/tenancy.php`'s `scoped_models`, so
 * `StoreScope::isActiveFor()` short-circuits and the scope adds **no predicate for any principal**
 * — `Product::find($id)` reaches every tenant's catalogue, which is the S19 stock drain,
 * `GAP-242` and `GAP-243`. `null_tenant => 'open'` adds nothing when no tenant resolves either.
 * So a store predicate that is really there has to be written into every statement by hand, and
 * the only way to know it is there is to drive a FOREIGN id at each one and watch it be refused.
 *
 * `tests/Unit/Tenancy/ClaudeMdScopedModelClaimTest` is the premise for that paragraph: it
 * re-measures the scoped-model table against the booted container in both directions. This file
 * depends on its conclusion and does not restate the measurement.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **AN "IT IS GONE" ASSERTION THROUGH A SCOPED MODEL PASSES EITHER WAY.** `CLAUDE.md` §1
 *    records a cart test that reported a store-B row deleted while the raw table still held it.
 *    Every row assertion here goes through `DB::table('product_complements')` with no store
 *    predicate at all, so it is a reading of the TABLE and not of whatever tenant happens to be
 *    resolved.
 *
 * 2. **A REFUSAL IS ASSERTED BY ITS REASON, NEVER BY A BARE FALSE.** {@see ProductComplements}
 *    returns a vocabulary — `not_this_store`, `itself`, `already_chosen`, `full`, `bad_request` —
 *    precisely so "it refused" and "it refused FOR THE RIGHT REASON" are different assertions. A
 *    boolean return would make the cross-tenant case indistinguishable from a typo.
 *
 * 3. **EVERY NEGATIVE CASE CARRIES A POSITIVE CONTROL.** A method that returned `bad_request`
 *    unconditionally would satisfy every refusal below, so each one is paired with a call that
 *    must succeed against the same fixture.
 *
 * 4. **THE TABLE IS DROPPED IN ONE CASE RATHER THAN MOCKED**, because `available()` is what makes
 *    this feature absent-but-harmless where its migration has not run, and a mocked `Schema`
 *    would be a test of the mock.
 */
class ProductComplementsTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        [, $this->storeA] = $this->makeTenant('pc-store-a');
        [, $this->storeB] = $this->makeTenant('pc-store-b');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name, int $status = 1): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 100,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => $status,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => 1,
        ]);
    }

    /** Every row of the table, read RAW — see trap 1 in the class docblock. */
    private function rows(): array
    {
        return DB::table(ProductComplements::TABLE)->orderBy('id')->get()->all();
    }

    // ---------------------------------------------------------------------------------------------
    // the feature exists at all
    // ---------------------------------------------------------------------------------------------

    /**
     * THE MIGRATION IS WHAT MAKES THIS FEATURE PRESENT, AND ITS ABSENCE IS HARMLESS.
     *
     * `ORD-008`'s `OrderFulfilment::available()` set this posture: a feature whose table has not
     * been created is simply absent — no exception, no half-wired screen, and nothing else in the
     * product behaves differently. Asserted by DROPPING the table rather than by mocking `Schema`,
     * because a mocked `Schema` would make this a test of the mock.
     */
    #[Test]
    public function test_the_feature_is_absent_rather_than_broken_when_its_table_has_not_been_created(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');

        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeA->id, $phone->id, $case->id),
            'premise: with the table present the same call succeeds, so the refusal below is '
            . 'about the table and not about the fixture'
        );

        Schema::drop(ProductComplements::TABLE);

        $this->assertFalse(ProductComplements::available());
        $this->assertSame(ProductComplements::UNAVAILABLE, ProductComplements::add($this->storeA->id, $phone->id, $case->id));
        $this->assertSame(ProductComplements::UNAVAILABLE, ProductComplements::remove($this->storeA->id, $phone->id, $case->id));
        $this->assertSame(ProductComplements::UNAVAILABLE, ProductComplements::reorder($this->storeA->id, $phone->id, []));
        $this->assertSame([], ProductComplements::chosenFor($this->storeA->id, $phone->id));
        $this->assertSame([], ProductComplements::forStorefront($this->storeA->id, $phone->id));
        $this->assertSame(0, ProductComplements::countFor($this->storeA->id, $phone->id));
    }

    // ---------------------------------------------------------------------------------------------
    // tenancy — the whole point of the class
    // ---------------------------------------------------------------------------------------------

    /**
     * ANOTHER STORE'S PRODUCT CANNOT BE SUGGESTED, AND THE REFUSAL SAYS WHICH FACT IT IS.
     *
     * This is the case that reddens if the candidate's `store_id` check is dropped. `Product` is
     * outside `scoped_models`, so without it a merchant could name any id in the whole platform
     * and put a competitor's product card — name, price, image, link — on their own shop front.
     */
    #[Test]
    public function test_another_stores_product_cannot_be_made_a_complement(): void
    {
        $mine = $this->product($this->storeA, 'My phone');
        $theirs = $this->product($this->storeB, 'Their case');
        $alsoMine = $this->product($this->storeA, 'My case');

        $this->assertSame(
            ProductComplements::NOT_THIS_STORE,
            ProductComplements::add($this->storeA->id, $mine->id, $theirs->id)
        );
        $this->assertSame([], $this->rows(), 'nothing was written');

        // The positive control, against the same parent, in the same store.
        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeA->id, $mine->id, $alsoMine->id)
        );
        $this->assertCount(1, $this->rows());
    }

    /**
     * AND THE PARENT MUST BE THIS STORE'S TOO.
     *
     * The merchant screen resolves the parent with its own `products.store_id` predicate, so this
     * is defence in depth — and it has to be here, because the service is also called from the
     * storefront and from anything written later. A `bad_request` rather than `not_this_store`:
     * from the caller's position a parent that is not theirs is an unusable request, not a choice
     * they could correct.
     */
    #[Test]
    public function test_a_parent_product_belonging_to_another_store_is_refused(): void
    {
        $theirs = $this->product($this->storeB, 'Their phone');
        $alsoTheirs = $this->product($this->storeB, 'Their case');

        $this->assertSame(
            ProductComplements::BAD_REQUEST,
            ProductComplements::add($this->storeA->id, $theirs->id, $alsoTheirs->id)
        );
        $this->assertSame([], $this->rows());

        // Control: the store that really owns it may do exactly this.
        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeB->id, $theirs->id, $alsoTheirs->id)
        );
    }

    /**
     * A ROW WRITTEN BEFORE THE GUARD EXISTED STILL CANNOT REACH A SHOP FRONT.
     *
     * The read side does not trust the write side. `PRD-005`'s own fixed-bundle half is the
     * precedent: the write side was guarded first and an unscoped READ went on rendering
     * historical rows on a **public** page for another two days. So the row is planted RAW here,
     * bypassing `add()` entirely, which is the only way to test a read-side predicate.
     */
    #[Test]
    public function test_a_raw_row_naming_another_stores_product_renders_nothing_to_a_shopper(): void
    {
        $mine = $this->product($this->storeA, 'My phone');
        $theirs = $this->product($this->storeB, 'Their case');
        $alsoMine = $this->product($this->storeA, 'My case');

        DB::table(ProductComplements::TABLE)->insert([
            ['store_id' => $this->storeA->id, 'product_id' => $mine->id, 'complement_product_id' => $theirs->id, 'position' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $this->storeA->id, 'product_id' => $mine->id, 'complement_product_id' => $alsoMine->id, 'position' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $shown = ProductComplements::forStorefront($this->storeA->id, $mine->id);

        $this->assertCount(1, $shown, 'the foreign target is dropped by the read');
        $this->assertSame((int) $alsoMine->id, (int) $shown[0]->id, 'and the store\'s own target still renders');
    }

    /**
     * THE MERCHANT CAN STILL SEE AND REMOVE SUCH A ROW.
     *
     * `chosenFor()` LEFT JOINs with the store predicate **on the join**, so an unresolvable target
     * arrives with a null name rather than vanishing. Hiding it would leave a row that only this
     * screen can clear with no way to clear it — the merchant would see a suggestion count that
     * does not match the list.
     */
    #[Test]
    public function test_an_unresolvable_row_is_visible_to_the_merchant_and_removable(): void
    {
        $mine = $this->product($this->storeA, 'My phone');
        $theirs = $this->product($this->storeB, 'Their case');

        DB::table(ProductComplements::TABLE)->insert([
            'store_id' => $this->storeA->id, 'product_id' => $mine->id,
            'complement_product_id' => $theirs->id, 'position' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $chosen = ProductComplements::chosenFor($this->storeA->id, $mine->id);

        $this->assertCount(1, $chosen);
        $this->assertNull($chosen[0]['name'], 'the name is never guessed');
        $this->assertSame((int) $theirs->id, $chosen[0]['product_id']);

        $this->assertSame(
            ProductComplements::REMOVED,
            ProductComplements::remove($this->storeA->id, $mine->id, $theirs->id)
        );
        $this->assertSame([], $this->rows());
    }

    /**
     * A CRAFTED REMOVE NAMING ANOTHER STORE'S ROW DELETES NOTHING, and says so.
     *
     * `remove()` carries three predicates — store, parent, target — so the pair alone is not the
     * key. Without the store predicate this would delete store B's row while telling store A it
     * had succeeded.
     */
    #[Test]
    public function test_a_remove_cannot_reach_another_stores_row(): void
    {
        $theirPhone = $this->product($this->storeB, 'Their phone');
        $theirCase = $this->product($this->storeB, 'Their case');

        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeB->id, $theirPhone->id, $theirCase->id)
        );

        $this->assertSame(
            ProductComplements::NOT_CHOSEN,
            ProductComplements::remove($this->storeA->id, $theirPhone->id, $theirCase->id)
        );
        $this->assertCount(1, $this->rows(), 'store B still has its row');
    }

    /**
     * A NULL OR UNPARSEABLE STORE RESOLVES NOTHING RATHER THAN EVERYTHING.
     *
     * This is `null_tenant => 'open'` written out by hand. Where no tenant resolves the global
     * scope adds **no predicate at all**, so a service that leaned on the scope would answer with
     * the whole platform's rows for a caller who resolved nothing. Here both reads are empty and
     * both writes refuse.
     */
    #[Test]
    public function test_an_unresolved_store_gets_nothing_rather_than_everything(): void
    {
        $mine = $this->product($this->storeA, 'My phone');
        $alsoMine = $this->product($this->storeA, 'My case');

        ProductComplements::add($this->storeA->id, $mine->id, $alsoMine->id);
        $this->assertCount(1, $this->rows(), 'premise: there is a row to be over-served');

        foreach ([null, '', 'abc', 0, -1, '5abc'] as $store) {
            $this->assertSame([], ProductComplements::chosenFor($store, $mine->id), var_export($store, true));
            $this->assertSame([], ProductComplements::forStorefront($store, $mine->id), var_export($store, true));
            $this->assertSame([], ProductComplements::candidatesFor($store, $mine->id), var_export($store, true));
            $this->assertSame(0, ProductComplements::countFor($store, $mine->id), var_export($store, true));
            $this->assertSame(ProductComplements::BAD_REQUEST, ProductComplements::add($store, $mine->id, $alsoMine->id));
            $this->assertSame(ProductComplements::BAD_REQUEST, ProductComplements::remove($store, $mine->id, $alsoMine->id));
        }

        $this->assertCount(1, $this->rows(), 'and nothing was written or deleted along the way');
    }

    /**
     * `'5abc'` IS NOT PRODUCT 5.
     *
     * `.claude/skills/store-syria-laravel-tenancy` §4: `is_numeric` accepts `'5.9'` and rejects
     * `'5abc'`, while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?` comparison — so the two
     * disagree exactly where it matters. `filter_var(..., FILTER_VALIDATE_INT)` is the parse, and
     * this case drives the string the engine would otherwise accept.
     */
    #[Test]
    public function test_an_identifier_that_only_starts_with_digits_is_not_that_row(): void
    {
        $mine = $this->product($this->storeA, 'My phone');
        $alsoMine = $this->product($this->storeA, 'My case');

        $this->assertSame(
            ProductComplements::BAD_REQUEST,
            ProductComplements::add($this->storeA->id, $mine->id, $alsoMine->id . 'abc')
        );
        $this->assertSame(
            ProductComplements::BAD_REQUEST,
            ProductComplements::add($this->storeA->id, $mine->id, $alsoMine->id . '.9')
        );
        $this->assertSame([], $this->rows());

        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeA->id, $mine->id, (string) $alsoMine->id),
            'control: the same id as a plain numeric string is accepted'
        );
    }

    /**
     * AN ORPHAN PRODUCT — `store_id` NULL — BELONGS TO NOBODY AND CANNOT BE SUGGESTED.
     *
     * `products.store_id` is `nullable()` and 70 vendored modules write the table, so the row shape
     * exists. It matters here because Laravel's `where($column, null)` is NOT a comparison that
     * matches nothing: `Builder::where()` rewrites a null value to `whereNull()`, so any predicate
     * built from a null store SELECTS every orphan row instead of none. `isProductOfStore()` asks
     * about the ROW and compares its own `store_id`, which answers false for an orphan whatever the
     * caller's store is; this case pins that, and the companion case in
     * `Tests\Feature\Merchant\ComplementaryProductScreenTest` pins the controller's half.
     */
    #[Test]
    public function test_a_product_with_no_store_cannot_be_suggested_or_offered(): void
    {
        $mine = $this->product($this->storeA, 'My phone');

        $orphan = Product::forceCreate([
            'name' => 'Orphan product',
            'slug' => 'orphan-product',
            'price' => 10,
            'product_stock' => 1,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => null,
            'created_by' => 1,
        ]);

        $this->assertSame(
            ProductComplements::NOT_THIS_STORE,
            ProductComplements::add($this->storeA->id, $mine->id, $orphan->id)
        );
        $this->assertSame(
            ProductComplements::BAD_REQUEST,
            ProductComplements::add($this->storeA->id, $orphan->id, $mine->id),
            'and it cannot be the PARENT either'
        );
        $this->assertSame([], $this->rows());

        $this->assertArrayNotHasKey(
            (int) $orphan->id,
            ProductComplements::candidatesFor($this->storeA->id, $mine->id),
            'nor is it offered in the picker'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // the merchant's own statement
    // ---------------------------------------------------------------------------------------------

    /** A PRODUCT CANNOT COMPLEMENT ITSELF, and that is its own reason rather than a generic refusal. */
    #[Test]
    public function test_a_product_cannot_be_its_own_complement(): void
    {
        $mine = $this->product($this->storeA, 'My phone');

        $this->assertSame(
            ProductComplements::ITSELF,
            ProductComplements::add($this->storeA->id, $mine->id, $mine->id)
        );
        $this->assertSame([], $this->rows());
    }

    /** THE SAME PAIR TWICE IS REFUSED BEFORE IT REACHES THE UNIQUE KEY, so the merchant gets a sentence. */
    #[Test]
    public function test_the_same_pair_twice_is_refused_by_reason(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');

        $this->assertSame(ProductComplements::ADDED, ProductComplements::add($this->storeA->id, $phone->id, $case->id));
        $this->assertSame(ProductComplements::ALREADY_CHOSEN, ProductComplements::add($this->storeA->id, $phone->id, $case->id));
        $this->assertCount(1, $this->rows());
    }

    /**
     * THE RELATIONSHIP HAS A DIRECTION, AND THE SERVICE NEVER WRITES THE MIRROR ROW.
     *
     * A phone suggests a case; a case does not have to suggest the phone — a merchant who wants
     * both says so twice, which is the behaviour they can predict. A service that helpfully wrote
     * the mirror would put a £900 phone under a £9 case on every shop front.
     */
    #[Test]
    public function test_adding_a_complement_does_not_write_the_mirror_row(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');

        ProductComplements::add($this->storeA->id, $phone->id, $case->id);

        $this->assertCount(1, $this->rows());
        $this->assertSame([], ProductComplements::chosenFor($this->storeA->id, $case->id));

        // And the merchant may state it the other way too, which is the point of the direction.
        $this->assertSame(ProductComplements::ADDED, ProductComplements::add($this->storeA->id, $case->id, $phone->id));
        $this->assertCount(2, $this->rows());
    }

    /**
     * THE LIST HAS A CEILING, because it renders on a public page and the cost of an unbounded
     * one lands on every shopper rather than on the merchant who wrote it.
     */
    #[Test]
    public function test_the_list_is_capped_and_the_refusal_says_so(): void
    {
        $phone = $this->product($this->storeA, 'Phone');

        for ($i = 0; $i < ProductComplements::MAX_PER_PRODUCT; $i++) {
            $extra = $this->product($this->storeA, 'Accessory ' . $i);
            $this->assertSame(ProductComplements::ADDED, ProductComplements::add($this->storeA->id, $phone->id, $extra->id));
        }

        $overflow = $this->product($this->storeA, 'One too many');

        $this->assertSame(ProductComplements::FULL, ProductComplements::add($this->storeA->id, $phone->id, $overflow->id));
        $this->assertCount(ProductComplements::MAX_PER_PRODUCT, $this->rows());

        // The ceiling is PER PRODUCT, not per store: a full product must not block the next one.
        $tablet = $this->product($this->storeA, 'Tablet');
        $this->assertSame(ProductComplements::ADDED, ProductComplements::add($this->storeA->id, $tablet->id, $overflow->id));
    }

    /**
     * THE SHOPPER SEES THE MERCHANT'S ORDER, not insertion order and not `inRandomOrder()`.
     *
     * This is the whole difference from `packages/workdo/FrequentlyProduct`, whose strip is
     * `Product::where('category_id', …)->inRandomOrder()->limit($limit)` — the same category, a new
     * answer on every page view, and no merchant input but a count.
     */
    #[Test]
    public function test_the_storefront_order_is_the_merchants_order(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');
        $charger = $this->product($this->storeA, 'Charger');
        $cable = $this->product($this->storeA, 'Cable');

        foreach ([$case, $charger, $cable] as $accessory) {
            ProductComplements::add($this->storeA->id, $phone->id, $accessory->id);
        }

        $this->assertSame(
            ['Case', 'Charger', 'Cable'],
            array_map(static fn ($p): string => $p->name, ProductComplements::forStorefront($this->storeA->id, $phone->id))
        );

        $this->assertSame(
            ProductComplements::REORDERED,
            ProductComplements::reorder($this->storeA->id, $phone->id, [
                $cable->id => 1,
                $case->id => 2,
                $charger->id => 3,
            ])
        );

        $this->assertSame(
            ['Cable', 'Case', 'Charger'],
            array_map(static fn ($p): string => $p->name, ProductComplements::forStorefront($this->storeA->id, $phone->id))
        );
    }

    /**
     * A REORDER FORM IS NOT AN ADD DOOR.
     *
     * A key that is not already on this product's list is IGNORED rather than inserted. This is
     * the shape `CLAUDE.md` records at `BusinessSettings`, which wrote `$request->all()` into
     * `settings` and so took every posted name — and here the posted name would be a PRODUCT ID,
     * including another tenant's.
     *
     * **WHAT THIS CASE DOES AND DOES NOT KILL, MEASURED RATHER THAN CLAIMED.** `reorder()` defends
     * the property TWICE — a known-key pre-filter and a statement that is an `update()` rather
     * than an upsert — and two redundant guards cannot be told apart by any test, because removing
     * either one leaves the other doing the work. Mutation run, this file against
     * `ProductComplements`:
     *
     *   - drop the pre-filter alone ...................... SURVIVED (the statement still updates)
     *   - make the statement an upsert alone ............. SURVIVED (the pre-filter still filters)
     *   - do BOTH ........................................ KILLED, here
     *
     * The redundancy is deliberate and is not being removed to make a mutation score look better;
     * the honest statement is that this case pins the OUTCOME and that the outcome has two causes.
     * {@see self::test_a_reorder_cannot_move_another_stores_row} is in exactly the same position
     * and records the same measurement.
     */
    #[Test]
    public function test_a_reorder_cannot_insert_a_row_it_was_not_given(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');
        $neverChosen = $this->product($this->storeA, 'Never chosen');
        $theirs = $this->product($this->storeB, 'Their case');

        ProductComplements::add($this->storeA->id, $phone->id, $case->id);

        ProductComplements::reorder($this->storeA->id, $phone->id, [
            $case->id => 7,
            $neverChosen->id => 1,
            $theirs->id => 2,
            'nonsense' => 3,
        ]);

        $rows = $this->rows();

        $this->assertCount(1, $rows, 'only the row that was already there survives');
        $this->assertSame((int) $case->id, (int) $rows[0]->complement_product_id);
        $this->assertSame(7, (int) $rows[0]->position, 'and the one key that WAS known really moved');
    }

    /**
     * A REORDER CANNOT REACH ANOTHER STORE'S ROW EITHER.
     *
     * Defended twice again, and measured the same way: dropping the store predicate from the
     * UPDATE alone SURVIVES (the pre-filter's own `where('store_id', …)` has already made `$known`
     * empty for the wrong store), dropping the pre-filter alone SURVIVES (the UPDATE's predicate
     * holds), and dropping BOTH is KILLED by this case.
     */
    #[Test]
    public function test_a_reorder_cannot_move_another_stores_row(): void
    {
        $theirPhone = $this->product($this->storeB, 'Their phone');
        $theirCase = $this->product($this->storeB, 'Their case');

        ProductComplements::add($this->storeB->id, $theirPhone->id, $theirCase->id);
        $before = (int) $this->rows()[0]->position;

        ProductComplements::reorder($this->storeA->id, $theirPhone->id, [$theirCase->id => 99]);

        $this->assertSame($before, (int) $this->rows()[0]->position);
    }

    /**
     * AN UNPUBLISHED PRODUCT IS NOT OFFERED TO A SHOPPER, BUT IS STILL ON THE MERCHANT'S LIST.
     *
     * Two different questions. Without the `status` filter, withdrawing a product from sale would
     * leave it advertised on every page that suggested it with a card whose link 404s; without the
     * merchant still seeing it, they could not tell why their suggestion had stopped appearing.
     */
    #[Test]
    public function test_an_unpublished_complement_is_hidden_from_shoppers_and_shown_to_the_merchant(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $live = $this->product($this->storeA, 'Live case');
        $draft = $this->product($this->storeA, 'Draft case', status: 0);

        ProductComplements::add($this->storeA->id, $phone->id, $live->id);
        ProductComplements::add($this->storeA->id, $phone->id, $draft->id);

        $this->assertSame(
            ['Live case'],
            array_map(static fn ($p): string => $p->name, ProductComplements::forStorefront($this->storeA->id, $phone->id))
        );

        $chosen = ProductComplements::chosenFor($this->storeA->id, $phone->id);

        $this->assertCount(2, $chosen);
        $this->assertSame([1, 0], array_map(static fn (array $r): ?int => $r['status'], $chosen));
    }

    /**
     * THE PICKER NEVER OFFERS AN OPTION WHOSE ONLY OUTCOME IS A REFUSAL.
     *
     * Not a security control — the handler re-asks whether the posted id names a row of this store,
     * because a `<select>` is a suggestion to the browser and not a constraint on the post. It is a
     * usability one, and it is asserted so that the two cannot be confused later: the candidate
     * list excludes the parent, excludes what is already chosen, and excludes every other tenant.
     */
    #[Test]
    public function test_the_candidate_list_is_this_stores_unchosen_products(): void
    {
        $phone = $this->product($this->storeA, 'Phone');
        $case = $this->product($this->storeA, 'Case');
        $charger = $this->product($this->storeA, 'Charger');
        $this->product($this->storeB, 'Their case');

        ProductComplements::add($this->storeA->id, $phone->id, $case->id);

        $candidates = ProductComplements::candidatesFor($this->storeA->id, $phone->id);

        $this->assertSame(['Charger'], array_values($candidates));
        $this->assertSame([(int) $charger->id], array_map('intval', array_keys($candidates)));
    }
}
