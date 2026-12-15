<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Models\ProductCustomisationValue;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `PRD-003` — A CUSTOMISATION THAT BELONGS TO A PRODUCT, AND AN ANSWER THAT BELONGS TO A LINE.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *              Variants, options, and text/file/colour customisations
 *
 * `tests/Unit/Commerce/PrdCustomisationAndCollectionsTest` measured what was there before: the
 * vendored `AdditionalFieldInCheckout` collects text ONCE PER ORDER
 * (`checkout_additional_fields(order_id, field_name, value)`) and `CheckoutAttachment` stores ONE
 * file per order (`checkout_attachments(product_order_id, attachment)`). Neither has a product
 * column, so two personalised items in one basket could not each carry their own engraving or
 * their own artwork. Both modules are vendored and not edited.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE IS FOR, CASE BY CASE
 * -------------------------------------------------------------------------------------------------
 *
 *   PER PRODUCT      two products in one basket each carry their OWN answers — the case the old
 *                    order-level tables could not express at all, and the one that proves the
 *                    gap is closed rather than moved.
 *   PER TENANT       `Product` is not in `config/tenancy.php`'s `scoped_models`, so the scope adds
 *                    no predicate for any principal; a field or an answer is reachable by id from
 *                    any tenant unless the service writes the predicate. Driven here.
 *   THE SNAPSHOT     renaming or withdrawing a field must not rewrite what a past order says.
 *   THE OPTION SET   an answer that is not one of the merchant's offered swatches is refused, and
 *                    refused BY NAME, so "it was rejected" and "it was rejected for this reason"
 *                    are not the same assertion.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY REFUSAL IS ASSERTED WITH ITS REASON
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *a refusal asserted without its reason* is one of the seventeen ways a test passes for
 * the wrong reason — "nothing was stored" is also what a crash, an earlier rule or a missing
 * fixture produces. `ProductCustomisations::record()` therefore returns the reason per field and
 * every negative below names the one it is a case for; a mutant that changes WHICH rule refuses,
 * rather than whether, is caught.
 */
class ProductCustomisationAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_A = 301;

    private const STORE_B = 402;

    private function product(int $storeId, string $name): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $storeId . '-' . mt_rand(1000, 9999),
            'store_id' => $storeId,
            'created_by' => 1,
            'price' => 10,
            'product_stock' => 5,
            'track_stock' => 1,
            'status' => 1,
        ]);
    }

    private function field(int $storeId, int $productId, array $attributes = []): ProductCustomisation
    {
        return ProductCustomisation::forceCreate(array_merge([
            'store_id' => $storeId,
            'product_id' => $productId,
            'type' => CustomisationFieldType::TEXT,
            'label' => 'Engraving',
            'required' => false,
            'position' => 0,
            'status' => 1,
        ], $attributes));
    }

    // -------------------------------------------------------------------------------------
    //  THE PREMISE
    // -------------------------------------------------------------------------------------

    public function test_the_tables_exist(): void
    {
        $this->assertTrue(ProductCustomisations::available());
    }

    public function test_the_old_order_level_tables_are_untouched(): void
    {
        /*
         * A PREMISE ABOUT THE GAP ITSELF. If either vendored table had gained a product column,
         * the per-product work would be duplicated rather than new, and `PRD-003`'s disposition
         * would be a different one. Asserted so that the claim in this file's header cannot decay.
         */
        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('checkout_attachments', 'product_id'),
            'checkout_attachments has gained a product column. PRD-003 may now have two '
            . 'implementations; read both before adding to either.'
        );
        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('checkout_additional_fields', 'product_id')
        );
    }

    // -------------------------------------------------------------------------------------
    //  PER PRODUCT — the gap PRD-003 names
    // -------------------------------------------------------------------------------------

    public function test_two_products_in_one_basket_each_carry_their_own_answers(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $shirt = $this->product(self::STORE_A, 'Shirt');

        $mugField = $this->field(self::STORE_A, $mug->id, ['label' => 'Engraving']);
        $shirtField = $this->field(self::STORE_A, $shirt->id, ['label' => 'Name on back']);

        $one = ProductCustomisations::record(self::STORE_A, $mug->id, 11, [$mugField->id => 'For Dad']);
        $two = ProductCustomisations::record(self::STORE_A, $shirt->id, 12, [$shirtField->id => 'RASHID']);

        $this->assertSame([], $one['errors'], 'PREMISE: the first line was accepted');
        $this->assertSame([], $two['errors'], 'PREMISE: the second line was accepted');

        $this->assertSame(
            ['For Dad'],
            ProductCustomisations::forCart(self::STORE_A, 11)->pluck('value')->all()
        );
        $this->assertSame(
            ['RASHID'],
            ProductCustomisations::forCart(self::STORE_A, 12)->pluck('value')->all()
        );

        $this->assertSame(
            2,
            DB::table('product_customisation_values')->count(),
            'PREMISE: two rows exist, so each answer above is a filter and not an empty table.'
        );
    }

    public function test_a_field_belongs_to_one_product_and_is_not_offered_on_another(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $shirt = $this->product(self::STORE_A, 'Shirt');

        $this->field(self::STORE_A, $mug->id, ['label' => 'Engraving']);

        $this->assertCount(1, ProductCustomisations::forProduct(self::STORE_A, $mug->id));
        $this->assertCount(
            0,
            ProductCustomisations::forProduct(self::STORE_A, $shirt->id),
            'the whole gap PRD-003 names is that a customisation was NOT per product'
        );
    }

    public function test_a_withdrawn_field_is_not_offered_but_its_past_answers_survive(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 21, [$field->id => 'For Dad']);

        $field->update(['status' => 0]);

        $this->assertCount(
            0,
            ProductCustomisations::forProduct(self::STORE_A, $mug->id),
            'a withdrawn field must stop being offered'
        );

        $this->assertSame(
            ['For Dad'],
            ProductCustomisations::forCart(self::STORE_A, 21)->pluck('value')->all(),
            'withdrawing a field must not erase what a shopper already asked for — that is the '
            . 'reason `status` exists instead of a delete.'
        );
    }

    // -------------------------------------------------------------------------------------
    //  THE SNAPSHOT
    // -------------------------------------------------------------------------------------

    public function test_renaming_a_field_does_not_rewrite_a_past_answer(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, ['label' => 'Engraving']);

        ProductCustomisations::record(self::STORE_A, $mug->id, 31, [$field->id => 'For Dad']);

        $this->assertSame(
            'Engraving',
            ProductCustomisations::forCart(self::STORE_A, 31)->first()->label_snapshot
        );

        $field->update(['label' => 'Personalisation']);

        $this->assertSame(
            'Engraving',
            ProductCustomisations::forCart(self::STORE_A, 31)->first()->label_snapshot,
            'a merchant reading a two-year-old order must see the words the shopper saw'
        );
    }

    // -------------------------------------------------------------------------------------
    //  TENANCY — Product is not scoped, so the service's own predicate is the whole control
    // -------------------------------------------------------------------------------------

    public function test_another_tenant_cannot_read_this_stores_fields(): void
    {
        $mine = $this->product(self::STORE_A, 'Mug');
        $this->field(self::STORE_A, $mine->id);

        $this->assertCount(
            0,
            ProductCustomisations::forProduct(self::STORE_B, $mine->id),
            'the id is the same; only the store differs. Product is not in scoped_models, so '
            . 'nothing but this predicate stands between them.'
        );

        $this->assertCount(
            1,
            ProductCustomisations::forProduct(self::STORE_A, $mine->id),
            'PREMISE: the field is readable by its OWN store, so the refusal above is the '
            . 'predicate and not a missing row.'
        );
    }

    public function test_an_answer_cannot_be_recorded_against_another_tenants_field(): void
    {
        $theirProduct = $this->product(self::STORE_B, 'Their mug');
        $theirField = $this->field(self::STORE_B, $theirProduct->id);

        $result = ProductCustomisations::record(
            self::STORE_A,
            $theirProduct->id,
            41,
            [$theirField->id => 'hijack']
        );

        $this->assertSame(
            [$theirField->id => ProductCustomisations::REASON_NOT_OFFERED],
            $result['errors'],
            'the refusal must be the OWNERSHIP one. "Nothing was stored" is also what a crash or '
            . 'a missing fixture produces, so the reason is the assertion.'
        );

        $this->assertSame(
            0,
            DB::table('product_customisation_values')->count(),
            'and nothing was written, read raw so a scope cannot hide a row that was'
        );
    }

    public function test_another_tenant_cannot_read_this_stores_answers(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 51, [$field->id => 'For Dad']);

        $this->assertCount(0, ProductCustomisations::forCart(self::STORE_B, 51));
        $this->assertCount(1, ProductCustomisations::forCart(self::STORE_A, 51), 'PREMISE');
    }

    // -------------------------------------------------------------------------------------
    //  THE RULES, EACH REFUSED BY NAME
    // -------------------------------------------------------------------------------------

    public function test_a_required_field_with_no_answer_is_refused_by_name(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, ['required' => true]);

        $result = ProductCustomisations::record(self::STORE_A, $mug->id, 61, []);

        $this->assertSame(
            [$field->id => ProductCustomisations::REASON_REQUIRED],
            $result['errors']
        );
    }

    public function test_an_optional_field_with_no_answer_is_simply_absent(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $this->field(self::STORE_A, $mug->id, ['required' => false]);

        $result = ProductCustomisations::record(self::STORE_A, $mug->id, 62, []);

        $this->assertSame([], $result['errors']);
        $this->assertCount(0, ProductCustomisations::forCart(self::STORE_A, 62));
    }

    public function test_a_text_answer_past_the_merchants_ceiling_is_refused_by_name(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, ['max_length' => 10]);

        $this->assertSame(
            [$field->id => ProductCustomisations::REASON_TOO_LONG],
            ProductCustomisations::record(self::STORE_A, $mug->id, 71, [$field->id => 'far too long to engrave'])['errors']
        );

        $this->assertSame(
            [],
            ProductCustomisations::record(self::STORE_A, $mug->id, 72, [$field->id => 'ten chars!'])['errors'],
            'PREMISE: exactly the ceiling is accepted, so the refusal above is the ceiling and '
            . 'not the field'
        );
    }

    /** The ceiling counts CHARACTERS, not bytes — an Arabic engraving is not three times as long. */
    public function test_the_length_ceiling_counts_characters_and_not_bytes(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, ['max_length' => 5]);

        $this->assertSame(
            [],
            ProductCustomisations::record(self::STORE_A, $mug->id, 73, [$field->id => 'راشد'])['errors'],
            'four Arabic letters are eight bytes. A byte ceiling would refuse a name that fits, '
            . 'to Arabic-speaking merchants only, which is the kind of defect that is never '
            . 'reported in English.'
        );
    }

    public function test_a_colour_answer_must_be_one_the_merchant_offers(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, [
            'type' => CustomisationFieldType::COLOUR,
            'label' => 'Glaze',
            'options' => [['value' => '#ff0000', 'label' => 'Red'], ['value' => '#0000ff', 'label' => 'Blue']],
        ]);

        $this->assertSame(
            [],
            ProductCustomisations::record(self::STORE_A, $mug->id, 81, [$field->id => '#ff0000'])['errors']
        );

        $this->assertSame(
            [$field->id => ProductCustomisations::REASON_NOT_AN_OPTION],
            ProductCustomisations::record(self::STORE_A, $mug->id, 82, [$field->id => '#00ff00'])['errors'],
            'a colour the merchant does not make is not a colour the shopper may order'
        );
    }

    public function test_a_colour_answer_is_stored_in_one_casing(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, [
            'type' => CustomisationFieldType::COLOUR,
            'options' => [['value' => '#FF0000', 'label' => 'Red']],
        ]);

        $this->assertSame(
            [],
            ProductCustomisations::record(self::STORE_A, $mug->id, 83, [$field->id => '#ff0000'])['errors'],
            'the swatch was authored in upper case and the shopper posted lower case; both go '
            . 'through the same shared colour rule, so they are one option and not two'
        );

        $this->assertSame('#ff0000', ProductCustomisations::forCart(self::STORE_A, 83)->first()->value);

        /*
         * AND THE OTHER DIRECTION, WHICH IS THE ONE THAT ACTUALLY TESTS THE RULE.
         *
         * Above, the swatch is upper case and the SHOPPER posts lower case — so the answer needs no
         * normalising to match, and this case PASSED with `CustomisationFieldType::cleanValue()`'s
         * `RichText::cssColor($value)` replaced by a bare `return $value`. It was measuring
         * `cleanOptions()`, which has its own call, and not the answer path at all.
         *
         * A SHOPPER POSTING UPPER CASE separates them. `<input type="color">` emits `#RRGGBB` and
         * some browsers emit it upper case, so this is the realistic direction: without the shared
         * rule on the answer, `#FF0000` is not equal to the stored `#ff0000` and the shopper's own
         * colour comes back as "not one of the options" — a refusal they cannot act on, because the
         * swatch they clicked IS offered.
         *
         * `mutate-prd003-prd006-catalogue.py` carries the mutation that found this.
         */
        $this->assertSame(
            [],
            ProductCustomisations::record(self::STORE_A, $mug->id, 93, [$field->id => '#FF0000'])['errors'],
            'a shopper posting the colour in UPPER case must be accepted: the swatch they clicked '
            . 'is offered, and only the spelling differs'
        );

        $this->assertSame(
            '#ff0000',
            ProductCustomisations::forCart(self::STORE_A, 93)->first()->value,
            'and it is stored in the SAME casing as the lower-case answer above, so a storefront '
            . 'renderer comparing a stored value with an option has one spelling to handle'
        );
    }

    public function test_a_hostile_colour_is_refused_by_name(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id, [
            'type' => CustomisationFieldType::COLOUR,
            'options' => [['value' => '#ff0000', 'label' => 'Red']],
        ]);

        $this->assertSame(
            [$field->id => ProductCustomisations::REASON_UNREADABLE],
            ProductCustomisations::record(
                self::STORE_A,
                $mug->id,
                84,
                [$field->id => 'red; background: url(javascript:alert(1))']
            )['errors'],
            'refused as UNREADABLE by the shared colour rule, which is a different refusal from '
            . 'NOT_AN_OPTION — a mutant that collapses the two is caught here'
        );
    }

    public function test_an_answer_naming_a_field_of_another_product_is_refused_by_name(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $shirt = $this->product(self::STORE_A, 'Shirt');
        $shirtField = $this->field(self::STORE_A, $shirt->id, ['label' => 'Name on back']);

        $this->assertSame(
            [$shirtField->id => ProductCustomisations::REASON_NOT_OFFERED],
            ProductCustomisations::record(self::STORE_A, $mug->id, 91, [$shirtField->id => 'x'])['errors'],
            'the field exists and belongs to this store — it just is not offered on THIS product. '
            . 'Without that check a shopper could attach any field to any line.'
        );
    }

    /**
     * A REAL `orders` ROW, because the move now checks that the order is this store's.
     *
     * The two cases below used to pass a bare integer (`9001`) that no row answered to, and they
     * passed -- which is a weaker premise than it looks: a move onto an order that does not exist
     * cannot be distinguished from a move onto somebody else's. `Order::forceCreate` and not a raw
     * insert, so the model cache is flushed and the guard's own Eloquent read cannot be served a
     * pre-insert miss (CLAUDE.md records three measured false readings of exactly that shape).
     * `withoutEvents` because the order observer drives notification and refund machinery that has
     * nothing to do with a customisation answer.
     */
    private function order(int $storeId, int $id): \App\Models\Order
    {
        return \App\Models\Order::withoutEvents(fn () => \App\Models\Order::forceCreate([
            'id' => $id,
            'product_order_id' => 'PRDCAT-' . $id,
            'store_id' => $storeId,
            'product_json' => json_encode([]),
            'product_price' => 10.00,
            'final_price' => 10.00,
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
        ]));
    }

    // -------------------------------------------------------------------------------------
    //  THE CART → ORDER MOVE
    // -------------------------------------------------------------------------------------

    public function test_an_answer_moves_from_the_basket_to_the_order_as_one_row(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 101, [$field->id => 'For Dad']);

        $this->order(self::STORE_A, 9001);

        $moved = ProductCustomisations::attachCartToOrder(self::STORE_A, [101], 9001);

        $this->assertSame(1, $moved);
        $this->assertSame(
            1,
            DB::table('product_customisation_values')->count(),
            'ONE row for the whole life of an answer. A copy would be a second record that can '
            . 'disagree with the first.'
        );

        $row = DB::table('product_customisation_values')->first();
        $this->assertSame(9001, (int) $row->order_id);
        $this->assertNull($row->cart_id, 'the cart pointer is cleared, or the row answers to both');

        $this->assertSame(
            ['For Dad'],
            ProductCustomisations::forOrder(self::STORE_A, 9001)->pluck('value')->all()
        );
    }

    public function test_another_tenants_basket_lines_are_not_swept_into_this_order(): void
    {
        $mine = $this->product(self::STORE_A, 'Mug');
        $theirs = $this->product(self::STORE_B, 'Their mug');

        $mineField = $this->field(self::STORE_A, $mine->id);
        $theirsField = $this->field(self::STORE_B, $theirs->id);

        ProductCustomisations::record(self::STORE_A, $mine->id, 111, [$mineField->id => 'Mine']);
        ProductCustomisations::record(self::STORE_B, $theirs->id, 112, [$theirsField->id => 'Theirs']);

        $this->order(self::STORE_A, 9002);

        $moved = ProductCustomisations::attachCartToOrder(self::STORE_A, [111, 112], 9002);

        $this->assertSame(1, $moved, 'only this store\'s line moves, even though both ids were passed');

        $this->assertSame(
            'Theirs',
            DB::table('product_customisation_values')->where('cart_id', 112)->value('value'),
            'store B\'s answer is still on its own basket line, read raw'
        );
        $this->assertNull(
            DB::table('product_customisation_values')->where('cart_id', 112)->value('order_id')
        );
    }

    /** Re-answering one line replaces the answer rather than adding a second. */
    public function test_answering_twice_leaves_one_row(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 121, [$field->id => 'First']);
        ProductCustomisations::record(self::STORE_A, $mug->id, 121, [$field->id => 'Second']);

        $this->assertSame(1, DB::table('product_customisation_values')->where('cart_id', 121)->count());
        $this->assertSame('Second', ProductCustomisations::forCart(self::STORE_A, 121)->first()->value);
    }

    /** Clearing an optional answer removes the row rather than storing an empty one. */
    public function test_clearing_an_optional_answer_removes_the_row(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 131, [$field->id => 'First']);
        ProductCustomisations::record(self::STORE_A, $mug->id, 131, [$field->id => '   ']);

        $this->assertSame(
            0,
            DB::table('product_customisation_values')->where('cart_id', 131)->count(),
            'an empty answer is no answer: a row holding "" reads on the merchant\'s order screen '
            . 'as a field the shopper filled in with nothing.'
        );
    }

    // -------------------------------------------------------------------------------------
    //  WHAT THE MERCHANT'S ORDER SCREEN PRINTS
    // -------------------------------------------------------------------------------------

    public function test_a_file_answer_prints_its_own_name_and_not_its_path(): void
    {
        $row = new ProductCustomisationValue([
            'type_snapshot' => CustomisationFieldType::FILE,
            'file_path' => 'uploads/customisations/301/9001/artwork.png',
        ]);

        $this->assertSame('artwork.png', $row->displayValue());
    }

    /**
     * THE ORDER MUST BE THIS STORE'S, and the predicate is on the ORDER and not only on the rows.
     *
     * `Order` carries NO tenant scope and NO `scoped_models` entry, so nothing in the framework
     * compares an order id with the caller's store -- the reviewer checklist names this as its own
     * clause. The row predicate already stops another store's answers being swept up (the case
     * above), but it says nothing about the DESTINATION: without this check, store A's own answers
     * could be stamped with store B's order id, and `forOrder()` would then show store A rows
     * under an order number store A does not own while store B's read of its own order shows
     * nothing. LATENT rather than live -- no request path reaches this method yet, the checkout
     * wiring being `PRD-004`'s -- which is why it is a guard in the service the future caller will
     * trust rather than a patch at a call site that does not exist.
     */
    public function test_an_order_belonging_to_another_store_is_refused(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 131, [$field->id => 'Mine']);

        // The order exists and is perfectly real. It is just not store A's.
        $this->order(self::STORE_B, 9003);

        $moved = ProductCustomisations::attachCartToOrder(self::STORE_A, [131], 9003);

        $this->assertSame(0, $moved, 'the move was allowed onto another store\'s order');

        $row = DB::table('product_customisation_values')->where('cart_id', 131)->first();

        $this->assertNotNull($row, 'the answer was consumed by a move that should not have run');
        $this->assertNull($row->order_id, 'the answer now names an order its store does not own');
        $this->assertSame(131, (int) $row->cart_id, 'the basket pointer was cleared anyway');
    }

    /**
     * AND AN ORDER ID NO ROW ANSWERS TO IS REFUSED, which is the half a store predicate alone
     * would miss: `orders.store_id` is NULLABLE, so "the order's store matches" and "the order
     * exists" are two questions, and a guard written as a join could pass the first by finding
     * nothing. Fails closed: an answer with no order is still an answer on a basket.
     */
    public function test_an_order_that_does_not_exist_is_refused(): void
    {
        $mug = $this->product(self::STORE_A, 'Mug');
        $field = $this->field(self::STORE_A, $mug->id);

        ProductCustomisations::record(self::STORE_A, $mug->id, 141, [$field->id => 'Mine']);

        $moved = ProductCustomisations::attachCartToOrder(self::STORE_A, [141], 9004);

        $this->assertSame(0, $moved, 'the move ran against an order id with no row');
        $this->assertNull(
            DB::table('product_customisation_values')->where('cart_id', 141)->value('order_id')
        );
    }
}
