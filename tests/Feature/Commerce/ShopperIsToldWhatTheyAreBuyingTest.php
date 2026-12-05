<?php

namespace Tests\Feature\Commerce;

use App\Models\Product;
use App\Models\Setting;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-004` + `INV-006` + `INV-009` AT THE POINT OF SALE — THE SHOPPER IS TOLD WHAT THEY ARE BUYING.
 * =================================================================================================
 *
 * Plan text, verbatim from `docs/development/master-plan/MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md`
 * §04-B:
 *
 *     INV-004  منع البيع فوق المتاح افتراضياً.          prevent selling above available BY DEFAULT
 *     INV-006  الطلب المسبق الاختياري والصريح.          optional and EXPLICIT pre-order
 *     INV-009  عدم اعتبار المخزون السالب متاحاً للبيع الفوري.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEASURED DEFECT THIS CLOSES, which is one `@if` and is shopper-facing
 * -------------------------------------------------------------------------------------------------
 *
 * `resources/views/front_end/pages/product-detail.blade.php` decided the whole label on
 *
 *     @if ($product->track_stock == 0 && $product->stock_status == 'out_of_stock')
 *
 * so **every product that counts its stock printed "In Stock"** — at `product_stock = 0`, and at
 * `product_stock = -3`. `StorefrontSeo::availabilityFor()` mirrors that same condition deliberately
 * (*"a crawler reading `InStock` off a page that says the opposite would be reading a
 * contradiction"*), so the structured data advertised the same thing to Google.
 *
 * Three decisions were invisible there at once:
 *
 *   `INV-004`  The engine refuses the order — `PaymentController::assertStockAvailable()` since the
 *              owner's `J74` — but the page invited the shopper to buy and the refusal arrived at
 *              checkout as `{status: 0}`. "By default" was true in the writer and absent in the shop.
 *   `INV-006`  A product whose merchant HAS given explicit permission to order beyond stock looked
 *              identical to one in stock. "Optional and explicit" has two halves and only the
 *              merchant's half was built (`BackorderPolicy`, `J58`); the shopper was never told.
 *   `INV-009`  A negative column was printed as availability.
 *
 * -------------------------------------------------------------------------------------------------
 * BACKORDER, NOT "PRE-ORDER", AND THE WORD IS A RULING RATHER THAN A PREFERENCE
 * -------------------------------------------------------------------------------------------------
 *
 * The owner's `J58` of 2026-12-02: *"Pre-order and ordinary backorder are independent explicit
 * permissions. Enabling one must not enable the other."* `products.stock_order_status` is the
 * BACKORDER permission; the vendored `PreOrder` module's release-date feature is the other thing,
 * on its own store-level tables, and the oversell decider reads neither of its signals.
 * `PHASE-04-J58-PREORDER-BACKORDER-INDEPENDENCE.md` records that the Arabic product form had
 * translated the backorder hint with the pre-order word and that it was corrected to
 * «الطلبات الخلفية». The shopper-facing strings here use that same vocabulary, so the storefront
 * cannot re-introduce on the shop side the conflation `J58` removed from the admin side.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO COMPATIBILITY CLAUSES, BOTH DRIVEN, BECAUSE EITHER WOULD STOP SALES IF GOT WRONG
 * -------------------------------------------------------------------------------------------------
 *
 *   A STORE THAT DOES NOT MANAGE STOCK. `PaymentController::assertCartAvailable()` returns early
 *   unless the store's `stock_management` setting is `'on'`, so for such a store NOTHING is refused
 *   and "In Stock" is the truthful answer. A label that said otherwise would show "Out of Stock" on
 *   a product the shop will happily sell.
 *
 *   A PRODUCT THAT DOES NOT TRACK STOCK. `track_stock = 0` is the merchant saying *do not count
 *   this product's units*; its availability is `stock_status` and never `product_stock`, which is
 *   the clause `BackorderPolicy::permitsOversell()` carries for the engine. Applying a stock
 *   comparison to one would stop every sale of every untracked product.
 *
 * -------------------------------------------------------------------------------------------------
 * A VARIANT PRODUCT IS LEFT EXACTLY AS IT WAS, AND THAT IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * For `variant_product = 1` the sellable figure is on the chosen VARIANT's row, and
 * `public/assets/js/front-theme.js` already replaces `.stock_status`'s markup from the price
 * endpoint when a shopper picks one. Deciding the server-rendered label from the parent's own
 * `product_stock` would mislabel every variant product whose parent column is 0 while its variants
 * hold stock — a regression, in the direction of refusing a sale that is fine.
 * {@see test_a_variant_product_is_unchanged} pins it so the scope cannot quietly widen.
 */
final class ShopperIsToldWhatTheyAreBuyingTest extends SecurityTestCase
{
    use RefreshDatabase;

    /**
     * THE MAIN PRODUCT'S OWN ADD-TO-CART BUTTON, AND THE SCOPE IS THE WHOLE POINT.
     *
     * `addtocart-btn` ALONE IS NOT THIS BUTTON. The page also renders a related-products strip, and
     * every product card in it carries that class -- so an assertion over the whole body answers
     * *"does any card on this page offer add-to-cart"*, which is true however the main product is
     * labelled. Measured: the first version of the refusal case below failed for exactly that
     * reason, with the main button correctly absent. CLAUDE.md's rule, in miniature: scope the
     * search to the block, or a mutation survives because something else on the page matches.
     *
     * `price-wise-btn` occurs ONCE in the whole of `resources/` and `themes/` -- on this button --
     * which {@see test_the_premise_that_the_main_button_class_is_unique} asserts rather than assumes.
     */
    private const MAIN_BUTTON = 'price-wise-btn';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * PREMISE: `price-wise-btn` really does identify ONE button, so a scoped absence means
     * something.
     *
     * Read off the view sources, because the claim is about the markup the application can emit and
     * not about one rendered page: a second view gaining the class would silently widen every
     * assertion below into the page-wide one that already produced a false reading here.
     */
    public function test_the_premise_that_the_main_button_class_is_unique(): void
    {
        $hits = [];

        foreach (array_merge(
            glob(base_path('resources/views/**/*.blade.php')) ?: [],
            glob(base_path('resources/views/**/**/*.blade.php')) ?: [],
            glob(base_path('resources/views/**/**/**/*.blade.php')) ?: [],
            glob(base_path('themes/*/views/**/*.blade.php')) ?: [],
            glob(base_path('themes/*/views/**/**/*.blade.php')) ?: []
        ) as $view) {
            if (str_contains((string) file_get_contents($view), self::MAIN_BUTTON)) {
                $hits[] = str_replace(base_path() . '/', '', $view);
            }
        }

        $this->assertSame(
            ['resources/views/front_end/pages/product-detail.blade.php'],
            array_values(array_unique($hits)),
            'PREMISE: `' . self::MAIN_BUTTON . '` must identify the product page\'s own '
            . 'add-to-cart button and nothing else, or the scoped assertions in this file widen '
            . 'into page-wide ones that the related-products strip satisfies on its own.'
        );
    }

    // ---- the predicate, with no view in the way ---------------------------------------------------

    public function test_stock_on_hand_is_in_stock(): void
    {
        $this->assertSame(
            SaleAvailability::IN_STOCK,
            SaleAvailability::forRow($this->row(['product_stock' => 4]), true)['state']
        );
    }

    /**
     * `INV-004`'s DEFAULT, MADE VISIBLE: no explicit permission and no stock means out of stock.
     *
     * NULL is the state every product the shipped Flutter admin app has ever created is in, so this
     * is the common case and not an edge one.
     */
    public function test_no_stock_and_no_explicit_permission_is_out_of_stock(): void
    {
        foreach ([null, '', '0', 'not_allow', 'typo'] as $word) {
            $this->assertSame(
                SaleAvailability::OUT_OF_STOCK,
                SaleAvailability::forRow($this->row([
                    'product_stock' => 0, 'stock_order_status' => $word,
                ]), true)['state'],
                'a product with no stock and `' . var_export($word, true) . '` in the backorder '
                . 'column was offered for immediate sale. Under J74 only an EXPLICIT permission '
                . 'may oversell, and the engine already refuses this order — so the page was '
                . 'inviting a checkout that fails.'
            );
        }
    }

    /** `INV-006`'s EXPLICIT HALF: a merchant's deliberate permission reads as a backorder. */
    public function test_an_explicit_permission_reads_as_a_backorder(): void
    {
        foreach (['notify_customer', 'allow'] as $word) {
            $this->assertSame(
                SaleAvailability::BACKORDER,
                SaleAvailability::forRow($this->row([
                    'product_stock' => 0, 'stock_order_status' => $word,
                ]), true)['state'],
                '`' . $word . '` is the merchant\'s explicit permission to sell beyond stock, so '
                . 'the shopper must be told that is what they are doing — not shown the same '
                . '"In Stock" as a product on the shelf, and not refused.'
            );
        }
    }

    /** `INV-009`: a NEGATIVE column is not available for immediate sale. */
    public function test_a_negative_column_is_not_available(): void
    {
        $this->assertSame(
            SaleAvailability::OUT_OF_STOCK,
            SaleAvailability::forRow($this->row([
                'product_stock' => -3, 'stock_order_status' => 'not_allow',
            ]), true)['state'],
            'INV-009: «عدم اعتبار المخزون السالب متاحاً للبيع الفوري».'
        );

        /*
         * AND THE FIGURE IS CLAMPED, NOT MERELY THE STATE.
         *
         * Asserted separately because the state alone does NOT measure the clamp: with the clamp
         * removed, `-3 > 0` is still false and the state is still OUT_OF_STOCK, so a test keyed on
         * the state passes against an unclamped figure -- and that figure is what a caller prints.
         * `INV-009` is about the QUANTITY not being available for immediate sale, so the quantity
         * is what has to be asserted. Measured as a mutation: dropping
         * `InventoryQuantities::availableUnits()` here survives every other case in this file.
         */
        $this->assertSame(
            0,
            SaleAvailability::forRow($this->row([
                'product_stock' => -3, 'stock_order_status' => 'not_allow',
            ]), true)['available'],
            'INV-009: a negative column must never be reported as a quantity available for '
            . 'immediate sale -- not as -3, and not as anything below zero.'
        );

        $this->assertSame(
            SaleAvailability::BACKORDER,
            SaleAvailability::forRow($this->row([
                'product_stock' => -3, 'stock_order_status' => 'allow',
            ]), true)['state'],
            'and a negative column on a product the merchant HAS permitted is a backorder, not an '
            . 'available stock: the units are owed, not held.'
        );
    }

    /**
     * COMPATIBILITY: A STORE THAT DOES NOT MANAGE STOCK IS UNCHANGED.
     *
     * `assertCartAvailable()` refuses nothing for such a store, so a stock-derived refusal on the
     * page would be a label contradicting the shop.
     */
    public function test_a_store_that_does_not_manage_stock_is_unchanged(): void
    {
        $this->assertSame(
            SaleAvailability::IN_STOCK,
            SaleAvailability::forRow($this->row([
                'product_stock' => 0, 'stock_order_status' => 'not_allow',
            ]), false)['state'],
            'the store does not manage stock, so nothing refuses this order and "out of stock" '
            . 'would be a label the shop itself contradicts.'
        );
    }

    /** COMPATIBILITY: an UNTRACKED product keeps `stock_status` as its answer. */
    public function test_an_untracked_product_still_answers_from_stock_status(): void
    {
        $this->assertSame(
            SaleAvailability::OUT_OF_STOCK,
            SaleAvailability::forRow($this->row([
                'track_stock' => 0, 'product_stock' => 50, 'stock_status' => 'out_of_stock',
            ]), true)['state'],
            'an untracked product the merchant has marked out of stock must stay out of stock, '
            . 'whatever the column it does not maintain happens to hold.'
        );

        $this->assertSame(
            SaleAvailability::IN_STOCK,
            SaleAvailability::forRow($this->row([
                'track_stock' => 0, 'product_stock' => 0, 'stock_status' => 'in_stock',
            ]), true)['state'],
            'and an untracked product marked in stock must keep selling at product_stock = 0. '
            . 'Applying a stock comparison here would stop every sale of every untracked product '
            . '— which is the clause BackorderPolicy carries for the engine, said once here.'
        );
    }

    /**
     * A variant line reads the VARIANT's own column, which is named `stock`.
     *
     * THE STOCKED CASE IS THE ONE THAT MEASURES IT, and that is why it is here. A variant holding
     * ZERO answers OUT_OF_STOCK whichever column is read, because the absent `product_stock` is
     * `null` and `(int) null === 0` -- so the first version of this test was vacuous against
     * exactly the mutation it was written for, and the harness said so: reading `product_stock`
     * unconditionally SURVIVED it. A variant holding FIVE separates the two readings.
     */
    public function test_a_variant_row_reads_its_own_stock_column(): void
    {
        $stocked = (object) ['stock' => 5, 'stock_order_status' => 'not_allow'];

        $this->assertSame(
            [SaleAvailability::IN_STOCK, 5],
            [
                SaleAvailability::forRow($stocked, true, true)['state'],
                SaleAvailability::forRow($stocked, true, true)['available'],
            ],
            'a variant has no `product_stock` and no `track_stock`; reading the wrong column makes '
            . 'this answer for a column that is always null, so every stocked variant in the shop '
            . 'would read as out of stock.'
        );

        $empty = (object) ['stock' => 0, 'stock_order_status' => 'not_allow'];

        $this->assertSame(
            SaleAvailability::OUT_OF_STOCK,
            SaleAvailability::forRow($empty, true, true)['state'],
            'and an empty variant with no explicit permission is refused, like any other row.'
        );
    }

    // ---- and the shopper really sees it --------------------------------------------------------

    /**
     * THE PAGE SAYS "OUT OF STOCK" AND OFFERS NO ADD-TO-CART, where the engine would refuse.
     *
     * Driven over HTTP on the real storefront route, because the whole defect was that the server
     * printed the wrong word — a predicate test alone would have been green against the old view.
     */
    public function test_the_product_page_refuses_what_the_checkout_would_refuse(): void
    {
        [, $store] = $this->makeTenant();
        $this->manageStock($store);
        $product = $this->productIn($store, 'Sold out kettle', 0, 'not_allow');

        $body = $this->pageFor($store, $product);

        $this->assertStringContainsString('Out of Stock', $body,
            'the page offered a product the checkout refuses. INV-004 is «by default», and the '
            . 'default was invisible to the shopper.');
        $this->assertStringNotContainsString('>In Stock<', $body);

        /*
         * AND THE RED ARM, WHICH IS THE ONLY THING THAT CONDITION CHOOSES.
         *
         * Both arms print `SaleAvailability::label()` now, so the WORDS are right whichever arm
         * runs -- which means an assertion on the words alone does not measure the condition at
         * all. The harness proved it: restoring the old
         * `track_stock == 0 && stock_status == 'out_of_stock'` condition SURVIVED, leaving a
         * refused product with a green tick and the words "Out of Stock" beside it. The colour
         * and the icon are the shopper's first signal, so the arm itself is asserted.
         */
        $this->assertStringContainsString('stock_status_color text-red-600', $body,
            'a refused product must carry the red arm, not a green tick contradicting its text.');

        $this->assertStringNotContainsString('stock_status_color text-green-700', $body,
            'the green arm renders a tick, which says "on the shelf" before any word is read.');

        $this->assertStringNotContainsString(self::MAIN_BUTTON, $body,
            'the add-to-cart button was offered for a product that cannot be sold, so the refusal '
            . 'arrives at checkout as `{status: 0}` after the shopper has filled in their address.');
    }

    /** THE PAGE SAYS SO FOR A BACKORDER, AND STILL SELLS IT — `INV-006`, both halves. */
    public function test_the_product_page_says_a_backorder_is_a_backorder_and_still_sells_it(): void
    {
        [, $store] = $this->makeTenant();
        $this->manageStock($store);
        $product = $this->productIn($store, 'Backordered kettle', 0, 'allow');

        $body = $this->pageFor($store, $product);

        $this->assertStringContainsString('Available to order', $body,
            'INV-006 asks for the pre-order to be EXPLICIT. A backorder shown as "In Stock" is '
            . 'the opposite: the shopper is not told they are buying something that is not here.');

        $this->assertStringNotContainsString('>In Stock<', $body,
            'the backorder was labelled as stock on hand.');

        $this->assertStringContainsString(self::MAIN_BUTTON, $body,
            'the merchant gave explicit permission, so the sale must still be possible. Removing '
            . 'the button here would delete the backorder feature, which is merchant-facing '
            . 'behaviour and not this change\'s business.');

        /*
         * AND THE SENTENCE, NOT ONLY THE TWO-WORD LABEL.
         *
         * «الاختياري والصريح» is a promise about what the shopper UNDERSTANDS, and "Available to
         * order" is a phrase a hurried reader takes for "in stock". The harness measured the
         * difference: deleting the whole sentence block SURVIVED an assertion keyed on the label.
         */
        $this->assertStringContainsString(
            'data-ss-availability="' . SaleAvailability::BACKORDER . '"', $body,
            'the explicit sentence is what makes the pre-order explicit rather than merely '
            . 'differently worded.'
        );

        $this->assertStringContainsString('we will send it as soon as it arrives', $body,
            'the shopper must be told they are waiting, in a sentence, at the point of sale.');
    }

    /** A product in stock is untouched: "In Stock", button offered, no backorder wording. */
    public function test_a_product_in_stock_is_unchanged(): void
    {
        [, $store] = $this->makeTenant();
        $this->manageStock($store);
        $product = $this->productIn($store, 'Stocked kettle', 5, 'not_allow');

        $body = $this->pageFor($store, $product);

        $this->assertStringContainsString('In Stock', $body);
        $this->assertStringContainsString(self::MAIN_BUTTON, $body);
        $this->assertStringNotContainsString('Available to order', $body);
    }

    /**
     * A VARIANT PRODUCT'S SERVER-RENDERED LABEL IS UNCHANGED — the scope boundary, pinned.
     *
     * Its sellable figure is on the chosen variant and the price endpoint's JS already rewrites the
     * label. Deciding it from the parent's own column would mislabel every variant product whose
     * parent reads 0 while its variants hold stock.
     */
    public function test_a_variant_product_is_unchanged(): void
    {
        [, $store] = $this->makeTenant();
        $this->manageStock($store);

        $product = $this->productIn($store, 'Variant kettle', 0, 'not_allow');
        $product->variant_product = 1;
        $product->product_attribute = json_encode([]);
        $product->save();

        $body = $this->pageFor($store, $product->fresh());

        $this->assertStringContainsString('In Stock', $body,
            'a variant product\'s parent column is not its sellable figure, so the server must '
            . 'keep rendering the neutral label and let the variant JS replace it.');
        $this->assertStringContainsString(self::MAIN_BUTTON, $body);
    }

    /** A STORE THAT DOES NOT MANAGE STOCK KEEPS SELLING AT ZERO — the compatibility clause, over HTTP. */
    public function test_a_store_that_does_not_manage_stock_still_sells_at_zero(): void
    {
        [, $store] = $this->makeTenant();
        /* deliberately no `stock_management` row */
        $product = $this->productIn($store, 'Unmanaged kettle', 0, 'not_allow');

        $body = $this->pageFor($store, $product);

        $this->assertStringContainsString('In Stock', $body);
        $this->assertStringContainsString(self::MAIN_BUTTON, $body,
            'the store does not manage stock, so the checkout refuses nothing and the page must '
            . 'not refuse either.');
    }

    // ---------------------------------------------------------------------------------------------

    /** A row shaped like a product, with no database in the way. */
    private function row(array $attributes = []): object
    {
        return (object) array_merge([
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_status' => 'in_stock',
            'stock_order_status' => 'not_allow',
        ], $attributes);
    }

    private function manageStock($store): void
    {
        Setting::updateOrCreate(
            ['store_id' => $store->id, 'name' => 'stock_management'],
            ['value' => 'on', 'created_by' => $store->created_by]
        );
    }

    private function pageFor($store, Product $product): string
    {
        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->status(),
            'premise: the storefront product page must render, or every assertion below is '
            . 'satisfied by an error page. Got ' . $response->status() . '.');

        return (string) $response->getContent();
    }

    private function productIn($store, string $name, int $stock, ?string $backorder): Product
    {
        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $this->uniqueFixtureRef(),
            'description' => 'x',
            'detail' => 'x',
            'product_stock' => $stock,
            'track_stock' => 1,
            'variant_product' => 0,
            'stock_status' => 'in_stock',
            'stock_order_status' => $backorder,
            'trending' => 0,
            'status' => 1,
            'price' => 10,
            'sale_price' => 10,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }
}
