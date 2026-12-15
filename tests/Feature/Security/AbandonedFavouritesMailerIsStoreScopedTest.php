<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Utility;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` — THE ABANDONED-FAVOURITES MAIL SECTION READ EVERY STORE'S FAVOURITES.
 * =================================================================================================
 *
 * `Utility::replaceVariables()` builds `{wishlist_table}` from
 * `Wishlist::where('customer_id', $user_id)->get()` — one predicate, and not a tenant one.
 * `Wishlist` appears in NO `config/tenancy.php` `scoped_models` entry and registers NO global
 * scope, so there was nothing to lean on; the method's own `$store` argument was already in scope
 * and unused by this read.
 *
 * WHY THIS IS REGISTERED AS LATENT AND NOT AS A LIVE LEAK, stated first so the rest is not read as
 * more than it is: `replaceVariables()` has exactly one caller — `Utility::sendEmailTemplate()` —
 * and it passes FOUR arguments, so `$user_id` defaults to **0** on every live path. No customer has
 * id 0, the collection is always empty, and the block has therefore never executed in production.
 * `test_the_live_call_shape_renders_no_favourites_at_all` pins that premise, because without it
 * every other case here could be read as evidence of a live leak that does not exist.
 *
 * WHAT THE FIX IS THEREFORE FOR: the moment anybody passes a real customer id — the obvious next
 * change to this mailer, and the reason the parameter exists — the section would have listed
 * favourites the shopper saved on OTHER merchants' storefronts inside one merchant's email. A
 * customer row belongs to one store, so a cross-store favourite needs a cross-store WRITE to
 * exist; `Wishlist::WishCount()` carried the same omission and the same lane closed it, which is
 * why the row is modelled here rather than assumed impossible.
 *
 * TWO MORE DEFECTS IN THE SAME BLOCK, both only reachable with a real customer id and both closed:
 * the gate counted the wishlist while the loop iterated `$obj` — the BASKET payload — so the
 * section would have printed the wrong products under a "favourites" heading; and a favourite whose
 * product the merchant has since deleted dereferenced null.
 *
 * THAT LAST ONE IS *NOT* A FATAL ERROR AND THIS SUITE SAID IT WAS. Measured on PHP 8.3:
 * `null->name` is a **warning** that evaluates to `''`, and `get_file(null)` returns its argument
 * for an empty path. So the real symptom is a BLANK ROW in a customer's email — an image with an
 * empty `src` and no name — which is worse to diagnose than a crash and invisible to any assertion
 * that only reads the names it expects to find. The row COUNT is what catches it, and the claim is
 * corrected here rather than left standing, because a mutation run is what refuted it.
 *
 * THE TRAPS THIS SUITE IS BUILT AROUND:
 *
 * - **Every wishlist read is `withoutGlobalScopes()`-free on purpose**: `Wishlist` has no scope, so
 *   a plain `Wishlist::count()` here IS the table. The models that would need the escape hatch
 *   (`Customer`) are read through explicit ids.
 * - **Neither store is id 1 and neither owner is user 1**, so a handler filtering by the wrong
 *   number cannot pass by coincidence.
 * - **The two stores' products carry the SAME name**, so an assertion on a product name could not
 *   pass by reading the right store's row for the wrong reason — each name is made unique per
 *   store only by its suffix, and the case asserts both directions.
 */
class AbandonedFavouritesMailerIsStoreScopedTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Customer $shopper;

    private Product $ownFavourite;

    private Product $foreignFavourite;

    /** A product of store A, favourited on store B's storefront — the row-predicate's own case. */
    private Product $ownProductForeignRow;

    /** A product of store B, in a row recorded against store A — the product-predicate's case. */
    private Product $foreignProductOwnRow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTenant('wm-burn-one');
        $this->makeTenant('wm-burn-two');

        $this->storeA = $this->makeTenant('wm-store-a');
        $this->storeB = $this->makeTenant('wm-store-b');

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'A',
            'email' => 'shopper-wm@example.test',
            'password' => bcrypt('x'),
            'store_id' => $this->storeA->id,
            'created_by' => $this->storeA->created_by,
        ]);

        $this->ownFavourite = $this->product($this->storeA, 'Brass lamp');
        $this->foreignFavourite = $this->product($this->storeB, 'Brass lamp');
        $this->ownProductForeignRow = $this->product($this->storeA, 'Copper lamp');
        $this->foreignProductOwnRow = $this->product($this->storeB, 'Copper lamp');

        /*
         * FOUR ROWS, AND THE TWO INCOHERENT ONES ARE THE POINT. The two predicates this slice adds
         * -- one on the wishlist row, one on the product it names -- are EACH sufficient against a
         * plainly foreign favourite, so a suite driven only by rows 1 and 2 passes with either one
         * removed. That was measured: the first version of this file was green against both
         * single-predicate mutants. Rows 3 and 4 separate them, and each shape is reachable by the
         * cross-store write that `Wishlist::WishCount()`'s own missing limb implies -- a storefront
         * handler taking the product from input and the store from somewhere else.
         */
        $this->favourite($this->storeA, $this->ownFavourite);
        $this->favourite($this->storeB, $this->foreignFavourite);
        $this->favourite($this->storeB, $this->ownProductForeignRow);
        $this->favourite($this->storeA, $this->foreignProductOwnRow);

        $this->assertSame(4, Wishlist::count(), 'premise: the four favourites were not all '
            . 'written, so an isolation assertion over them would be vacuous');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    private function makeTenant(string $slug): Store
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

        return $store;
    }

    private function product(Store $store, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name . ' of ' . $store->slug,
            'slug' => Str::slug($name) . '-' . $store->id,
            'price' => 50.00,
            'product_stock' => 3,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function favourite(Store $store, Product $product): Wishlist
    {
        return Wishlist::forceCreate([
            'customer_id' => $this->shopper->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
        ]);
    }

    /** The section as the mailer renders it, for a given store and customer id. */
    private function favouritesSection(Store $store, int $customerId): string
    {
        return Utility::replaceVariables(
            '{wishlist_table}',
            ['app_name' => $store->name],
            $store,
            Crypt::encrypt(0),
            $customerId
        );
    }

    // ---------------------------------------------------------------------------------------------
    // cases
    // ---------------------------------------------------------------------------------------------

    /**
     * THE PREMISE THAT MAKES THIS A LATENT DEFECT AND NOT A LIVE ONE.
     *
     * The one caller passes four arguments, so `$user_id` is 0 and the section is the `'-'`
     * default. Asserted rather than described, because the whole severity judgement rests on it —
     * and because a later change that starts passing a customer id should land on a suite that
     * says what that changes.
     */
    #[Test]
    public function test_the_live_call_shape_renders_no_favourites_at_all(): void
    {
        $rendered = Utility::replaceVariables(
            '{wishlist_table}',
            ['app_name' => $this->storeA->name],
            $this->storeA,
            Crypt::encrypt(0)
        );

        $this->assertSame('-', trim($rendered), 'the live four-argument call renders a favourites '
            . 'table, so the defect this suite grades as latent is live and the grading is wrong');
    }

    /** ONE STORE'S MAIL LISTS ONE STORE'S FAVOURITES. */
    #[Test]
    public function test_the_section_lists_only_the_favourites_of_the_store_being_mailed(): void
    {
        $sectionA = $this->favouritesSection($this->storeA, $this->shopper->id);

        $this->assertStringContainsString($this->ownFavourite->name, $sectionA,
            'the store\'s own favourite is missing, so the assertion below would pass on an empty '
            . 'table');
        $this->assertStringNotContainsString($this->foreignFavourite->name, $sectionA,
            'another merchant\'s storefront favourite was listed in this merchant\'s email');

        // AND THE OTHER DIRECTION, so this cannot pass because the predicate names store A.
        $sectionB = $this->favouritesSection($this->storeB, $this->shopper->id);

        $this->assertStringContainsString($this->foreignFavourite->name, $sectionB);
        $this->assertStringNotContainsString($this->ownFavourite->name, $sectionB);
    }

    /**
     * THE TABLE IS BUILT FROM THE ROWS THE GATE COUNTED.
     *
     * The gate counted the wishlist and the loop iterated `$obj`. With a real customer id and a
     * basket payload, the section printed the BASKET. Driven with an `$obj` naming a product that
     * is NOT a favourite: if the loop still read `$obj`, that product's name would appear.
     */
    #[Test]
    public function test_the_table_is_the_favourites_and_not_the_basket_payload(): void
    {
        $inTheBasket = $this->product($this->storeA, 'Wool rug');

        $rendered = Utility::replaceVariables(
            '{wishlist_table}',
            [
                'app_name' => $this->storeA->name,
                'basket' => [(object) ['product_id' => $inTheBasket->id, 'qty' => 1]],
            ],
            $this->storeA,
            Crypt::encrypt(0),
            $this->shopper->id
        );

        $this->assertStringContainsString($this->ownFavourite->name, $rendered);
        $this->assertStringNotContainsString($inTheBasket->name, $rendered,
            'the favourites section listed a product from the payload rather than from the '
            . 'customer\'s favourites');
    }

    /**
     * A ROW RECORDED AGAINST ANOTHER STOREFRONT IS NOT LISTED HERE, EVEN WHEN THE PRODUCT IS OURS.
     *
     * This is the case the ROW predicate alone answers: the product belongs to store A, so the
     * product-level predicate admits it, and only `wishlists.store_id` says the shopper saved it
     * while browsing store B. Without the row predicate it appears in store A's mail — which is
     * the defect, stated at its narrowest.
     */
    #[Test]
    public function test_a_row_recorded_against_another_storefront_is_not_listed_here(): void
    {
        $this->assertSame($this->storeA->id, (int) $this->ownProductForeignRow->store_id,
            'premise: the product is not store A\'s, so the product predicate would answer this '
            . 'case and it would not be about the row predicate at all');

        $this->assertStringNotContainsString(
            $this->ownProductForeignRow->name,
            $this->favouritesSection($this->storeA, $this->shopper->id),
            'a favourite the shopper saved on another merchant\'s storefront was listed in this '
            . 'merchant\'s email'
        );
    }

    /**
     * AND A ROW NAMING ANOTHER STORE'S PRODUCT IS NOT LISTED EITHER.
     *
     * The mirror image, and the case the PRODUCT predicate alone answers: `wishlists.store_id`
     * says store A, so the row predicate admits it, and only the product's own `store_id` says it
     * is another merchant's goods. Without the product predicate, store A's email advertises store
     * B's product.
     */
    #[Test]
    public function test_a_row_naming_another_stores_product_is_not_listed(): void
    {
        $this->assertSame($this->storeB->id, (int) $this->foreignProductOwnRow->store_id,
            'premise: the product is not store B\'s, so this case is not about the product '
            . 'predicate');

        $this->assertStringNotContainsString(
            $this->foreignProductOwnRow->name,
            $this->favouritesSection($this->storeA, $this->shopper->id),
            'another store\'s product was listed in this store\'s email'
        );
    }

    /**
     * THE TABLE HOLDS EXACTLY THE ROWS IT SHOULD — counted, not sampled.
     *
     * Three of the four fixture rows must be excluded, and a "does not contain" assertion is
     * satisfied by a row that renders BLANK. That is the real symptom of the null dereference this
     * slice also closed: an image with an empty `src` and an empty name, which no name assertion
     * can see.
     */
    #[Test]
    public function test_the_table_holds_exactly_the_rows_it_should(): void
    {
        $section = $this->favouritesSection($this->storeA, $this->shopper->id);

        $this->assertSame(2, substr_count($section, '<tr>'), 'the favourites table does not hold '
            . 'exactly one header row and one product row — count: ' . substr_count($section, '<tr>'));
    }

    /**
     * A FAVOURITE WHOSE PRODUCT IS GONE IS SKIPPED, AND LEAVES NO BLANK ROW BEHIND.
     *
     * `Product::where('id', …)->first()` is null for a deleted product and the next line read
     * `->cover_image_path` off it. MEASURED on PHP 8.3 rather than assumed: that is a warning
     * evaluating to `''`, not a crash, so the shopper got a row with no image and no name. Asserted
     * by COUNT for exactly that reason — a blank row contains none of the strings a name assertion
     * looks for.
     */
    #[Test]
    public function test_a_favourite_whose_product_is_gone_is_skipped(): void
    {
        $this->favourite($this->storeA, $this->product($this->storeA, 'Removed'));

        Product::where('name', 'Removed of ' . $this->storeA->slug)->delete();

        $rendered = $this->favouritesSection($this->storeA, $this->shopper->id);

        $this->assertStringContainsString($this->ownFavourite->name, $rendered,
            'a favourite with no product stopped the whole section from rendering');
        $this->assertStringNotContainsString('Removed of ', $rendered);

        $this->assertSame(2, substr_count($rendered, '<tr>'), 'the deleted favourite left a blank '
            . 'row in the email — an image with an empty src and no name');
    }

    /**
     * AND THE MODEL REALLY HAS NO SCOPE TO LEAN ON — the premise behind every case above.
     *
     * If `Wishlist` were scoped, the fix would be redundant and these cases would pass without it.
     * Measured against the booted container in both directions, as
     * `ClaudeMdScopedModelClaimTest` does for the whole table.
     */
    #[Test]
    public function test_wishlist_carries_no_tenant_scope(): void
    {
        $this->assertSame([], array_keys((new Wishlist())->getGlobalScopes()),
            'Wishlist now registers a global scope, so this suite is measuring something else');

        $this->assertNotContains(Wishlist::class, config('tenancy.scoped_models', []),
            'Wishlist is now allowlisted, which would change what the handler predicate is for');
    }
}
