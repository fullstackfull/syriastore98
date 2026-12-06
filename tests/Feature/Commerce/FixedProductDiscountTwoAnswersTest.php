<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P04-P2-03` / `P4-F118` — THE `fixed product discount` SCOPE HAS **TWO** IMPLEMENTATIONS AND THEY
 * DISAGREE ABOUT WHICH PRODUCTS THE COUPON IS FOR.
 * =================================================================================================
 *
 * `P4-F118` is recorded as three defects in ONE arm: *"the membership test is inverted"*, *"the
 * other four arms are unreachable"* and *"an empty `exclude_categories` refuses everything"*. All
 * three are measured in `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line`'s
 * docblock and the Cart-side behaviour is pinned there. **The finding names one site.** There are
 * two, they are independent implementations, and the second one is not wrong in the same direction:
 *
 *   - `Cart::getCouponTotalAmount()` — the CHARGE. `! in_array($productId, $coupon_applied)`: the
 *     discount goes to the products the coupon does **not** name.
 *   - `Api\ApiController::apply_coupon()` — the PREVIEW, which the storefront and the shipped app
 *     call before checkout. `in_array($item->product_id, $coupon_applied) == true`: the discount
 *     goes to the products the coupon **does** name.
 *
 * So the two answers are opposites, and on a basket holding both a named and an unnamed product
 * they produce different money. This file measures that rather than arguing it, with the figures.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT IS MEASURED AND NOT FIXED HERE, WHICH IS A DECISION AND NOT A SHRUG
 * -------------------------------------------------------------------------------------------------
 *
 * A fix has to choose ONE scope rule, and whichever it chooses changes which of a merchant's
 * products their existing coupons discount — live charging behaviour on every store with a
 * `fixed product discount` coupon. `CLAUDE.md` §2 reserves what a shopper is charged, and the
 * governing instruction for this lane adds the condition this case meets exactly: *if a figure
 * needs a second expression, that is the signal to stop*. This figure HAS two expressions, in two
 * files, with opposite signs — so the decision is reported with its arithmetic attached instead of
 * taken quietly, and the current behaviour of BOTH sites is pinned so that whichever way it goes,
 * the change is visible in both places at once. Unifying them is one slice; choosing the rule is
 * not engineering's.
 *
 * THE MERCHANT FORM IS EVIDENCE ABOUT THE INTENT AND IS NOT THE DECISION EITHER. `coupon/create.
 * blade.php` labels the field *applied products*, which reads as "the products this applies to" —
 * i.e. the PREVIEW's rule and not the charge's. Recorded because it is the strongest available
 * evidence of what was meant, and still not a licence to re-price live baskets.
 *
 * THE THIRD SUB-DEFECT IS WHAT MAKES THE FIXTURE LOOK ODD. `exclude_categories` is set to the
 * sentinel `'999'` rather than left empty, because with an empty column the arm's last limb is
 * `in_array(null, [''])`, which PHP 8 reads as TRUE and refuses every line — so an empty exclusion
 * list silently discounts nothing. A fixture that left it empty would measure 0.00 everywhere and
 * read as "no divergence", which is the trap the register records this fixture being built around.
 */
class FixedProductDiscountTwoAnswersTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The per-product discount the coupon is configured with. */
    private const UNIT_DISCOUNT = 10.0;

    private const UNIT_PRICE = 100.0;

    /** @var array<int, Product> */
    private array $products = [];

    private $store;
    private Customer $shopper;
    private int $categoryId;
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->store = $store;

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);

        /* products.category_id carries a foreign key, so the row has to exist. */
        $this->categoryId = (int) DB::table('categories')->insertGetId([
            'name' => 'cat-' . uniqid(), 'slug' => 'cat-' . uniqid(), 'status' => 1,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['named', 'unnamed'] as $which) {
            $this->products[$which] = Product::withoutEvents(fn () => Product::forceCreate([
                'name' => 'W-' . $which, 'slug' => 'w-' . uniqid(),
                'price' => self::UNIT_PRICE, 'sale_price' => self::UNIT_PRICE,
                'product_stock' => 50, 'track_stock' => 0, 'variant_product' => 0,
                'status' => 1, 'trending' => 0, 'stock_status' => 'in_stock',
                'category_id' => $this->categoryId,
                'store_id' => $store->id, 'created_by' => $store->created_by,
            ]));
        }

        $this->shopper = Customer::forceCreate([
            'first_name' => 'Scope', 'last_name' => 'Shopper',
            'email' => 'scope-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        foreach ($this->products as $product) {
            Cart::forceCreate([
                'customer_id' => $this->shopper->id, 'product_id' => $product->id,
                'variant_id' => 0, 'qty' => 1, 'price' => self::UNIT_PRICE,
                'store_id' => $store->id,
            ]);
        }

        $couponId = (int) DB::table('coupons')->insertGetId([
            'coupon_name' => 'Scope Fixed', 'coupon_code' => 'SCOPEFIX',
            'coupon_type' => 'fixed product discount',
            'discount_amount' => self::UNIT_DISCOUNT,
            'coupon_limit' => 10, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'minimum_spend' => null, 'maximum_spend' => null,
            'applied_product' => (string) $this->products['named']->id,
            'exclude_product' => '',
            'applied_categories' => '',
            /* See the class docblock: an EMPTY exclusion list refuses every line. */
            'exclude_categories' => '999',
            'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new Coupon)->flushCache();

        $this->coupon = Coupon::withoutGlobalScopes()->findOrFail($couponId);
    }

    /**
     * What the CHARGE's rule takes off this one product.
     *
     * `getCouponTotalAmount()` answers the line price **after** the coupon, not the discount —
     * its own docblock says so (*"A refusal now returns `$subTotal` -- the line, undiscounted"*),
     * and that return-value meaning is itself a fix: *"this coupon does not apply" and "this
     * coupon makes the line free" were the same answer*. So the discount is the difference, taken
     * here rather than at three call sites. The first draft of this file read the return as the
     * discount and measured 100.00 where it expected 0.00 — the assertion was wrong and the code
     * was right, which is worth leaving written down.
     */
    private function chargeDiscountFor(Product $product): float
    {
        $after = (float) Cart::getCouponTotalAmount(
            $this->coupon,
            self::UNIT_PRICE,
            $product->id,
            $this->categoryId
        );

        return self::UNIT_PRICE - $after;
    }

    /** What the PREVIEW endpoint reports for the whole basket. */
    private function previewDiscount(): float
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->shopper->createToken('scope')->plainTextToken,
            'Accept' => 'application/json',
        ])->postJson('/api/' . $this->store->slug . '/apply-coupon', [
            'coupon_code' => 'SCOPEFIX',
            'customer_id' => $this->shopper->id,
            'sub_total' => self::UNIT_PRICE * count($this->products),
        ]);

        $this->assertSame(200, $response->status(),
            'premise: the preview endpoint answered. `ApiResponser::error()` is HTTP 200 with '
            . '`status: 0`, so a refusal is 200 too — the status is read below.');

        $body = $response->json();

        $this->assertSame(1, $body['status'] ?? 0, sprintf(
            'premise: the preview ACCEPTED the coupon. It answered: %s. A refused coupon would '
            . 'make every comparison below a comparison against zero.',
            json_encode($body['data']['message'] ?? $body)
        ));

        return (float) ($body['data']['amount'] ?? -1);
    }

    // =============================================================================================
    //  PREMISES
    // =============================================================================================

    public function test_premise_the_basket_holds_one_named_and_one_unnamed_product(): void
    {
        $this->assertSame(
            (string) $this->products['named']->id,
            (string) $this->coupon->applied_product,
            'premise: the coupon names exactly the product called `named`'
        );

        $this->assertSame(2, DB::table('carts')
            ->where('customer_id', $this->shopper->id)->count(),
            'premise: both lines are in the basket, so a rule that discounts one of them and a '
            . 'rule that discounts the other produce different money');
    }

    // =============================================================================================
    //  THE CHARGE'S RULE
    // =============================================================================================

    public function test_the_charge_discounts_the_product_the_coupon_does_not_name(): void
    {
        $named = $this->chargeDiscountFor($this->products['named']);
        $unnamed = $this->chargeDiscountFor($this->products['unnamed']);

        $this->assertSame(0.0, $named, sprintf(
            'MEASURED, NOT WANTED: `Cart::getCouponTotalAmount()` gives the NAMED product %s. '
            . '`P4-F118` records the membership test as inverted; if this is now %s the scope rule '
            . 'has been decided and both this case and the preview case below must change TOGETHER '
            . '— they are the two halves of one decision.',
            number_format($named, 2),
            number_format(self::UNIT_DISCOUNT, 2)
        ));

        $this->assertSame(self::UNIT_DISCOUNT, $unnamed,
            'and it gives the UNNAMED product the whole per-product discount, which is the '
            . 'inversion `P4-F118` names. This is the money the shopper really gets.');
    }

    // =============================================================================================
    //  THE PREVIEW'S RULE — THE OPPOSITE ONE
    // =============================================================================================

    public function test_the_preview_discounts_the_product_the_coupon_does_name(): void
    {
        $this->assertSame(self::UNIT_DISCOUNT, $this->previewDiscount(), sprintf(
            'THE PREVIEW AND THE CHARGE DISAGREE AND THIS IS THE MEASUREMENT OF IT. '
            . '`Api\ApiController::apply_coupon()` asks `in_array($item->product_id, '
            . '$coupon_applied) == true`, so it discounts the ONE named product: %s. '
            . '`Cart::getCouponTotalAmount()` asks the negation and discounts the other one, for '
            . 'the same %s. Same basket, same coupon, two answers — and on a basket where the '
            . 'named and unnamed lines have different prices the FIGURES differ too, not just '
            . 'which line carries them.',
            number_format(self::UNIT_DISCOUNT, 2),
            number_format(self::UNIT_DISCOUNT, 2)
        ));
    }

    /**
     * A FOURTH SUB-DEFECT, FOUND BY MUTATING THIS FILE AND KEPT AS A CASE.
     *
     * `P4-F118` names three defects, all in the charge's copy. Proving the preview assertion above
     * could fail meant making the preview discount nothing — so the named product was added to
     * `exclude_product`, which should refuse it outright. **The preview discounted it anyway**, and
     * the charge did not. So the two rules disagree about EXCLUSION as well as about application,
     * and the preview is the one that ignores a merchant's explicit "not this product".
     *
     * It is measured here rather than filed as a fifth finding id because it is the same defect
     * class and the same slice: one scope rule, in one place, asked by both readers.
     */
    public function test_an_excluded_product_is_refused_by_the_charge_and_discounted_by_the_preview(): void
    {
        DB::table('coupons')->where('id', $this->coupon->id)
            ->update(['exclude_product' => (string) $this->products['named']->id]);
        (new Coupon)->flushCache();
        $this->coupon = Coupon::withoutGlobalScopes()->findOrFail($this->coupon->id);

        $this->assertSame(0.0, $this->chargeDiscountFor($this->products['named']),
            'premise: the CHARGE honours `exclude_product` — its arm begins '
            . '`! in_array($productId, $exclude_product)`, so an excluded product is refused '
            . 'whatever else the coupon says');

        $this->assertSame(self::UNIT_DISCOUNT, $this->previewDiscount(), sprintf(
            'MEASURED, NOT WANTED: the PREVIEW still reports %s off a product the coupon '
            . 'EXPLICITLY EXCLUDES. A merchant who excludes a product is shown a discount on it '
            . 'and then not charged one — or, read the other way, the preview is wrong in two '
            . 'independent ways at once. If this is now 0.00 the preview\'s exclusion handling has '
            . 'been fixed, which is part of the same one-rule slice, and this case should become '
            . 'an agreement assertion rather than be deleted.',
            number_format(self::UNIT_DISCOUNT, 2)
        ));
    }

    public function test_the_two_sites_are_not_one_shared_predicate(): void
    {
        $cart = (string) file_get_contents(base_path('app/Models/Cart.php'));
        $api = (string) file_get_contents(base_path('app/Http/Controllers/Api/ApiController.php'));

        $this->assertStringContainsString('fixed product discount', $cart,
            'premise: the charge\'s own copy of the scope rule is still in `Cart`');
        $this->assertStringContainsString('fixed product discount', $api,
            'premise: and the preview\'s own copy is still in `ApiController`');

        $this->assertStringNotContainsString(
            'Cart::getCouponTotalAmount',
            $api,
            'THE PREVIEW NOW CALLS THE CHARGE\'S PREDICATE, which is the unification `P4-F118`\'s '
            . 'residual asks for. If that is deliberate, the two cases above are no longer '
            . 'opposites and this file should be rewritten to assert the single rule — do not '
            . 'delete it, because what it guards is that there is only ONE rule.'
        );
    }
}
