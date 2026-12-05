<?php

namespace Tests\Feature\Merchant;

use App\Http\Controllers\ProductCustomisationController;
use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Models\User;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PRD-003 — THE MERCHANT'S CUSTOMISATION SCREEN, DRIVEN AT THE HANDLER.
 * =================================================================================================
 *
 * Every case calls the handler directly, because `routes/web.php` puts these behind
 * `['auth','xss','setlocate',…]` and a middleware that answers first makes a handler-level check
 * invisible to an HTTP test — the shape that let `PlanController::planDisable` admit a `Customer`
 * typed `super admin` behind a green gate (`GAP-307`).
 *
 * And every refusal is keyed on its REASON. "Permission denied.", "Product not found." and
 * "Customisation not found." are three different facts with one status code, and so is a
 * successful write.
 *
 * THE DOOR THIS FILE IS REALLY ABOUT: `{product}` in the path. `Product` is registered with
 * `StoreScope` and is NOT in `config/tenancy.php`'s `scoped_models`, so the scope adds NO
 * predicate for any principal — route-model binding, or a bare `Product::find($id)`, hands over
 * any tenant's product. That is the S19 stock drain and `GAP-242`/`GAP-243`. Three cases below
 * drive a foreign product id at three handlers.
 */
class ProductCustomisationScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ProductCustomisations::forget();
    }

    /** @return array{0: User, 1: int} */
    private function merchant(): array
    {
        [$user, $store] = $this->makeTenant();
        $this->grantPermission($user, 'Manage Products');
        $this->grantPermission($user, 'Edit Products');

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

    private function request(array $input): Request
    {
        $request = Request::create('/product/1/customisation', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }

    private function flash(): string
    {
        return (string) (session('error') ?? session('success') ?? '');
    }

    // ---------------------------------------------------------------------------------------------
    // The colour field type — the half of PRD-003 that was absent from both vocabularies
    // ---------------------------------------------------------------------------------------------

    /**
     * A COLOUR CUSTOMISATION CAN BE CREATED AT ALL. This is the requirement's first half: colour
     * was in neither `AdditionalField::$type` (text/password/email/number/select/textarea) nor the
     * three hand-copied `$types` arrays in `AdditionalCustomFields`, so a merchant could not ask
     * which colour to engrave in.
     */
    public function test_a_colour_customisation_can_be_created_with_its_options(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Engraved ring');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store($this->request([
            'label' => 'Band colour',
            'type' => 'colour',
            'required' => '1',
            'status' => '1',
            'options' => [
                ['value' => '#C0C0C0', 'label' => 'Silver'],
                ['value' => 'rebeccapurple', 'label' => 'Purple'],
            ],
        ]), (string) $productId);

        $this->assertSame(__('Customisation added.'), $this->flash());

        $row = DB::table('product_customisations')->where('product_id', $productId)->first();

        $this->assertNotNull($row);
        $this->assertSame('colour', $row->type);
        $this->assertSame($storeId, (int) $row->store_id);
        $this->assertSame(
            [['value' => '#c0c0c0', 'label' => 'Silver'], ['value' => 'rebeccapurple', 'label' => 'Purple']],
            json_decode((string) $row->options, true),
            'the options are cleaned through the SHARED colour rule (`RichText::cssColor()`), which '
            . 'lowercases a hex value — not through a second rule written here'
        );
    }

    /** THE AMERICAN SPELLING IS AN ALIAS, so an existing integration posting `color` still works. */
    public function test_the_american_spelling_is_accepted_and_stored_as_the_british_one(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Mug');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store($this->request([
            'label' => 'Glaze',
            'type' => 'color',
            'options' => [['value' => '#ff0000', 'label' => 'Red']],
        ]), (string) $productId);

        $this->assertSame(
            CustomisationFieldType::COLOUR,
            DB::table('product_customisations')->where('product_id', $productId)->value('type'),
            'one stored spelling, so a storefront renderer has one case to handle'
        );
    }

    /** A COLOUR WITH NO OPTIONS IS REFUSED, and the reason says what is missing. */
    public function test_a_colour_with_no_options_is_refused_by_reason(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Vase');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store($this->request([
            'label' => 'Glaze',
            'type' => 'colour',
            'options' => [['value' => 'not a colour', 'label' => 'Nope']],
        ]), (string) $productId);

        $this->assertSame(__('This customisation type needs at least one option.'), $this->flash());
        $this->assertSame(0, DB::table('product_customisations')->count());
    }

    /** AN UNKNOWN TYPE IS REFUSED RATHER THAN DEFAULTED, so a typo does not silently become text. */
    public function test_an_unknown_type_is_refused_rather_than_defaulted(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Shelf');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store($this->request([
            'label' => 'Something',
            'type' => 'password',
        ]), (string) $productId);

        $this->assertSame(__('That customisation type is not offered.'), $this->flash());
        $this->assertSame(0, DB::table('product_customisations')->count());
    }

    /**
     * THE TEXT AND FILE TYPES ARE PRODUCT-LEVEL, which is the requirement's second half. The old
     * fields were keyed on `order_id` (`checkout_additional_fields`) with one attachment row per
     * order (`checkout_attachments`), so two personalised products in one basket shared one answer.
     */
    public function test_text_and_file_customisations_belong_to_a_product(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $ring = $this->product($storeId, 'Ring');
        $plate = $this->product($storeId, 'Plate');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store(
            $this->request(['label' => 'Engraving', 'type' => 'text', 'max_length' => '40']),
            (string) $ring
        );
        (new ProductCustomisationController)->store(
            $this->request(['label' => 'Artwork', 'type' => 'file']),
            (string) $plate
        );

        $this->assertSame(
            ['Engraving'],
            DB::table('product_customisations')->where('product_id', $ring)->pluck('label')->all()
        );
        $this->assertSame(
            ['Artwork'],
            DB::table('product_customisations')->where('product_id', $plate)->pluck('label')->all(),
            'each product carries its own field, which is the whole difference from the order-level '
            . 'tables this replaces'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Tenancy
    // ---------------------------------------------------------------------------------------------

    public function test_a_field_cannot_be_added_to_another_stores_product(): void
    {
        [$merchant] = $this->merchant();
        [, $theirStore] = $this->makeTenant();
        $theirProduct = $this->product((int) $theirStore->id, 'Their lamp');

        $this->actingAs($merchant);

        (new ProductCustomisationController)->store(
            $this->request(['label' => 'Engraving', 'type' => 'text']),
            (string) $theirProduct
        );

        $this->assertSame(__('Product not found.'), $this->flash());
        $this->assertSame(
            0,
            DB::table('product_customisations')->count(),
            'nothing may be written against a product that is not the caller\'s'
        );
    }

    public function test_another_stores_field_cannot_be_edited_even_with_the_right_product(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $mine = $this->product($storeId, 'My ring');
        $theirProduct = $this->product((int) $theirStore->id, 'Their ring');

        $theirs = ProductCustomisation::forceCreate([
            'store_id' => $theirStore->id,
            'product_id' => $theirProduct,
            'type' => 'text',
            'label' => 'Their engraving',
            'required' => 0,
            'position' => 1,
            'status' => 1,
        ]);

        $this->actingAs($merchant);

        // The product id IS the caller's; only the field id is foreign. A handler that checked only
        // the product would admit this, which is why the field lookup carries both predicates.
        (new ProductCustomisationController)->update(
            $this->request(['label' => 'Stolen', 'type' => 'text']),
            (string) $mine,
            (string) $theirs->id
        );

        $this->assertSame(__('Customisation not found.'), $this->flash());
        $this->assertSame(
            'Their engraving',
            DB::table('product_customisations')->where('id', $theirs->id)->value('label')
        );
    }

    public function test_another_stores_field_cannot_be_deleted(): void
    {
        [$merchant, $storeId] = $this->merchant();
        [, $theirStore] = $this->makeTenant();

        $mine = $this->product($storeId, 'My ring');
        $theirProduct = $this->product((int) $theirStore->id, 'Their ring');

        $theirs = ProductCustomisation::forceCreate([
            'store_id' => $theirStore->id,
            'product_id' => $theirProduct,
            'type' => 'text',
            'label' => 'Their engraving',
            'required' => 0,
            'position' => 1,
            'status' => 1,
        ]);

        $this->actingAs($merchant);

        (new ProductCustomisationController)->destroy((string) $mine, (string) $theirs->id);

        $this->assertSame(__('Customisation not found.'), $this->flash());
        $this->assertSame(1, DB::table('product_customisations')->where('id', $theirs->id)->count());
    }

    /**
     * THE PLATFORM OPERATOR IS REFUSED. Same reason as the collections screen: `getCurrentStore()`
     * answers a literal `1` for a `super admin` with no `current_store`, and store 1 is a real
     * merchant's store, so an operator limb would write into somebody's live catalogue.
     */
    public function test_the_platform_operator_is_refused_and_the_reason_says_permission(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->actingAs($operator);

        (new ProductCustomisationController)->index('1');

        $this->assertSame(__('Permission denied.'), $this->flash());
    }

    /**
     * DELETING A FIELD KEEPS THE ANSWERS PAST ORDERS ALREADY GAVE.
     *
     * The two snapshot columns exist for exactly this: a merchant retiring "engraving text" must
     * not erase what past shoppers asked to have engraved, because the order record has to keep
     * saying it. Only cart-stage answers go with the field.
     */
    public function test_deleting_a_field_keeps_the_answers_already_on_orders(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Ring');

        $field = ProductCustomisation::forceCreate([
            'store_id' => $storeId,
            'product_id' => $productId,
            'type' => 'text',
            'label' => 'Engraving',
            'required' => 0,
            'position' => 1,
            'status' => 1,
        ]);

        DB::table('product_customisation_values')->insert([
            [
                'store_id' => $storeId, 'customisation_id' => $field->id, 'product_id' => $productId,
                'order_id' => 4242, 'cart_id' => null, 'label_snapshot' => 'Engraving',
                'type_snapshot' => 'text', 'value' => 'For Rashid', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'store_id' => $storeId, 'customisation_id' => $field->id, 'product_id' => $productId,
                'order_id' => null, 'cart_id' => 99, 'label_snapshot' => 'Engraving',
                'type_snapshot' => 'text', 'value' => 'Unfinished basket', 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $this->actingAs($merchant);

        (new ProductCustomisationController)->destroy((string) $productId, (string) $field->id);

        $this->assertSame(__('Customisation deleted.'), $this->flash());
        $this->assertSame(
            ['For Rashid'],
            DB::table('product_customisation_values')->pluck('value')->all(),
            'the order\'s answer survives the field it was given against; the cart\'s does not'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // The screen really renders
    // ---------------------------------------------------------------------------------------------

    /**
     * THE VIEW COMPILES AND NAMES THE COLOUR TYPE.
     *
     * A view in the `<x-*-layout>` slot shape renders perfect chrome, HTTP 200 and an EMPTY content
     * area, because the WorkDo layouts hold zero `$slot` references — so "it returned a view" is
     * not evidence that anything is on it. This reads the rendered HTML.
     *
     * THE ONLY CASE IN THIS FILE THAT GOES THROUGH THE ROUTER, and it has to: the layout calls
     * `\Request::route()->getName()`, which is null outside a routed request, so rendering the
     * returned view object directly dies in the LAYOUT with "Call to a member function getName()
     * on null" — a failure about the harness rather than about the screen. Every other case here
     * calls the handler, because a middleware that answers first hides a handler-level check; this
     * one asks a question only a real request can answer, and asserts on the page's CONTENT rather
     * than on its status code.
     */
    public function test_the_screen_renders_and_offers_the_colour_type(): void
    {
        [$merchant, $storeId] = $this->merchant();
        $productId = $this->product($storeId, 'Engraved ring');

        ProductCustomisation::forceCreate([
            'store_id' => $storeId,
            'product_id' => $productId,
            'type' => 'colour',
            'label' => 'Band colour',
            'required' => 1,
            'position' => 1,
            'status' => 1,
            'options' => [['value' => '#c0c0c0', 'label' => 'Silver']],
        ]);

        // `XSS::handle()` sends a principal to the updater's welcome screen unless this is
        // satisfied, which under RefreshDatabase means 98 pending migrations.
        $this->satisfyUpdaterGate();

        $response = $this->actingAs($merchant)
            ->get(route('product-customisation.index', $productId));

        $response->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('Band colour', $html);
        $this->assertStringContainsString(
            'Silver',
            $html,
            'the swatch is not the only signal: a colour option prints its NAME beside the swatch, '
            . 'because colour alone must not carry meaning (WCAG 1.4.1)'
        );
        $this->assertStringContainsString(
            'value="colour"',
            $html,
            'the add form must offer the colour type — the half of PRD-003 that was absent from '
            . 'both existing vocabularies'
        );
        $this->assertStringNotContainsString(
            'name="price"',
            $html,
            'NO PRICE INPUT. The customisation price is PRD-004 and belongs to another lane '
            . '(PRICE-003); an input here would commit the schema ahead of it.'
        );
    }
}
