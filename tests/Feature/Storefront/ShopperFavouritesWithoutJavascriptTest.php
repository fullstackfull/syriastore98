<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` «المفضلة» — FAVOURITES A SHOPPER CAN REACH WITHOUT JAVASCRIPT.
 * =================================================================================================
 *
 * WHAT WAS MEASURED BEFORE ANYTHING WAS BUILT, because the instruction was to measure first and
 * because three rows in this push had understated delivery and one had overstated it. The DATA and
 * its predicates were already there and already hardened (P2.5-PKG-G: the principal merged from
 * `auth('customers')` over any posted value, the customer-belongs-to-this-store comparison, the
 * explicit `products.store_id` predicate). What was missing was every shopper ACTION without
 * script:
 *
 *   1. the only control that saves a favourite is a bare `<button class="wishbtn-globaly">` on a
 *      product CARD, read by one jQuery handler in `public/assets/js/front-theme.js` and posted as
 *      JSON — with scripting off it does nothing;
 *   2. the product DETAIL page carried **no favourite control at all** — measured: zero
 *      occurrences of `wish` in `front_end/pages/product-detail.blade.php` and in the three hook
 *      stacks it renders. The one page every product has, reached from search, a category, a
 *      bundle and the complement rail, could not save the product it was about;
 *   3. `front_end/pages/wishlist.blade.php` rendered an EMPTY `div.wishlist-table-section`, with
 *      the table injected by a second request — so with scripting off a shopper's own favourites
 *      page showed no products and not even the fragment's "no records found" row.
 *
 * AND ONE DEFECT NOBODY WOULD THINK TO LOOK FOR: `Product::getInWhishlistAttribute()` fell back to
 * `auth()->user()` — the DEFAULT (`web`) guard — so a merchant or staff member browsing their own
 * storefront while signed into the panel had their **User** id compared against
 * `wishlists.customer_id`, which holds **Customer** ids. Two unrelated sequences in two tables, so
 * a merchant whose user id matched some shopper's customer id saw that stranger's favourites marked
 * on their own storefront. Display only, never a write. {@see
 * test_a_panel_login_does_not_decide_whether_a_product_is_a_favourite} is the measurement, with a
 * positive control beside it.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **EVERY PAGE READ CARRIES A PREMISE.** A followed redirect is also a 200 and the WorkDo
 *    layouts `@yield`, so {@see detailHtml()} asserts the product's own name is printed before
 *    anything is read off the page.
 * 2. **EVERY ROW ASSERTION IS RAW.** `Wishlist` carries no `StoreScope` and is absent from
 *    `config/tenancy.php`'s `scoped_models`, so an Eloquent read answers against no predicate at
 *    all here — and `Customer` IS scoped, so a `Customer::find()` in a test answers against
 *    whichever tenant happens to resolve. Counts and columns go through `DB::table()`.
 * 3. **EVERY REFUSAL IS ASSERTED BY ITS SENTENCE**, which is the writer's own, because a redirect
 *    with an `error` flash is what a missing store, a foreign product, a validator and a
 *    not-signed-in shopper all produce — four opposite facts behind one status.
 * 4. **EVERY REFUSAL HAS A POSITIVE CONTROL.** A door that refused everything would satisfy all
 *    five, so {@see assertTheSameFixtureSaves()} drives a valid save against the same fixture.
 * 5. **A SHOPPER SIGNED IN WITH `actingAs($c, 'customers')` IS NOT A PRODUCTION SHOPPER** — it also
 *    calls `shouldUse('customers')`, which makes the customer the DEFAULT guard's principal and
 *    resolves a tenant no storefront request resolves. {@see asAShopper()} puts it back and
 *    asserts it is empty.
 * 6. **THE STORE UNDER TEST IS NEITHER STORE 1 NOR ITS OWNER'S ID**, through two throwaway
 *    tenants, or "the route's store", "store 1" and "the owner's user id" are one number.
 */
class ShopperFavouritesWithoutJavascriptTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\StripsSourceComments;

    private Store $storeA;

    private Store $storeB;

    private Product $lamp;

    private Product $rug;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTenant('fav-burn-one', 'en');
        $this->makeTenant('fav-burn-two', 'en');

        [, $this->storeA] = $this->makeTenant('fav-store-a', 'en');
        [, $this->storeB] = $this->makeTenant('fav-store-b', 'ar');

        $this->lamp = $this->product($this->storeA, 'Brass lamp');
        $this->rug = $this->product($this->storeA, 'Wool rug');
        $this->foreign = $this->product($this->storeB, 'Olive soap');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug, string $language): array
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
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'fav-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Home', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 70.00,
            'product_stock' => 4,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function shopper(Store $store, string $ref = 'one'): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $ref,
            'email' => 'shopper-' . $ref . '-' . $store->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'status' => 1,
        ]);
    }

    /** Sign a shopper in the way a browser does — see trap 5 on the class. */
    private function asAShopper(Customer $customer): void
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame((int) $customer->id, (int) auth('customers')->id());
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    /**
     * The shipped product-card markup for a store, as the storefront really serves it.
     *
     * `{slug}/product-filter` is the endpoint the catalogue grid is fetched from
     * ({@see \App\Http\Controllers\HomeController::product_page_filter()}); its `html` key holds
     * the cards. Read here rather than off `{slug}/product-list`, which renders none.
     */
    private function cardFragment(Store $store): string
    {
        $response = $this->get('/' . $store->slug . '/product-filter');

        $response->assertOk();

        return (string) ($response->json('html') ?? '');
    }

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /** The product page, with the PREMISE that it really is this product's detail page. */
    private function detailHtml(Store $store, Product $product): string
    {
        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: /%s/product/%s answered %d — a followed redirect is also a page',
            $store->slug, $product->slug, $response->getStatusCode()
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString($product->name, $html,
            'premise: the detail page did not print the product name, so it rendered some other '
            . 'screen and nothing read off it means anything');

        return $html;
    }

    /** The shopper's own favourites page, with the same premise. */
    private function favouritesPage(Store $store, array $query = []): string
    {
        $response = $this->get('/' . $store->slug . '/wishlist'
            . ($query === [] ? '' : '?' . http_build_query($query)));

        $this->assertSame(200, $response->getStatusCode(),
            'the favourites page answered HTTP ' . $response->getStatusCode());

        $html = (string) $response->getContent();

        $this->assertSame(1,
            $this->document($html)->query('//*[contains(@class, "wishlist-table-section")]')->length,
            'premise: the favourites page does not carry the container the table goes in, so the '
            . 'assertions below would be about a page that has changed shape');

        return $html;
    }

    /**
     * ONLY THE TABLE, NOT THE WHOLE PAGE — AND THIS IS THE MUTATION THAT FORCED IT.
     *
     * `assertStringContainsString($product->name, $favouritesPage)` is satisfied by the HEADER
     * SEARCH `<datalist>`, which lists every product of the store on every storefront page.
     * Measured: with the server-rendered fragment removed from the handler, the isolation case
     * below still passed in BOTH directions — store A's product "present" because the header
     * names it, store B's "absent" because store A's header does not. Two assertions, neither
     * about the favourites table. Everything read off this page is read inside its container.
     */
    private function favouritesTable(Store $store, array $query = []): string
    {
        $html = $this->favouritesPage($store, $query);

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $container = (new \DOMXPath($dom))
            ->query('//*[contains(@class, "wishlist-table-section")]')
            ->item(0);

        $this->assertNotNull($container, 'premise: the favourites page lost its table container');

        $inner = '';

        foreach ($container->childNodes as $child) {
            $inner .= $dom->saveHTML($child);
        }

        return $inner;
    }

    /** @return array{0: ?\DOMElement, 1: \DOMXPath} the control on a product page */
    private function control(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//*[@data-ss-section="favourite-toggle"]');

        return [$nodes->length === 0 ? null : $nodes->item(0), $xpath];
    }

    private function save(Store $store, Product $product, string $type = 'add', array $extra = [])
    {
        return $this->from('/' . $store->slug . '/product/' . $product->slug)
            ->post('/' . $store->slug . '/favourite/toggle', array_merge([
                'product_id' => $product->id,
                'wishlist_type' => $type,
            ], $extra));
    }

    /** @return array<int, array<string, mixed>> every `wishlists` row, read RAW — see trap 2. */
    private function rows(): array
    {
        return array_map(fn ($row) => (array) $row, DB::table('wishlists')->orderBy('id')->get()->all());
    }

    /**
     * The door refused, it refused FOR THIS REASON, and it wrote nothing.
     *
     * Keyed on the writer's own sentence, because four different refusals and one validator all
     * arrive as a redirect with an `error` flash — see trap 3.
     */
    private function assertRefused($response, string $sentence): void
    {
        $response->assertSessionHas('error', $sentence);
        $response->assertSessionMissing('success');
        $this->assertSame([], $this->rows(), 'a refused save wrote a favourites row');
    }

    /**
     * THE POSITIVE CONTROL every refusal case needs — see trap 4.
     *
     * A door that refused unconditionally would satisfy every hostile case in this file.
     */
    private function assertTheSameFixtureSaves(Customer $shopper): void
    {
        $this->asAShopper($shopper);

        $this->save($this->storeA, $this->rug)
            ->assertSessionHas('success', $this->rug->name . ' has been added successfully to your wishlist.');

        $this->assertNotSame([], $this->rows(), 'the control save wrote nothing, so the refusals '
            . 'above may be about the fixture rather than about the rule');

        DB::table('wishlists')->delete();
    }

    // =============================================================================================
    // the control on the product page
    // =============================================================================================

    /**
     * A SIGNED-IN SHOPPER IS OFFERED A REAL FORM, NAMING THE PRODUCT.
     *
     * The form is the whole point: a `<button>` read by a script is not a control for a shopper
     * with scripting off, and the detail page had neither. The accessible name carries the
     * product's name, because "Add to Wishlist" on its own tells a screen-reader user nothing
     * about which product they are on.
     */
    #[Test]
    public function test_the_product_page_offers_a_signed_in_shopper_a_real_form_to_save_the_product(): void
    {
        $this->asAShopper($this->shopper($this->storeA));

        [$section, $xpath] = $this->control($this->detailHtml($this->storeA, $this->lamp));

        $this->assertNotNull($section, 'the product page offers no favourite control at all');

        $forms = $xpath->query('.//form', $section);

        $this->assertSame(1, $forms->length, 'the control is not a form, so it needs script');
        $this->assertSame('POST', strtoupper($forms->item(0)->getAttribute('method')),
            'the control is not a POST, so saving a favourite would be a state-changing GET');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/favourite/toggle',
            $forms->item(0)->getAttribute('action'),
            'the control does not post to this store\'s own favourites door');

        $values = [];

        foreach ($xpath->query('.//input[@type="hidden"]', $section) as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertSame((string) $this->lamp->id, $values['product_id'] ?? null);
        $this->assertSame('add', $values['wishlist_type'] ?? null,
            'a product that is not saved yet must offer to save it');
        $this->assertArrayHasKey('_token', $values, 'the form carries no CSRF token');

        $button = $xpath->query('.//button[@type="submit"]', $section)->item(0);

        $this->assertNotNull($button, 'the control has no submit button');
        $this->assertStringContainsString($this->lamp->name,
            trim($button->textContent) . $button->getAttribute('aria-label'),
            'the control\'s accessible name does not name the product');
        $this->assertSame('off', $button->getAttribute('data-ss-favourite-state'));
    }

    /**
     * A SIGNED-OUT SHOPPER GETS THE WAY IN, NOT A CONTROL THAT WILL REFUSE THEM.
     *
     * A favourite belongs to a customer and the writer refuses a request with no shopper, so with
     * no script a button here would look live and answer an error. The decision — a link to the
     * store's own customer login — is recorded in `CUST-005`'s row; this case is what holds it.
     */
    #[Test]
    public function test_a_signed_out_shopper_is_offered_the_login_instead_of_a_dead_control(): void
    {
        [$section, $xpath] = $this->control($this->detailHtml($this->storeA, $this->lamp));

        $this->assertNotNull($section, 'the product page offers a signed-out shopper nothing at all');
        $this->assertSame(0, $xpath->query('.//form', $section)->length,
            'a signed-out shopper is offered a form the writer will refuse');

        $link = $xpath->query('.//a[@data-ss-favourite-signin]', $section)->item(0);

        $this->assertNotNull($link, 'there is no way in for a signed-out shopper');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/login',
            $link->getAttribute('href'),
            'the link does not go to THIS store\'s customer login');
        $this->assertStringContainsString($this->lamp->name, trim($link->textContent),
            'the link does not say what it is for');
    }

    // =============================================================================================
    // the journey — save, see it, unsave, with no script anywhere
    // =============================================================================================

    /**
     * THE WHOLE NO-SCRIPT JOURNEY: the page, the save, the favourites page, the unsave.
     *
     * Every step is a form submission or a page read, and the assertions are the raw `wishlists`
     * table and the rendered pages — never a status code, because a redirect is what both arms of
     * this door produce.
     */
    #[Test]
    public function test_a_shopper_saves_sees_and_unsaves_a_favourite_with_no_script(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        /* --- the save, and the writer's own sentence --- */
        $this->save($this->storeA, $this->lamp)
            ->assertSessionHas('success', $this->lamp->name . ' has been added successfully to your wishlist.');

        $rows = $this->rows();

        $this->assertCount(1, $rows, 'the save wrote no favourites row');
        $this->assertSame((int) $shopper->id, (int) $rows[0]['customer_id']);
        $this->assertSame((int) $this->lamp->id, (int) $rows[0]['product_id']);
        $this->assertSame((int) $this->storeA->id, (int) $rows[0]['store_id'],
            'the row was written against another tenant');

        /* --- the page now offers to UNDO it, which is the state the accessor decides --- */
        [$section, $xpath] = $this->control($this->detailHtml($this->storeA, $this->lamp));

        $state = $xpath->query('.//button[@type="submit"]', $section)->item(0);

        $this->assertSame('on', $state->getAttribute('data-ss-favourite-state'),
            'the page does not know the product is already saved');

        $values = [];

        foreach ($xpath->query('.//input[@type="hidden"]', $section) as $input) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertSame('remove', $values['wishlist_type'] ?? null,
            'the control still offers to save a product that is already saved, so a shopper '
            . 'cannot undo it from the page they saved it on');

        /* --- the favourites page lists it, server-rendered, with its own remove form --- */
        $table = $this->favouritesTable($this->storeA);

        $this->assertStringContainsString($this->lamp->name, $table,
            'the favourites page does not name the product the shopper saved. It used to render '
            . 'an EMPTY container and fetch the table by script.');

        $xpath = $this->document($table);

        $remove = $xpath
            ->query('//form[.//button[@data-ss-favourite-remove="' . $this->lamp->id . '"]]')
            ->item(0);

        $this->assertNotNull($remove, 'the favourites page offers no way to remove a row without '
            . 'script');
        $this->assertSame('POST', strtoupper($remove->getAttribute('method')));

        /*
         * THE UNSAVE IS THE ROW'S OWN FORM, SUBMITTED AS A BROWSER WOULD SUBMIT IT — its action,
         * its fields, its values. Posting a hand-written `wishlist_type` here would test the door
         * and not the markup: measured, the table's hidden field pinned to `add` survived a
         * removal assertion written that way, because the test never read what the page offers.
         */
        $fields = [];

        foreach ($xpath->query('.//input', $remove) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->assertSame('remove', $fields['wishlist_type'] ?? null,
            'the row offers to ADD a product that is already saved, so submitting the form a '
            . 'shopper can see would never remove anything');
        $this->assertSame((string) $this->lamp->id, (string) ($fields['product_id'] ?? null));

        $this->from('/' . $this->storeA->slug . '/wishlist')
            ->post($remove->getAttribute('action'), $fields)
            ->assertSessionHas('success', $this->lamp->name . ' removed successfully from wishlist.');

        $this->assertSame([], $this->rows(), 'the row survived the removal');

        /* --- and the page says so, rather than nothing at all --- */
        $this->assertStringContainsString(__('No records found'), $this->favouritesTable($this->storeA),
            'an empty favourites page shows no empty-state row, which is what a blank container '
            . 'looked like before');
    }

    /**
     * REMOVING ONE FAVOURITE LEAVES THE OTHERS.
     *
     * The containment half: the door is keyed on the product, so a removal must not be a clear.
     */
    #[Test]
    public function test_removing_one_favourite_leaves_the_others(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->save($this->storeA, $this->lamp)->assertSessionHas('success');
        $this->save($this->storeA, $this->rug)->assertSessionHas('success');

        $this->assertCount(2, $this->rows(), 'premise: two favourites were not saved');

        $this->save($this->storeA, $this->lamp, 'remove')->assertSessionHas('success');

        $rows = $this->rows();

        $this->assertCount(1, $rows, 'removing one favourite removed more than one');
        $this->assertSame((int) $this->rug->id, (int) $rows[0]['product_id']);
    }

    // =============================================================================================
    // refusals — each by its own sentence, each with a positive control
    // =============================================================================================

    /** A shopper who is not signed in cannot save, and is told why in the writer's own words. */
    #[Test]
    public function test_a_signed_out_post_is_refused_in_the_writers_own_sentence(): void
    {
        $this->assertRefused(
            $this->save($this->storeA, $this->lamp),
            __('You must be logged in to add items to your wishlist.')
        );

        $this->assertTheSameFixtureSaves($this->shopper($this->storeA));
    }

    /**
     * A SHOPPER OF ANOTHER STORE CANNOT FILL A FAVOURITES LIST HERE.
     *
     * The P2.5-PKG-G comparison, driven through the new door: before it, a store-A shopper posting
     * to store B's slug wrote a `wishlists` row AND an `ActivityLog` row into store B. The new door
     * must inherit that refusal rather than route around it, which is the only thing this case is
     * really asking.
     */
    #[Test]
    public function test_a_shopper_of_another_store_is_refused_here(): void
    {
        $this->asAShopper($this->shopper($this->storeB, 'other'));

        $this->assertRefused(
            $this->save($this->storeA, $this->lamp),
            __('You must be logged in to add items to your wishlist.')
        );

        $this->assertTheSameFixtureSaves($this->shopper($this->storeA));
    }

    /**
     * ANOTHER STORE'S PRODUCT IS NOT SAVEABLE HERE, which is the predicate no scope supplies.
     *
     * `Product` carries `StoreScope` and is absent from `scoped_models`, so `isActiveFor()`
     * short-circuits and NO predicate is added for any principal — the fact behind the S19 stock
     * drain. The refusal is the writer's explicit `products.store_id` predicate and nothing else.
     */
    #[Test]
    public function test_another_stores_product_cannot_be_saved_here(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $response = $this->from('/' . $this->storeA->slug . '/product/' . $this->lamp->slug)
            ->post('/' . $this->storeA->slug . '/favourite/toggle', [
                'product_id' => $this->foreign->id,
                'wishlist_type' => 'add',
            ]);

        $this->assertRefused($response, __('Product not found.'));
        $this->assertTheSameFixtureSaves($shopper);
    }

    /** Saving the same product twice is refused by its own sentence and leaves ONE row. */
    #[Test]
    public function test_saving_the_same_product_twice_is_refused_and_leaves_one_row(): void
    {
        $this->asAShopper($this->shopper($this->storeA));

        $this->save($this->storeA, $this->lamp)->assertSessionHas('success');

        $again = $this->save($this->storeA, $this->lamp);

        $again->assertSessionHas('error', __('Product already added in Wishlist.'));
        $again->assertSessionMissing('success');

        $this->assertCount(1, $this->rows(),
            'the second save wrote a duplicate row rather than being refused');
    }

    /** A post with no action is refused by the validator, not written as a guess. */
    #[Test]
    public function test_a_post_with_no_action_is_refused(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $response = $this->from('/' . $this->storeA->slug . '/product/' . $this->lamp->slug)
            ->post('/' . $this->storeA->slug . '/favourite/toggle', [
                'product_id' => $this->lamp->id,
            ]);

        $response->assertSessionMissing('success');
        $this->assertSame([], $this->rows(), 'a post with no action wrote a row anyway');

        $this->assertTheSameFixtureSaves($shopper);
    }

    // =============================================================================================
    // the favourites page is this store's, and this shopper's
    // =============================================================================================

    /**
     * THE PAGE SHOWS THIS STORE'S FAVOURITES ONLY.
     *
     * `customers.store_id` is nullable and the `customers` guard is ONE session across every
     * storefront, so a shopper can reach two stores; `Wishlist` carries no `StoreScope` and is
     * absent from `scoped_models`, so nothing filters this but the handler's own predicate. The
     * row is planted raw against store B for a shopper with a NULL store — the shape that really
     * spans stores — and must not appear on store A's page, while store A's own row must.
     */
    #[Test]
    public function test_the_favourites_page_does_not_show_another_stores_favourites(): void
    {
        $shopper = Customer::forceCreate([
            'first_name' => 'Roaming', 'last_name' => 'Shopper',
            'email' => 'roaming-' . $this->storeA->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => null,
            'created_by' => $this->storeA->created_by,
            'status' => 1,
        ]);

        $this->asAShopper($shopper);

        foreach ([[$this->storeA, $this->lamp], [$this->storeB, $this->foreign]] as [$store, $product]) {
            DB::table('wishlists')->insert([
                'customer_id' => $shopper->id,
                'product_id' => $product->id,
                'store_id' => $store->id,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertCount(2, $this->rows(), 'premise: the two rows were not planted');

        $table = $this->favouritesTable($this->storeA);

        $this->assertStringContainsString($this->lamp->name, $table,
            'premise: store A\'s own favourite is missing, so the absence below proves nothing');
        $this->assertStringNotContainsString($this->foreign->name, $table,
            'store A\'s favourites page listed a product saved at store B');
    }

    // =============================================================================================
    // the accessor defect, and its positive control
    // =============================================================================================

    /**
     * A PANEL LOGIN DOES NOT DECIDE WHETHER A PRODUCT IS A FAVOURITE.
     *
     * `getInWhishlistAttribute()` fell back to `auth()->user()` — the DEFAULT (`web`) guard — and
     * compared a **User** id against `wishlists.customer_id`, which holds **Customer** ids. This
     * case builds exactly the collision: a merchant whose user id EQUALS the customer id of a
     * shopper who has saved this product. Before the fix, the merchant's own storefront marked that
     * stranger's favourite as theirs.
     *
     * DRIVEN OVER `HomeController::product_page_filter()`, WHICH IS WHERE THE SHIPPED CARD REALLY
     * RENDERS. `{slug}/product-list` was the obvious choice and is the wrong one, measured:
     * `HomeController::product_page()` passes NO products to its view at all — the grid is fetched
     * by JavaScript from `{slug}/product-filter`, which returns the card markup in its `html` key.
     * The list page therefore holds zero `in_wishlist` attributes for any principal, so the
     * refusal half of this case passed there for a reason that had nothing to do with the fix.
     *
     * AND THE PREMISE THAT HID IT IS WORTH NAMING: `assertStringContainsString($product->name)`
     * over a storefront page is satisfied by the HEADER SEARCH `<datalist>`, which lists every
     * product of the store on every page. A premise keyed on a product NAME proves the product
     * exists, never that anything rendered it. This one is keyed on the card attribute itself.
     *
     * The positive control below is the half that matters: the attribute must still be able to say
     * `remove` for the real shopper, or this case would pass against an accessor that always
     * answers false. Measured on the fixed accessor: merchant `add` x2, shopper `remove` x1 +
     * `add` x1.
     */
    #[Test]
    public function test_a_panel_login_does_not_decide_whether_a_product_is_a_favourite(): void
    {
        /*
         * THE COLLISION IS BUILT THE WAY PRODUCTION PRODUCES IT: the merchant who owns this store
         * is the panel user most likely to browse it, and the shopper is given THAT user's id as
         * their customer id. Built in this direction rather than by inventing a `users` row,
         * because `users.id` 1 already exists in every fixture and forcing it is a unique-key
         * violation — measured on the first run of this case.
         */
        $collider = User::findOrFail($this->storeA->created_by);

        $shopper = Customer::forceCreate([
            'id' => $collider->id,
            'first_name' => 'Shopper',
            'last_name' => 'collider',
            'email' => 'shopper-collider-' . $this->storeA->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $this->storeA->id,
            'created_by' => $this->storeA->created_by,
            'status' => 1,
        ]);

        $this->assertSame((int) $collider->id, (int) $shopper->id,
            'premise: the collision this case is about was not built');

        DB::table('wishlists')->insert([
            'customer_id' => $shopper->id,
            'product_id' => $this->lamp->id,
            'store_id' => $this->storeA->id,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($collider, 'web');

        $html = $this->cardFragment($this->storeA);

        $this->assertStringContainsString('in_wishlist="', $html,
            'premise: the card fragment rendered no wishlist control at all, so the absence below '
            . 'proves nothing');
        $this->assertStringContainsString($this->lamp->name, $html,
            'premise: the fragment did not render the saved product');
        $this->assertStringNotContainsString('in_wishlist="remove"', $html,
            'a panel login was treated as the owner of a shopper\'s favourites: the User id was '
            . 'compared against wishlists.customer_id');

        /*
         * THE POSITIVE CONTROL: the real shopper DOES see it marked.
         *
         * The panel session is ended first, because `asAShopper()` asserts the DEFAULT guard is
         * empty — the production shape — and the merchant signed in above is still in it. That
         * assertion catching this is the helper doing its job, not an obstacle: a control run with
         * a `web` principal still present would be measuring a page no shopper ever sees.
         */
        auth('web')->logout();

        $this->asAShopper($shopper);

        $this->assertStringContainsString(
            'in_wishlist="remove"',
            $this->cardFragment($this->storeA),
            'the real owner of the favourite does not see it marked either, so the assertion '
            . 'above would pass against an accessor that always answers false'
        );
    }

    /**
     * A ROW THAT NAMES ANOTHER STORE DOES NOT MARK THE PRODUCT.
     *
     * The accessor's second correction. `Wishlist` carries no `StoreScope` and is absent from
     * `config/tenancy.php`'s `scoped_models`, so nothing adds a tenant predicate for any principal
     * ({@see \App\Models\Product::getInWhishlistAttribute()} records the argument); the method now
     * compares the row's `store_id` with the product's own.
     *
     * THIS IS NOT A CROSS-TENANT READ TODAY and the case does not claim it is: a `product_id`
     * implies its store, so the product predicate alone keeps one store's shopper out of another's
     * markings. What this asserts is that a row disagreeing with its product — the shape a
     * mis-scoped writer produces, and `ActivityLog`'s docblock records a real writer that accepted
     * exactly such a foreign id — is not honoured. Without the predicate the mark would appear,
     * which is what the mutation roster measures.
     *
     * The control is the same row with its `store_id` corrected, so this cannot pass against an
     * accessor that has stopped marking anything.
     */
    #[Test]
    public function test_a_favourite_row_naming_another_store_does_not_mark_the_product(): void
    {
        $shopper = $this->shopper($this->storeA, 'crossed');

        DB::table('wishlists')->insert([
            'customer_id' => $shopper->id,
            'product_id' => $this->lamp->id,
            'store_id' => $this->storeB->id,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->asAShopper($shopper);

        $crossed = $this->cardFragment($this->storeA);

        $this->assertStringContainsString('in_wishlist="', $crossed,
            'premise: the fragment rendered no wishlist control at all');
        $this->assertStringNotContainsString('in_wishlist="remove"', $crossed,
            'a favourite row whose store_id names another store was honoured against this '
            . "store's product");

        /*
         * THE CONTROL. A raw write leaves `Cachable` Eloquent reads serving the pre-write row for
         * the rest of the test under `CACHE_STORE=array` (`CLAUDE.md` §1), and the accessor reads
         * through Eloquent, so the cache is flushed rather than hoped about.
         */
        DB::table('wishlists')
            ->where('customer_id', $shopper->id)
            ->update(['store_id' => $this->storeA->id]);
        (new \App\Models\Wishlist())->flushCache();

        $this->assertStringContainsString('in_wishlist="remove"', $this->cardFragment($this->storeA),
            'the corrected row does not mark the product either, so the assertion above would '
            . 'pass against an accessor that marks nothing');
    }

    // =============================================================================================
    // bilingual, dark mode, and the one-copy claim
    // =============================================================================================

    /** THE ARABIC STORE RENDERS THE CONTROL IN ARABIC, INSIDE AN RTL DOCUMENT. */
    #[Test]
    public function test_the_arabic_store_renders_the_control_in_arabic_and_rtl(): void
    {
        $this->asAShopper($this->shopper($this->storeB, 'arabic'));

        $html = $this->detailHtml($this->storeB, $this->foreign);

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/i', $html,
            'the Arabic store did not render a right-to-left document');

        [$section, $xpath] = $this->control($html);

        $this->assertNotNull($section, 'the Arabic product page offers no favourite control');

        $button = $xpath->query('.//button[@type="submit"]', $section)->item(0);

        $this->assertNotNull($button);

        $name = trim($button->textContent);

        $this->assertSame(
            __('Save :name to your favourites', ['name' => $this->foreign->name], 'ar'),
            $name,
            'the control is not the Arabic sentence. Measured against the ar translation of the '
            . 'same key, so an untranslated key fails here rather than shipping English into an '
            . 'Arabic storefront.'
        );
    }

    /**
     * NO COLOUR UTILITY OUTSIDE THE DARK LAYER'S MAPPED SET, AND NO PHYSICAL-DIRECTION UTILITY.
     *
     * The storefront loads the Tailwind runtime JIT CDN, so a utility is injected after the theme
     * stylesheet and wins on source order, and `public/css/storefront-appearance.css` re-points
     * only a FIXED set for dark mode — anything outside it stays light on a dark page while
     * passing every light-mode check, which is how 18 contrast failures survived a stylesheet that
     * had already been fixed. The mapped set is READ FROM THE LAYER, so a change there changes
     * this assertion, and the scan is scoped to this partial's own source rather than to a
     * rendered page, where it would answer "does this string exist anywhere".
     */
    #[Test]
    public function test_the_control_uses_only_utilities_the_dark_mode_layer_maps(): void
    {
        $source = (string) file_get_contents(
            base_path('resources/views/front_end/partials/favourite-toggle.blade.php')
        );
        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);

        preg_match_all(
            '/\.((?:text|bg|border)-(?:gray-\d{2,3}|white|black|primary))\b/',
            (string) file_get_contents(base_path('public/css/storefront-appearance.css')),
            $m
        );
        $mapped = array_unique($m[1]);

        $this->assertNotEmpty($mapped, 'premise: no mapped utility was read out of the dark layer');

        preg_match_all('/\b((?:text|bg|border)-[a-z]+-\d{2,3}|(?:text|bg)-(?:white|black))\b/', $source, $used);

        foreach (array_unique($used[1]) as $utility) {
            $this->assertContains($utility, $mapped, sprintf(
                'favourite-toggle.blade.php uses "%s", which public/css/storefront-appearance.css '
                . 'does not re-point for dark mode. Use a .ss-* design-system class instead.',
                $utility
            ));
        }

        foreach (['ltr:', 'rtl:', 'ml-', 'mr-', 'pl-', 'pr-', 'text-left', 'text-right'] as $directional) {
            $this->assertStringNotContainsString($directional, $source, sprintf(
                'favourite-toggle.blade.php uses the physical-direction utility "%s", which is '
                . 'wrong in Arabic only — the direction nobody checks first.',
                $directional
            ));
        }
    }

    /**
     * ONE COPY OF EACH VIEW, WHICH IS WHY ONE CHANGE SERVES ALL FOUR THEMES.
     *
     * `Theme::set()` prepends the active theme's directory, so a theme that holds its own copy of
     * a view wins — `CLAUDE.md` records four copies of the storefront layout for exactly this
     * reason, and a layout-level change there has to be made four times. Measured here: none of
     * the three views this feature lives in is overridden by any theme, so the single change
     * reaches stylique, greentic, techzonix and the `resources/views` fallback. If a theme ever
     * forks one of them, this case fails and names the file that needs the control too.
     */
    #[Test]
    public function test_no_theme_overrides_the_views_this_feature_lives_in(): void
    {
        $themes = glob(base_path('themes/*'), GLOB_ONLYDIR) ?: [];

        $this->assertNotEmpty($themes, 'premise: no theme directories were found at all');

        foreach ([
            'front_end/pages/product-detail.blade.php',
            'front_end/pages/wishlist.blade.php',
            'front_end/common/wish_list.blade.php',
            'front_end/partials/favourite-toggle.blade.php',
        ] as $view) {
            $this->assertFileExists(base_path('resources/views/' . $view),
                'premise: the fallback copy of ' . $view . ' is missing');

            foreach ($themes as $theme) {
                $override = $theme . '/views/' . $view;

                $this->assertFileDoesNotExist($override, sprintf(
                    '%s forks %s, so it renders instead of the shared copy and the favourite '
                    . 'control must be added there as well. `CUST-005` claims one change serves '
                    . 'every theme; this fork breaks that claim.',
                    basename($theme), $view
                ));
            }
        }
    }

    // =============================================================================================
    // the door itself
    // =============================================================================================

    /**
     * THE DOOR IS DECLARED UNDER THE NAME THE VIEWS USE, AND IT HOLDS NO WISHLIST LOGIC.
     *
     * Two claims in one case, both source-level. The first is the one a rename breaks: both views
     * build their action with `route('favourite.toggle', …)`, which throws if the name is gone, but
     * a test that only rendered a page would report that as a 500 of unknown cause.
     *
     * The second is the "one writer" claim, inverted: rather than hunt for a forbidden spelling,
     * the door's source is asserted to NAME the writer and to name none of the vocabulary a second
     * writer would need — a query builder, the model, the table, the store resolver or the guard.
     */
    #[Test]
    public function test_the_door_is_declared_and_delegates_rather_than_writing(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->getName() === 'favourite.toggle');

        $this->assertNotNull($route, 'favourite.toggle is not declared, so both views would throw');
        $this->assertContains('POST', $route->methods(),
            'the favourites door is not a POST, so saving would be a state-changing GET');

        $code = $this->sourceWithoutComments('app/Http/Controllers/FavouriteController.php');

        $this->assertStringContainsString('product_wishlist', $code,
            'the door does not call the shop\'s one favourite writer');

        /*
         * `Wishlist` alone is NOT on this list, and that is not an oversight: the door names
         * `WishlistController` to delegate to it, which is the thing this case wants to see. What
         * is forbidden is USING the model or the table — `Wishlist::`, `new Wishlist`, the table
         * name — which is the distinction between calling the writer and being one.
         */
        foreach (['DB::', 'Wishlist::', 'new Wishlist', 'wishlists', 'Product::', 'getStore(', "auth('customers')"] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, sprintf(
                'FavouriteController names "%s", so it is deciding something the writer already '
                . 'decides. Every predicate — the principal, the customer-store comparison, the '
                . 'products.store_id predicate — belongs to product_wishlist() exactly once.',
                $forbidden
            ));
        }
    }

    // =============================================================================================
    // ITEM 12 — PAGING THE FAVOURITES LIST, which this lane's own slice made necessary
    // =============================================================================================

    /**
     * SAVE `$howMany` products as favourites of `$shopper`, written through the TABLE.
     *
     * Deliberately not through the HTTP writer: this is a fixture for a listing, and driving the
     * writer 14 times would make a pagination case depend on the writer's own behaviour. Written
     * raw, so trap 2 applies — every read of the result goes through the handler, never through a
     * scoped `Wishlist::find()`.
     */
    private function saveMany(Store $store, Customer $shopper, int $howMany): array
    {
        $names = [];

        for ($i = 1; $i <= $howMany; $i++) {
            $name = 'Paged favourite ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $product = $this->product($store, $name);

            DB::table('wishlists')->insert([
                'customer_id' => $shopper->id,
                'product_id' => $product->id,
                'store_id' => $store->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $names[] = $name;
        }

        return $names;
    }

    /** How many favourite ROWS the server rendered, counted by the per-row remove control. */
    private function favouriteRowCount(Store $store, array $query = []): int
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $this->favouritesTable($store, $query),
            LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return (new \DOMXPath($dom))->query('//*[@data-ss-favourite-remove]')->length;
    }

    /** @return array<string, string> the pager's controls, keyed by their role */
    private function pager(Store $store, array $query = []): array
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $this->favouritesTable($store, $query),
            LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $found = [];

        foreach ((new \DOMXPath($dom))->query('//*[@data-ss-favourites-page]') as $node) {
            $found[$node->getAttribute('data-ss-favourites-page')] = $node->nodeName === 'a'
                ? $node->getAttribute('href')
                : trim($node->textContent);
        }

        return $found;
    }

    /**
     * THE FIRST PAGE IS A PAGE, AND THERE IS A WAY TO THE NEXT ONE.
     *
     * WHY THIS ROW EXISTS: `WishlistController::wishlist()` answered with the WHOLE list, and the
     * `CUST-005` slice above moved that list into the DOCUMENT so the page works with no script.
     * Unbounded, that is the weight of every product a shopper has ever hearted — each row an
     * image, a price, a stock badge, two buttons and a form.
     */
    #[Test]
    public function test_the_favourites_page_is_paged(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->saveMany($this->storeA, $shopper, 14);

        $this->assertSame(12, $this->favouriteRowCount($this->storeA), sprintf(
            'the favourites page rendered a number of rows that is not one page. '
            . 'WishlistController::FAVOURITES_PER_PAGE is %d.',
            \App\Http\Controllers\WishlistController::FAVOURITES_PER_PAGE
        ));

        $pager = $this->pager($this->storeA);

        $this->assertArrayHasKey('next', $pager,
            'there is no way to reach the rest of a shopper\'s own favourites');
        $this->assertArrayNotHasKey('previous', $pager, 'page 1 offers a previous page');
        $this->assertStringContainsString('/' . $this->storeA->slug . '/wishlist', $pager['next'],
            'the pager does not point at the favourites page');
        $this->assertStringContainsString('page=2', $pager['next']);
        $this->assertSame(__('Page') . ' 1 / 2', $pager['current']);
    }

    /** AND THE SECOND PAGE HOLDS THE REST, with a way back. */
    #[Test]
    public function test_the_second_page_holds_the_remaining_favourites(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $names = $this->saveMany($this->storeA, $shopper, 14);

        $this->assertSame(2, $this->favouriteRowCount($this->storeA, ['page' => 2]),
            'the second page did not hold the remaining two favourites');

        $pager = $this->pager($this->storeA, ['page' => 2]);

        $this->assertArrayHasKey('previous', $pager, 'page 2 offers no way back');
        $this->assertArrayNotHasKey('next', $pager, 'page 2 of 2 offers a third page');
        $this->assertStringContainsString('page=1', $pager['previous']);

        /*
         * THE TWO PAGES ARE DISJOINT AND TOGETHER THEY ARE THE WHOLE LIST. A paginator that
         * ignored `?page=` would answer page 1 twice and still satisfy both counts above, which
         * is why this case reads the names rather than only the sizes. Ordered by id descending,
         * so the oldest two favourites are the ones that fall onto page 2.
         */
        $second = $this->favouritesTable($this->storeA, ['page' => 2]);

        $this->assertStringContainsString($names[0], $second);
        $this->assertStringContainsString($names[1], $second);
        $this->assertStringNotContainsString($names[13], $second,
            'the second page repeated the first page\'s rows, so `?page=` is being ignored');
    }

    /** ONE PAGE OF FAVOURITES SHOWS NO PAGER — the complement, so the above is not vacuous. */
    #[Test]
    public function test_a_short_favourites_list_has_no_pager(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->saveMany($this->storeA, $shopper, 3);

        $this->assertSame(3, $this->favouriteRowCount($this->storeA));
        $this->assertSame([], $this->pager($this->storeA),
            'a shopper with three favourites is shown a pager');
    }

    /**
     * THE BADGE COUNT IS THE TOTAL, NOT THE PAGE'S SIZE.
     *
     * `front-theme.js`'s `get_wishlist()` sets `.wishlist-count` from this number, so a page count
     * here would make the header badge disagree with the list beside it — an inconsistency
     * introduced by a fix, which is the thing the handler's own comment was written about.
     */
    #[Test]
    public function test_the_fragment_endpoint_still_counts_every_favourite(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->saveMany($this->storeA, $shopper, 14);

        $response = $this->post('/' . $this->storeA->slug . '/wish-list', ['wishlist' => true]);

        $response->assertOk();
        $this->assertSame(14, $response->json('count'),
            'the endpoint reported a page size where the header badge reads a total');
        $this->assertTrue($response->json('status'));
    }

    /** A SIGNED-OUT VISITOR IS STILL ANSWERED — that branch hands the view a plain collection. */
    #[Test]
    public function test_a_signed_out_visitor_does_not_break_the_pager(): void
    {
        $response = $this->post('/' . $this->storeA->slug . '/wish-list', ['wishlist' => true]);

        $response->assertOk();
        $this->assertSame(0, $response->json('count'));
        $this->assertStringContainsString(__('No records found'), (string) $response->json('html'),
            'the signed-out branch no longer renders the fragment, which is where a paginator '
            . 'method called on a plain collection would show up');
    }

    /** ANOTHER STORE'S FAVOURITES DO NOT PAD THE PAGES. Paging must not weaken the predicate. */
    #[Test]
    public function test_another_stores_favourites_do_not_appear_in_these_pages(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->saveMany($this->storeA, $shopper, 2);

        /* The same customer id, saving at the other store — the shape the store predicate exists for. */
        $foreignProduct = $this->product($this->storeB, 'Other store favourite');

        DB::table('wishlists')->insert([
            'customer_id' => $shopper->id,
            'product_id' => $foreignProduct->id,
            'store_id' => $this->storeB->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(2, $this->favouriteRowCount($this->storeA),
            'a row belonging to another store was listed inside this store\'s favourites');
        $this->assertStringNotContainsString('Other store favourite',
            $this->favouritesTable($this->storeA));

        $response = $this->post('/' . $this->storeA->slug . '/wish-list', ['wishlist' => true]);

        $this->assertSame(2, $response->json('count'),
            'the total counted another store\'s rows, so the badge would disagree with the list');
    }

    /** THE PAGER IS TRANSLATED AND THE PAGE IS RTL on an Arabic storefront. */
    #[Test]
    public function test_the_pager_is_arabic_on_an_arabic_storefront(): void
    {
        $shopper = $this->shopper($this->storeB, 'ar-one');
        $this->asAShopper($shopper);

        $this->saveMany($this->storeB, $shopper, 14);

        $html = $this->favouritesPage($this->storeB);

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/', $html,
            'the Arabic storefront is not RTL, so no judgement about this pager means anything');

        $pager = $this->pager($this->storeB);

        $this->assertArrayHasKey('next', $pager, 'the Arabic storefront has no pager');

        $next = $this->document($this->favouritesTable($this->storeB))
            ->query('//*[@data-ss-favourites-page="next"]')
            ->item(0);

        $this->assertSame(__('Next', [], 'ar'), trim($next->textContent),
            'the pager\'s next control is not the Arabic translation');

        $nav = $this->document($this->favouritesTable($this->storeB))
            ->query('//nav[@data-ss-section="favourites-pages"]')
            ->item(0);

        $this->assertSame(__('Pagination Navigation', [], 'ar'), $nav->getAttribute('aria-label'),
            'the pager has no Arabic accessible name, so a screen reader announces it in English');
    }

    /**
     * THE LINKS POINT AT THE PAGE ROUTE, NOT AT THE FRAGMENT ENDPOINT.
     *
     * This fragment is rendered by two doors — the favourites page (GET) and `wish.list` (the POST
     * the script calls). A url built from the CURRENT request would point at the POST endpoint
     * whenever the script fetched the fragment, giving a shopper with script a pager that leads to
     * a JSON body. Asserted through the scripted door, which is the one that would be wrong.
     */
    #[Test]
    public function test_the_pager_links_work_from_the_scripted_door_too(): void
    {
        $shopper = $this->shopper($this->storeA);
        $this->asAShopper($shopper);

        $this->saveMany($this->storeA, $shopper, 14);

        $html = (string) $this->post('/' . $this->storeA->slug . '/wish-list', ['wishlist' => true])
            ->json('html');

        $next = $this->document($html)->query('//*[@data-ss-favourites-page="next"]')->item(0);

        $this->assertNotNull($next, 'the fragment the script injects carries no pager');

        $href = $next->getAttribute('href');

        $this->assertStringContainsString('/' . $this->storeA->slug . '/wishlist', $href,
            'the pager link points somewhere other than the favourites page: ' . $href);
        $this->assertStringNotContainsString('wish-list', $href,
            'the pager link points at the POST fragment endpoint, so following it from a scripted '
            . 'page would ask a shopper to read JSON: ' . $href);
    }
}
