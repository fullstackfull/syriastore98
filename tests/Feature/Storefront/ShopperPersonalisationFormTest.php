<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductAttributeOption;
use App\Models\ProductCustomisation;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
use App\Support\Commerce\GuestBasketIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-003` — THE SHOPPER'S END OF PRODUCT PERSONALISATION, DRIVEN AS A JOURNEY.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * WHAT WAS THERE BEFORE THIS SLICE, measured and recorded because the gap is the point:
 * `product_customisations` and `product_customisation_values` shipped on 2026-12-05 with a merchant
 * screen, a service, a migration and a mutation roster — and `ProductCustomisations::record()`,
 * `forCart()`, `forOrder()` and `attachCartToOrder()` had **ZERO callers in `app/`**. A merchant
 * could declare that a mug takes an engraving and no shopper could ever type one. That is the
 * owner directive's §9 case exactly: *"a controller plus a table is not a finished feature"*.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **EVERY ROW ASSERTION IS RAW `DB::table()`.** `Cart` IS in `config/tenancy.php`'s
 *    `scoped_models`, so a `Cart::where(...)` in a test answers against whichever tenant happens to
 *    be resolved rather than against the table — `CLAUDE.md` records a cart test that reported a
 *    store-B row deleted while the raw table still held it. `product_customisation_values` is not
 *    scoped, but it is read raw too, so the file has one rule rather than two.
 *
 * 2. **EVERY REFUSAL IS KEYED ON ITS REASON, NEVER ON A STATUS.** Both doors answer `302` for
 *    success and for refusal, and the writer answers HTTP **200** with `status: 0` for a refusal
 *    (`Utility::error()`), so a status assertion here would be satisfied by anything. The success
 *    cases assert the ROW; the refusal cases assert the SENTENCE and that nothing was written.
 *
 * 3. **EVERY ABSENCE CASE HAS A POSITIVE CONTROL.** A form that never rendered would satisfy "no
 *    form for a plain product", "no file field" and "no add-to-cart button beside it" all at once,
 *    so each of those drives a second fixture in which the thing IS present.
 *
 * 4. **THE WRITER'S GATE IS DRIVEN THROUGH THE WRITER'S OWN ROUTE, not through the new door.** The
 *    door judges for presentation; the writer judges as the control. A test that only drove the
 *    door would pass with the writer's gate deleted — and then a shopper adding the same product
 *    from a product card would bypass every required field. `product.cart` is driven directly for
 *    exactly that reason.
 *
 * 5. **A SHOPPER SIGNED IN WITH `actingAs($c, 'customers')` IS NOT A PRODUCTION SHOPPER** — it also
 *    makes `customers` the DEFAULT guard, which `getCurrentStore()` and `StoreScope` read, so a
 *    tenant resolves that never resolves in production. {@see asAShopper()} puts `web` back and
 *    asserts it is empty.
 *
 * 6. **NEITHER STORE UNDER TEST IS STORE 1, AND NEITHER STORE'S ID IS ITS OWNER'S** — two throwaway
 *    tenants are built first, so "the route's store", "store 1" and "its owner's id" are three
 *    different numbers and a wrong-store mutant cannot survive by coincidence.
 *
 * 7. **THE TABLES' PRESENCE IS A PREMISE, ASSERTED.** `ProductCustomisations::available()` answers
 *    false where the migration has not run, and every method then returns empty — so without this
 *    premise a green run could mean "the feature is absent" rather than "the feature works".
 */
class ShopperPersonalisationFormTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Product $mug;

    private Product $plain;

    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /* `CLAUDE.md` §6: with `APP_DEBUG` on the debug bar injects nodes a DOM census counts. The
           setting is the control, never a subtracted constant. */
        config(['app.debug' => false]);

        $this->makeTenant('pf-burn-one', 'en');
        $this->makeTenant('pf-burn-two', 'en');

        $this->storeA = $this->makeTenant('pf-store-a', 'en')[1];
        $this->storeB = $this->makeTenant('pf-store-b', 'ar')[1];

        $this->mug = $this->product($this->storeA, 'Engraved mug');
        $this->plain = $this->product($this->storeA, 'Plain mug');

        $this->guestCookie = 'personalise' . bin2hex(random_bytes(8));

        $this->assertTrue(
            GuestBasketIdentity::isUsable($this->guestCookie),
            'premise: the test\'s own guest identifier is of a shape the basket refuses'
        );

        $this->assertTrue(
            ProductCustomisations::available(),
            'premise: the PRD-003 tables are absent, so every case here would be measuring the '
            . 'feature\'s absence rather than the feature'
        );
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

    private function product(Store $store, string $name, array $overrides = []): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'pf-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Mugs ' . $store->slug, 'status' => 1]
        );

        return Product::forceCreate(array_merge([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 100.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $overrides));
    }

    private function field(Store $store, Product $product, array $overrides = []): ProductCustomisation
    {
        return ProductCustomisation::forceCreate(array_merge([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'type' => CustomisationFieldType::TEXT,
            'label' => 'Engraving',
            'help_text' => null,
            'required' => 1,
            'position' => 1,
            'status' => 1,
            'max_length' => 20,
            'options' => null,
        ], $overrides));
    }

    private function asAShopper(Store $store): Customer
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $store->slug,
            'email' => 'shopper-' . $store->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');

        return $customer;
    }

    // ---------------------------------------------------------------------------------------------
    // oracles
    // ---------------------------------------------------------------------------------------------

    private function productPage(Store $store, Product $product): string
    {
        $response = $this->withCookie('cart', $this->guestCookie)
            ->get('/' . $store->slug . '/product/' . $product->slug);

        $response->assertStatus(200);

        return $response->getContent();
    }

    /**
     * JUST THE PERSONALISATION SECTION OF A RENDERED PAGE.
     *
     * `CLAUDE.md`: scope the search to the block. The product page carries the SHIPPED variant
     * chooser (`front_end/common/product/variant.blade.php`, whose selects are in a form that
     * posts to nothing) and two product grids whose cards have their own add-to-cart buttons — so
     * a page-wide assertion for `varint[Colour]` or for a cart button is satisfied by markup this
     * slice did not write. Measured: a mutation that removed the chooser from the posting form
     * SURVIVED a page-wide assertion.
     */
    private function personalisationSection(string $html): string
    {
        $start = strpos($html, 'data-ss-section="product-personalisation"');

        if ($start === false) {
            return '';
        }

        $end = strpos($html, '</section>', $start);

        return $end === false ? substr($html, $start) : substr($html, $start, $end - $start);
    }

    /** Every basket line of this guest, read raw and in insertion order. */
    private function lines(): array
    {
        return DB::table('carts')
            ->where('cookie_session_id', $this->guestCookie)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** Every answer row, read raw: `customisation_id => value`, for one basket line. */
    private function answers(int $cartId): array
    {
        return DB::table('product_customisation_values')
            ->where('cart_id', $cartId)
            ->orderBy('id')
            ->pluck('value', 'customisation_id')
            ->all();
    }

    private function personalise(Store $store, Product $product, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->withCookie('cart', $this->guestCookie)
            ->from('/' . $store->slug . '/product/' . $product->slug)
            ->post('/' . $store->slug . '/personalise/' . $product->id . '/add', $body);
    }

    // =============================================================================================
    // the page: what a shopper is offered
    // =============================================================================================

    #[Test]
    public function test_a_product_with_no_customisation_field_renders_no_form_at_all(): void
    {
        $this->field($this->storeA, $this->mug);

        $plainPage = $this->productPage($this->storeA, $this->plain);
        $mugPage = $this->productPage($this->storeA, $this->mug);

        $this->assertStringNotContainsString('data-ss-section="product-personalisation"', $plainPage,
            'a product nobody has personalised must render the page it rendered before this feature');

        $this->assertStringContainsString('data-ss-section="product-personalisation"', $mugPage,
            'PREMISE: the form never renders at all, so the absence above proves nothing');
    }

    #[Test]
    public function test_the_form_renders_the_merchants_label_help_text_and_ceiling(): void
    {
        $field = $this->field($this->storeA, $this->mug, [
            'label' => 'Name to engrave',
            'help_text' => 'Up to twenty letters, no emoji please.',
            'max_length' => 20,
        ]);

        $page = $this->productPage($this->storeA, $this->mug);

        $this->assertStringContainsString('Name to engrave', $page);
        $this->assertStringContainsString('Up to twenty letters, no emoji please.', $page);
        $this->assertStringContainsString('maxlength="20"', $page);
        $this->assertStringContainsString('name="customisation[' . $field->id . ']"', $page);
        $this->assertStringContainsString('ss-label__required', $page,
            'a required field must carry the design system\'s required marker');
    }

    #[Test]
    public function test_a_withdrawn_field_is_not_offered_to_the_shopper(): void
    {
        $this->field($this->storeA, $this->mug, ['label' => 'Offered thing', 'status' => 1]);
        $this->field($this->storeA, $this->mug, ['label' => 'Withdrawn thing', 'status' => 0, 'position' => 2]);

        $page = $this->productPage($this->storeA, $this->mug);

        $this->assertStringContainsString('Offered thing', $page, 'PREMISE');
        $this->assertStringNotContainsString('Withdrawn thing', $page);
    }

    #[Test]
    public function test_another_tenants_field_is_never_rendered_on_this_stores_product(): void
    {
        $theirs = $this->product($this->storeB, 'Their mug');
        $this->field($this->storeB, $theirs, ['label' => 'Their engraving']);

        // Same product id in the other store's row, so a missing store predicate would show it.
        $this->field($this->storeB, $this->mug, ['label' => 'Smuggled engraving']);
        $this->field($this->storeA, $this->mug, ['label' => 'Our engraving']);

        $page = $this->productPage($this->storeA, $this->mug);

        $this->assertStringContainsString('Our engraving', $page, 'PREMISE');
        $this->assertStringNotContainsString('Smuggled engraving', $page);
        $this->assertStringNotContainsString('Their engraving', $page);
    }

    #[Test]
    public function test_the_plain_add_to_cart_button_is_not_offered_beside_the_form(): void
    {
        /*
         * SCOPED TO THE PRODUCT'S OWN BUTTON, NOT TO THE PAGE. `addcart-btn-globaly` is also on
         * every CARD in the two product grids further down the page (the random strip and the
         * bestseller rail), so a page-wide assertion is satisfied by a rail that has nothing to do
         * with this product — the first draft of this case failed for exactly that reason, which
         * is `CLAUDE.md`'s "scope the search to the block" arriving in a product page.
         * `price-wise-btn` is on the product's own add-to-cart and on nothing else here, measured
         * in both directions below.
         */
        $plainPage = $this->productPage($this->storeA, $this->plain);

        $this->assertSame(1, substr_count($plainPage, 'price-wise-btn'),
            'PREMISE: the shipped button for the product itself is absent, or there is more than '
            . 'one of it, so the absence below is not about this feature');

        $this->field($this->storeA, $this->mug);

        $mugPage = $this->productPage($this->storeA, $this->mug);

        $this->assertSame(0, substr_count($mugPage, 'price-wise-btn'),
            'a button that cannot carry a field map must not sit beside the form that can');

        $this->assertStringContainsString('addcart-btn-globaly', $mugPage,
            'PREMISE: the product grids further down the page lost their buttons too, so the '
            . 'suppression above is wider than this product');
    }

    #[Test]
    public function test_an_out_of_stock_product_is_not_offered_a_personalisation_form(): void
    {
        /*
         * `INV-004` — no control for something the checkout will refuse. The store has to COUNT
         * stock for the question to arise at all: `SaleAvailability::forRow()`'s first clause
         * answers sellable for a store with `stock_management` off, whatever the columns say, so a
         * fixture without this setting would measure that clause instead of this rule.
         */
        Setting::forceCreate([
            'store_id' => $this->storeA->id,
            'name' => 'stock_management',
            'value' => 'on',
            'created_by' => $this->storeA->created_by,
        ]);

        $gone = $this->product($this->storeA, 'Sold out mug', [
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_status' => 'out_of_stock',
            'stock_order_status' => 'not_allow',
        ]);

        $this->field($this->storeA, $gone, ['label' => 'Engraving']);
        $this->field($this->storeA, $this->mug, ['label' => 'Engraving']);

        $this->assertStringNotContainsString(
            'data-ss-section="product-personalisation"',
            $this->productPage($this->storeA, $gone),
            'a filled-in form whose submit the writer refuses on stock is the shopper learning by '
            . 'clicking'
        );

        $this->assertStringContainsString(
            'data-ss-section="product-personalisation"',
            $this->productPage($this->storeA, $this->mug),
            'PREMISE: the form stopped rendering for a sellable product too, so the absence above '
            . 'is not about availability'
        );
    }

    #[Test]
    public function test_a_file_field_is_not_rendered_and_does_not_block_the_form(): void
    {
        $text = $this->field($this->storeA, $this->mug, ['label' => 'Engraving']);
        $file = $this->field($this->storeA, $this->mug, [
            'label' => 'Artwork upload',
            'type' => CustomisationFieldType::FILE,
            'required' => 1,
            'position' => 2,
        ]);

        $page = $this->productPage($this->storeA, $this->mug);

        $this->assertStringContainsString('name="customisation[' . $text->id . ']"', $page, 'PREMISE');
        $this->assertStringNotContainsString('name="customisation[' . $file->id . ']"', $page,
            'there is no shopper-facing collector for a file answer yet — see PersonalisationOffer');
        $this->assertStringNotContainsString('Artwork upload', $page);

        // And a REQUIRED file field must not make the product unbuyable.
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$text->id => 'For Dad'], 'qty' => 1]);

        $this->assertCount(1, $this->lines(),
            'a required file field, which has no collector, refused the add');
    }

    // =============================================================================================
    // the door: a personalised line reaches the basket
    // =============================================================================================

    #[Test]
    public function test_an_answered_field_reaches_the_basket_with_the_line(): void
    {
        $field = $this->field($this->storeA, $this->mug);

        $this->personalise($this->storeA, $this->mug, [
            'customisation' => [$field->id => 'For Dad'],
            'qty' => 2,
        ])->assertSessionHas('success');

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame((int) $this->mug->id, (int) $lines[0]->product_id);
        $this->assertSame(2, (int) $lines[0]->qty);
        $this->assertSame((int) $this->storeA->id, (int) $lines[0]->store_id);

        $this->assertSame(
            [$field->id => 'For Dad'],
            $this->answers((int) $lines[0]->id),
            'the shopper\'s answer did not reach the line it belongs to'
        );
    }

    #[Test]
    public function test_a_signed_in_shoppers_answer_is_recorded_against_their_own_line(): void
    {
        $customer = $this->asAShopper($this->storeA);
        $field = $this->field($this->storeA, $this->mug);

        $this->from('/' . $this->storeA->slug . '/product/' . $this->mug->slug)
            ->post('/' . $this->storeA->slug . '/personalise/' . $this->mug->id . '/add', [
                'customisation' => [$field->id => 'RASHID'],
                'qty' => 1,
            ])->assertSessionHas('success');

        $line = DB::table('carts')->where('customer_id', $customer->id)->first();

        $this->assertNotNull($line, 'no basket line was written for the signed-in shopper');
        $this->assertSame([$field->id => 'RASHID'], $this->answers((int) $line->id));
    }

    #[Test]
    public function test_two_different_engravings_are_two_basket_lines(): void
    {
        $field = $this->field($this->storeA, $this->mug);

        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => 'Ali'], 'qty' => 1]);
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => 'Omar'], 'qty' => 1]);

        $lines = $this->lines();

        $this->assertCount(2, $lines,
            'the second engraving merged into the first line, so the shopper is charged for two '
            . 'and receives two of whichever answer was written last');

        $this->assertSame([$field->id => 'Ali'], $this->answers((int) $lines[0]->id));
        $this->assertSame([$field->id => 'Omar'], $this->answers((int) $lines[1]->id));
        $this->assertSame(1, (int) $lines[0]->qty);
        $this->assertSame(1, (int) $lines[1]->qty);
    }

    #[Test]
    public function test_the_same_engraving_twice_is_one_line_of_two(): void
    {
        $field = $this->field($this->storeA, $this->mug);

        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => 'Ali'], 'qty' => 1]);
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => 'Ali'], 'qty' => 1]);

        $lines = $this->lines();

        $this->assertCount(1, $lines, 'two identical personalisations are one basket line');
        $this->assertSame(2, (int) $lines[0]->qty);
        $this->assertSame([$field->id => 'Ali'], $this->answers((int) $lines[0]->id));
    }

    #[Test]
    public function test_the_same_colour_in_another_casing_is_one_line(): void
    {
        $field = $this->field($this->storeA, $this->mug, [
            'label' => 'Glaze',
            'type' => CustomisationFieldType::COLOUR,
            'max_length' => 0,
            'options' => [['value' => '#ff0000', 'label' => 'Red']],
        ]);

        // `CustomisationFieldType::cleanValue()` folds a colour to one casing, so these are ONE
        // personalisation. The line-identity rule has to compare the CLEANED answers, not the
        // posted bytes, or a shopper adding the same glaze twice gets two lines of one.
        // THE ORDER MATTERS AND IT IS THE DETECTING ONE. `cleanValue()` folds to lower case, so
        // the STORED answer is `#ff0000` whichever casing arrived — and a raw comparison against a
        // SECOND post of `#ff0000` would match by luck. The upper-case post has to come second for
        // the comparison's own rule to be observable; measured, with the lower-case post second a
        // raw-comparison mutant SURVIVED this case.
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => '#ff0000'], 'qty' => 1]);
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => '#FF0000'], 'qty' => 1]);

        $lines = $this->lines();

        $this->assertCount(1, $lines, 'the same colour in two casings became two basket lines');
        $this->assertSame(2, (int) $lines[0]->qty);
        $this->assertSame([$field->id => '#ff0000'], $this->answers((int) $lines[0]->id));
    }

    #[Test]
    public function test_a_colour_swatch_is_chosen_from_the_merchants_own_list(): void
    {
        $field = $this->field($this->storeA, $this->mug, [
            'label' => 'Glaze',
            'type' => CustomisationFieldType::COLOUR,
            'max_length' => 0,
            'options' => [
                ['value' => '#ff0000', 'label' => 'Red'],
                ['value' => '#0000ff', 'label' => 'Blue'],
            ],
        ]);

        $page = $this->productPage($this->storeA, $this->mug);

        $this->assertStringContainsString('type="radio"', $page, 'a swatch list is a radio group');
        $this->assertStringContainsString('Red', $page);
        $this->assertStringContainsString('background-color: #ff0000', $page);

        $this->personalise($this->storeA, $this->mug, ['customisation' => [$field->id => '#0000ff'], 'qty' => 1]);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame([$field->id => '#0000ff'], $this->answers((int) $lines[0]->id));
    }

    // =============================================================================================
    // the refusals, each by its own reason
    // =============================================================================================

    #[Test]
    public function test_a_required_field_left_empty_refuses_the_add_and_names_the_field(): void
    {
        $field = $this->field($this->storeA, $this->mug, ['label' => 'Name to engrave']);

        $response = $this->personalise($this->storeA, $this->mug, ['customisation' => [], 'qty' => 1]);

        $response->assertSessionHasErrors(['customisation.' . $field->id]);

        $this->assertSame([], $this->lines(), 'a refused personalisation wrote a basket line');
        $this->assertSame(
            0,
            DB::table('product_customisation_values')->count(),
            'a refused personalisation wrote an answer row'
        );

        $this->assertStringContainsString(
            'Name to engrave',
            (string) session('errors')->first('customisation.' . $field->id),
            'the refusal does not name the field the shopper has to fill in'
        );
    }

    #[Test]
    public function test_an_answer_past_the_merchants_ceiling_is_refused_with_the_ceiling(): void
    {
        $field = $this->field($this->storeA, $this->mug, ['label' => 'Engraving', 'max_length' => 6]);

        $response = $this->personalise($this->storeA, $this->mug, [
            'customisation' => [$field->id => 'far too long to engrave'],
            'qty' => 1,
        ]);

        $sentence = (string) session('errors')->first('customisation.' . $field->id);

        $this->assertStringContainsString('6', $sentence,
            'a shopper told only "too long" cannot tell whether to remove one character or ten');
        $this->assertStringContainsString('Engraving', $sentence);
        $this->assertSame([], $this->lines());
    }

    #[Test]
    public function test_a_posted_field_this_product_does_not_offer_is_refused(): void
    {
        $theirs = $this->product($this->storeB, 'Their mug');
        $theirField = $this->field($this->storeB, $theirs, ['label' => 'Their engraving']);
        $mine = $this->field($this->storeA, $this->mug, ['required' => 0]);

        $response = $this->personalise($this->storeA, $this->mug, [
            'customisation' => [$theirField->id => 'smuggled'],
            'qty' => 1,
        ]);

        $response->assertSessionHasErrors(['customisation.' . $theirField->id]);

        $this->assertSame([], $this->lines());
        $this->assertSame(0, DB::table('product_customisation_values')->count());

        $this->assertStringNotContainsString(
            'Their engraving',
            (string) session('errors')->first('customisation.' . $theirField->id),
            'the refusal discloses that another tenant\'s row exists'
        );

        // PREMISE: this product's OWN field is accepted, so the refusal above is about the id and
        // not about the door being closed.
        $this->personalise($this->storeA, $this->mug, ['customisation' => [$mine->id => 'ok'], 'qty' => 1]);
        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function test_a_refused_form_comes_back_filled_in(): void
    {
        $one = $this->field($this->storeA, $this->mug, ['label' => 'Engraving', 'max_length' => 6]);
        $two = $this->field($this->storeA, $this->mug, [
            'label' => 'Gift note',
            'required' => 0,
            'position' => 2,
            'max_length' => 40,
        ]);

        $this->personalise($this->storeA, $this->mug, [
            'customisation' => [$one->id => 'far too long', $two->id => 'Happy birthday'],
            'qty' => 3,
        ])->assertSessionHasInput('customisation.' . $two->id, 'Happy birthday');

        $this->assertSame(
            '3',
            (string) session('_old_input')['qty'],
            'a refused form that resets the quantity is a shopper buying one of something they '
            . 'asked for three of'
        );
    }

    #[Test]
    public function test_the_product_must_belong_to_the_store_in_the_url(): void
    {
        $theirs = $this->product($this->storeB, 'Their mug');
        $this->field($this->storeB, $theirs, ['label' => 'Their engraving']);

        $this->withCookie('cart', $this->guestCookie)
            ->from('/' . $this->storeA->slug)
            ->post('/' . $this->storeA->slug . '/personalise/' . $theirs->id . '/add', [
                'customisation' => [],
                'qty' => 1,
            ])
            ->assertSessionHas('error');

        $this->assertSame([], $this->lines(),
            'another tenant\'s product reached this store\'s basket');
    }

    #[Test]
    public function test_a_body_key_cannot_redirect_the_add_to_another_product(): void
    {
        $field = $this->field($this->storeA, $this->mug);

        $this->personalise($this->storeA, $this->mug, [
            'customisation' => [$field->id => 'For Dad'],
            'qty' => 1,
            // The writer reads `product_id`; the route segment must win.
            'product_id' => $this->plain->id,
            'product' => $this->plain->id,
        ]);

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame((int) $this->mug->id, (int) $lines[0]->product_id,
            'the posted product_id decided the line, so the answers were judged for one product '
            . 'and written against another');
    }

    // =============================================================================================
    // the writer's own gate — the control, driven through the writer's own route
    // =============================================================================================

    #[Test]
    public function test_the_basket_writer_itself_refuses_an_unanswered_required_field(): void
    {
        $field = $this->field($this->storeA, $this->mug, ['label' => 'Name to engrave']);

        $response = $this->withCookie('cart', $this->guestCookie)
            ->post('/' . $this->storeA->slug . '/product_cart', [
                'product_id' => $this->mug->id,
                'qty' => 1,
            ]);

        // `Utility::error()` answers HTTP 200 with `status: 0` — the status is not the fact.
        $response->assertStatus(200);
        $response->assertJsonPath('status', 0);

        $this->assertStringContainsString('Name to engrave', (string) $response->json('data.message'),
            'the writer refused without saying what was missing');

        $this->assertSame([], $this->lines(),
            'the shipped add-to-cart button bypassed a required customisation field');

        // PREMISE: the same request shape works for a product with no fields, so the refusal above
        // is about the field and not about this route.
        $this->withCookie('cart', $this->guestCookie)
            ->post('/' . $this->storeA->slug . '/product_cart', [
                'product_id' => $this->plain->id,
                'qty' => 1,
            ])->assertJsonPath('status', 1);

        $this->assertCount(1, $this->lines());
    }

    #[Test]
    public function test_the_basket_writer_is_unchanged_for_a_product_with_no_fields(): void
    {
        $response = $this->withCookie('cart', $this->guestCookie)
            ->post('/' . $this->storeA->slug . '/product_cart', [
                'product_id' => $this->plain->id,
                'qty' => 3,
            ]);

        $response->assertJsonPath('status', 1);

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame(3, (int) $lines[0]->qty);
        $this->assertSame(0, DB::table('product_customisation_values')->count());
    }

    #[Test]
    public function test_an_answer_posted_to_the_writer_is_recorded_too(): void
    {
        $field = $this->field($this->storeA, $this->mug);

        $this->withCookie('cart', $this->guestCookie)
            ->post('/' . $this->storeA->slug . '/product_cart', [
                'product_id' => $this->mug->id,
                'qty' => 1,
                'customisation' => [$field->id => 'For Dad'],
            ])->assertJsonPath('status', 1);

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame([$field->id => 'For Dad'], $this->answers((int) $lines[0]->id),
            'the answers are recorded by the WRITER, so every door that reaches it records them');
    }

    // =============================================================================================
    // variants: the chooser inside the form, resolved on the server
    // =============================================================================================

    #[Test]
    public function test_a_variant_product_carries_its_chooser_inside_the_posting_form(): void
    {
        [$product, $red, ] = $this->variantProduct();
        $this->field($this->storeA, $product, ['label' => 'Engraving']);

        $page = $this->productPage($this->storeA, $product);
        $section = $this->personalisationSection($page);

        $this->assertNotSame('', $section, 'PREMISE: the form did not render at all');

        $this->assertStringContainsString('name="varint[Colour]"', $section,
            'the variant chooser is outside the posting form, so the shopper\'s choice is lost '
            . '— the shipped chooser posts to nothing');
        $this->assertStringContainsString('value="Red"', $section);
        $this->assertStringContainsString('value="Blue"', $section);
        $this->assertNotNull($red);

        $this->assertStringContainsString('name="varint[Colour]"', $page,
            'PREMISE: the page carries the shipped chooser too, so the scoped assertion above is '
            . 'measuring this form rather than the page');
    }

    #[Test]
    public function test_the_chosen_terms_resolve_to_the_variant_the_shopper_picked(): void
    {
        [$product, $red, $blue] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'varint' => ['Colour' => 'Blue'],
            'qty' => 1,
        ])->assertSessionHas('success');

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame((int) $blue->id, (int) $lines[0]->variant_id,
            'the shopper chose Blue and the basket holds ' . $lines[0]->variant_id
            . '; Red is ' . $red->id);
    }

    #[Test]
    public function test_a_combination_the_merchant_does_not_sell_is_refused_by_name(): void
    {
        [$product, , ] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'varint' => ['Colour' => 'Green'],
            'qty' => 1,
        ])->assertSessionHas('error');

        $this->assertSame([], $this->lines(), 'an unsold combination reached the basket');
        $this->assertSame(0, DB::table('product_customisation_values')->count());
    }

    #[Test]
    public function test_a_variant_product_submitted_with_no_chooser_is_refused_by_the_writer(): void
    {
        [$product, , ] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        /*
         * NO `varint` KEY AT ALL — which is what a shopper submits when the chooser rendered empty
         * (`P4-F119`: an attribute token naming no option fails closed, and an empty selector is
         * an unsellable product). The door must NOT invent a combination for them, and the writer's
         * own "Please Select a variant in a product" is the sentence that belongs to this fact.
         */
        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'qty' => 1,
        ])->assertSessionHas('error');

        $this->assertSame([], $this->lines(), 'a variant product reached the basket with no variant');
        $this->assertSame(0, DB::table('product_customisation_values')->count());

        $this->assertStringContainsString(
            'variant',
            strtolower((string) session('error')),
            'the refusal does not say that a variant has to be chosen: ' . session('error')
        );
    }

    #[Test]
    public function test_the_same_combination_in_another_casing_is_the_same_combination(): void
    {
        [$product, , $blue] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        // The merchant typed `Blue`; a client, an autofill or an older link can send ` blue `.
        // `mb_strtolower` and not `strtolower`, so the rule applies to Arabic terms too — which is
        // the normal case here and is what a byte-wise fold would leave unfolded.
        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'varint' => ['Colour' => ' blue '],
            'qty' => 1,
        ])->assertSessionHas('success');

        $lines = $this->lines();

        $this->assertCount(1, $lines);
        $this->assertSame((int) $blue->id, (int) $lines[0]->variant_id);
    }

    #[Test]
    public function test_a_chooser_left_empty_describes_no_combination(): void
    {
        [$product, , ] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        // A half-filled chooser is an unanswered question, not a different variant — and the
        // posted key is PRESENT, so the door cannot read its absence as "no variant chosen".
        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'varint' => ['Colour' => ''],
            'qty' => 1,
        ])->assertSessionHas('error');

        $this->assertSame([], $this->lines());
        $this->assertSame(0, DB::table('product_customisation_values')->count());
    }

    #[Test]
    public function test_a_wildcard_cannot_stand_in_for_a_combination(): void
    {
        [$product, , ] = $this->variantProduct();
        $field = $this->field($this->storeA, $product, ['label' => 'Engraving']);

        // `%` is a LIKE wildcard, and the shipped resolution in
        // `ProductController::product_price()` matches every variant with it. This door compares in
        // PHP, so it matches none.
        $this->personalise($this->storeA, $product, [
            'customisation' => [$field->id => 'For Dad'],
            'varint' => ['Colour' => '%'],
            'qty' => 1,
        ])->assertSessionHas('error');

        $this->assertSame([], $this->lines());
    }

    /**
     * A variant product with two colours, the merchant's own attribute, and Red as the default.
     *
     * @return array{0: Product, 1: ProductVariant, 2: ProductVariant}
     */
    private function variantProduct(): array
    {
        $attribute = ProductAttribute::forceCreate([
            'name' => 'Colour',
            'slug' => 'colour-' . $this->storeA->id,
            'store_id' => $this->storeA->id,
        ]);

        /*
         * THE ATTRIBUTE'S VOCABULARY, WITHOUT WHICH THE CHOOSER RENDERS EMPTY.
         * `VariantOptionTerms::forAttribute()` resolves each stored token against
         * `product_attribute_options` and FAILS CLOSED for a token naming no option — the
         * `P4-F119` behaviour, deliberately kept, because echoing a raw token would present a
         * choice the cart cannot resolve to a variant. A fixture without these rows therefore
         * measures the failure mode rather than the feature.
         */
        foreach (['Red', 'Blue'] as $term) {
            ProductAttributeOption::forceCreate([
                'attribute_id' => $attribute->id,
                'terms' => $term,
                'order' => 1,
                'store_id' => $this->storeA->id,
            ]);
        }

        $product = $this->product($this->storeA, 'Two tone mug', [
            'variant_product' => 1,
            'product_attribute' => json_encode([[
                'attribute_id' => $attribute->id,
                'for_variation_' . $attribute->id => 1,
                'values' => ['Red', 'Blue'],
            ]]),
        ]);

        $red = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Red',
            'sku' => 'pf-red-' . $product->id,
            'price' => 100.00,
            'stock' => 5,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'allow',
            'variation_option' => 'enabled',
            'store_id' => $this->storeA->id,
        ]);

        $blue = ProductVariant::forceCreate([
            'product_id' => $product->id,
            'variant' => 'Blue',
            'sku' => 'pf-blue-' . $product->id,
            'price' => 100.00,
            'stock' => 5,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'allow',
            'variation_option' => 'enabled',
            'store_id' => $this->storeA->id,
        ]);

        /*
         * `products.default_variant_id` IS NOT SET, AND CANNOT BE: the column is written by
         * `ProductController` and read by the product page and `Wishlist`, and NO MIGRATION IN
         * THIS REPOSITORY CREATES IT — measured, zero occurrences under `database/migrations/`. So
         * on this schema the page's `variant_id="{{ $product->default_variant_id }}"` renders
         * empty, which is why the case below asserts the chosen variant's id rather than
         * "not the default": there is no default here to be wrong about.
         */
        return [$product->fresh(), $red, $blue];
    }

    // =============================================================================================
    // bilingual
    // =============================================================================================

    #[Test]
    public function test_the_refusal_reaches_an_arabic_shopper_in_arabic(): void
    {
        $product = $this->product($this->storeB, 'Arabic mug');
        $field = $this->field($this->storeB, $product, ['label' => 'النقش']);

        $this->withCookie('cart', $this->guestCookie)
            ->from('/' . $this->storeB->slug . '/product/' . $product->slug)
            ->post('/' . $this->storeB->slug . '/personalise/' . $product->id . '/add', [
                'customisation' => [],
                'qty' => 1,
            ]);

        $sentence = (string) session('errors')->first('customisation.' . $field->id);

        $this->assertStringContainsString('النقش', $sentence,
            'the merchant\'s own label must reach the shopper verbatim, in the merchant\'s language');

        $this->assertSame(
            1,
            preg_match('/\p{Arabic}/u', str_replace('النقش', '', $sentence)),
            'the sentence around the label is not Arabic: ' . $sentence
        );
    }
}
