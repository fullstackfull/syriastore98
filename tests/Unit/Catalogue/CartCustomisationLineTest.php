<?php

namespace Tests\Unit\Catalogue;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CartCustomisationLine;
use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-004` — THE SNAPSHOT THE TWO CART READERS PUT ON A BASKET LINE.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * `orders.product_json` is `json_encode()` of the slice the two cart readers build, so this method
 * is the only writer of the record `CustomisationOrderLine` reads back on three screens. Nothing
 * was added to any of the nine near-copies of the checkout block.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **THE TENANT IS ASSERTED WITH A SECOND STORE THAT HAS THE SAME PRODUCT NAME AND ITS OWN
 *    FIELD.** A single-tenant fixture cannot tell "reads the row's store" from "reads whatever
 *    store is resolved": with one store those are the same number. `getCurrentStore()` reads the
 *    `web` guard, which is null for a shopper and answers for the WRONG store for a shopper who
 *    also holds a panel login, so this is the defect shape the method exists to avoid.
 *
 * 2. **THE BLANK-ROW CASE IS PLANTED RAW, BECAUSE THE DOOR CANNOT PRODUCE ONE.**
 *    `ProductCustomisations::record()` routes a blank answer to `clear()` rather than storing it,
 *    so the writer's own blank guard is only reachable from a row written by something else — a
 *    future importer, a POS path, a repaired row. A mutation that removes the guard survives every
 *    test driven through the door, which is exactly what the roster measured
 *    (`mutate-prd004-order-record.py` #5); so the row is planted with `DB::table()` and the guard
 *    is asserted directly.
 *
 * 3. **THE SNAPSHOT IS ASSERTED AFTER THE MERCHANT RENAMES THE FIELD.** A test that only checked
 *    the label is right would pass against a reader that re-read the live definition, which would
 *    silently rewrite a past receipt. The rename is what separates the two readings.
 */
class CartCustomisationLineTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private Product $mugA;

    private Product $mugB;

    private ProductCustomisation $engraving;

    private int $cartA;

    protected function setUp(): void
    {
        parent::setUp();

        // A decoy store with no merchant of its own, so the store under test does not come out
        // with store id == owner id and two wrong answers are not one number.
        [$decoy] = $this->makeTenant('cl-decoy-a');
        Store::forceCreate([
            'name' => 'Store cl-decoy-b', 'email' => 'store-cl-decoy-b@example.test',
            'slug' => 'cl-decoy-b', 'theme_id' => 'stylique',
            'created_by' => $decoy->id, 'is_active' => 1, 'default_language' => 'en',
        ]);

        [, $this->storeA] = $this->makeTenant('cl-store-a');
        [, $this->storeB] = $this->makeTenant('cl-store-b');

        $this->assertNotSame(1, (int) $this->storeA->id);
        $this->assertNotSame((int) $this->storeA->created_by, (int) $this->storeA->id);

        $this->mugA = $this->product($this->storeA);
        $this->mugB = $this->product($this->storeB);

        $this->engraving = $this->field($this->storeA, $this->mugA, 'Engraving');

        ProductCustomisations::forget();

        $this->assertTrue(ProductCustomisations::available(),
            'premise: the customisation tables are absent, so every case here measures the '
            . 'production-shaped arm rather than the feature');

        $this->cartA = $this->basketLine($this->storeA, $this->mugA);
    }

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug, 'email' => $slug . '@example.test',
            'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Store ' . $slug, 'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug, 'theme_id' => 'stylique', 'created_by' => $merchant->id,
            'is_active' => 1, 'default_language' => 'en',
        ]);

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'cl-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Kitchen', 'status' => 1]
        );

        // THE SAME NAME IN BOTH STORES — see trap 1.
        return Product::forceCreate([
            'name' => 'Blue mug',
            'slug' => 'blue-mug-' . $store->id,
            'price' => 40.00, 'product_stock' => 5, 'track_stock' => 0,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'category_id' => $category->id, 'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function field(Store $store, Product $product, string $label): ProductCustomisation
    {
        return ProductCustomisation::forceCreate([
            'store_id' => $store->id, 'product_id' => $product->id,
            'type' => CustomisationFieldType::TEXT, 'label' => $label,
            'required' => 0, 'position' => 1, 'status' => 1, 'max_length' => 40,
        ]);
    }

    private function basketLine(Store $store, Product $product): int
    {
        return DB::table('carts')->insertGetId([
            'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 40.00, 'store_id' => $store->id,
            'cookie_session_id' => 'clwriter' . bin2hex(random_bytes(8)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The loop variable the two readers hold: a real `carts` row. */
    private function row(int $cartId): object
    {
        return DB::table('carts')->where('id', $cartId)->first();
    }

    // =============================================================================================
    // what reaches the line
    // =============================================================================================

    #[Test]
    public function test_an_answered_field_reaches_the_line_as_a_label_and_a_value(): void
    {
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $this->cartA,
            [$this->engraving->id => 'For Dad']);

        /*
         * `PRICE-003` added `surcharge`, ALWAYS PRESENT AND `'0.00'` HERE. `assertSame` on the
         * whole array is deliberate and is what made the new key show up as a failure rather than
         * passing unseen: a `assertArraySubset`-shaped check would have let a key arrive on a
         * basket line with nothing to say so. The sibling case below is the other direction.
         */
        $this->assertSame([[
            'label' => 'Engraving',
            'type' => CustomisationFieldType::TEXT,
            'value' => 'For Dad',
            'file_path' => '',
            'surcharge' => '0.00',
        ]], CartCustomisationLine::forLine($this->row($this->cartA)));
    }

    /**
     * `PRICE-003` — AND A RECORDED AMOUNT REACHES THE LINE, which is what the basket then charges.
     *
     * The amount is written straight onto the answer row here rather than through
     * `ProductCustomisations::record()`, so this case measures the READER alone: `forLine()` is the
     * only thing between the stored snapshot and the money the two cart readers add. A reader that
     * dropped the key would leave every priced personalisation free, and the basket would look
     * exactly right while charging the base price.
     */
    #[Test]
    public function test_a_recorded_amount_reaches_the_line(): void
    {
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $this->cartA,
            [$this->engraving->id => 'For Dad']);

        DB::table('product_customisation_values')
            ->where('cart_id', $this->cartA)
            ->update(['surcharge' => '7.50']);

        $entries = CartCustomisationLine::forLine($this->row($this->cartA));

        $this->assertSame('7.50', $entries[0]['surcharge'],
            'the recorded amount did not reach the basket line, so a priced personalisation is '
            . 'offered, answered, recorded -- and charged nothing.');
    }

    #[Test]
    public function test_an_unanswered_line_is_an_empty_array_and_not_a_missing_key(): void
    {
        $this->assertSame([], CartCustomisationLine::forLine($this->row($this->cartA)),
            'an ordinary line must come out as `[]`, so the key is additive and no client\'s '
            . 'reading of an existing key moves.');
    }

    #[Test]
    public function test_the_label_is_the_snapshot_and_not_the_merchants_wording_today(): void
    {
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $this->cartA,
            [$this->engraving->id => 'For Dad']);

        // The merchant renames the field after the shopper answered — see trap 3.
        $this->engraving->label = 'Personalisation';
        $this->engraving->save();

        $this->assertSame('Engraving',
            CartCustomisationLine::forLine($this->row($this->cartA))[0]['label'],
            'the line reads the LIVE field definition, so renaming a field rewrites a past '
            . 'receipt. `label_snapshot` exists for exactly this.');
    }

    #[Test]
    public function test_a_blank_row_is_not_printed_as_an_answer(): void
    {
        // PLANTED RAW — see trap 2: the door routes a blank answer to `clear()` and cannot write
        // this row, so the guard is unreachable through any HTTP path.
        DB::table('product_customisation_values')->insert([
            'store_id' => $this->storeA->id,
            'customisation_id' => $this->engraving->id,
            'product_id' => $this->mugA->id,
            'cart_id' => $this->cartA,
            'order_id' => null,
            'label_snapshot' => 'Engraving',
            'type_snapshot' => CustomisationFieldType::TEXT,
            'value' => '   ',
            'file_path' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame([], CartCustomisationLine::forLine($this->row($this->cartA)),
            'a row with a label and no answer was printed as an answer. Its label alone reads to '
            . 'both the shopper and the merchant as "they chose nothing for this".');
    }

    #[Test]
    public function test_a_row_with_only_a_file_is_an_answer(): void
    {
        $artwork = $this->field($this->storeA, $this->mugA, 'Artwork');

        DB::table('product_customisation_values')->insert([
            'store_id' => $this->storeA->id,
            'customisation_id' => $artwork->id,
            'product_id' => $this->mugA->id,
            'cart_id' => $this->cartA,
            'order_id' => null,
            'label_snapshot' => 'Artwork',
            'type_snapshot' => CustomisationFieldType::FILE,
            'value' => null,
            'file_path' => 'upload/customisation/9/brief.pdf',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entries = CartCustomisationLine::forLine($this->row($this->cartA));

        $this->assertCount(1, $entries, 'an uploaded file is an answer and the only record of it '
            . 'on the order line. Dropping it loses the thing the merchant has to work from.');
        $this->assertSame('upload/customisation/9/brief.pdf', $entries[0]['file_path']);
    }

    // =============================================================================================
    // the tenant — see trap 1
    // =============================================================================================

    #[Test]
    public function test_the_store_comes_off_the_basket_row(): void
    {
        $theirField = $this->field($this->storeB, $this->mugB, 'Their engraving');
        $theirCart = $this->basketLine($this->storeB, $this->mugB);

        ProductCustomisations::record($this->storeB->id, $this->mugB->id, $theirCart,
            [$theirField->id => 'Store B answer']);
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $this->cartA,
            [$this->engraving->id => 'For Dad']);

        $this->assertSame(['For Dad'],
            array_column(CartCustomisationLine::forLine($this->row($this->cartA)), 'value'),
            'store A\'s line carries store B\'s answer.');

        $this->assertSame(['Store B answer'],
            array_column(CartCustomisationLine::forLine($this->row($theirCart)), 'value'),
            'PREMISE: store B\'s own line carries nothing, so the assertion above is about an '
            . 'unreachable fixture rather than about the predicate');
    }

    #[Test]
    public function test_a_row_with_no_store_or_no_id_carries_nothing(): void
    {
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $this->cartA,
            [$this->engraving->id => 'For Dad']);

        $complete = $this->row($this->cartA);

        $this->assertNotSame([], CartCustomisationLine::forLine($complete),
            'premise: the complete row carries nothing, so the absences below prove nothing');

        foreach ([
            'no store' => (object) ['id' => $this->cartA, 'store_id' => null],
            'no id' => (object) ['id' => null, 'store_id' => $this->storeA->id],
            'store zero' => (object) ['id' => $this->cartA, 'store_id' => 0],
            'not a row at all' => null,
            'a string' => 'carts',
            'an array' => ['id' => $this->cartA, 'store_id' => $this->storeA->id],
        ] as $case => $notARow) {
            $this->assertSame([], CartCustomisationLine::forLine($notARow), $case
                . ': an incomplete carrier produced an answer list, so a predicate ran with a '
                . 'missing limb.');
        }
    }
}
