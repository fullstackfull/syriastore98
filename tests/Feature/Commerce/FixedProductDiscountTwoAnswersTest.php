<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-P2-03` / `P4-F118` — ONE SCOPE RULE FOR `fixed product discount`, ASSERTED AT BOTH SITES.
 * =================================================================================================
 *
 * OWNER DECISION, 2026-12-06, verbatim:
 *
 *     "A `fixed product discount` coupon applies to the products it NAMES, minus any the merchant
 *      has excluded. Fix both sites and unify them. ... the charge's predicate is INVERTED, not
 *      merely different ... it is not a defensible alternative scope rule, it is a sign error, and
 *      the merchant form's own label (applied products) says so. The preview is right about
 *      direction and wrong about exclusions ... financial correctness ranks above backward
 *      compatibility in this phase's order, and the present behaviour is not a compatible contract
 *      but a wrong number. No backfill of existing orders."
 *
 * THE FILE NAME RECORDS THE DEFECT IT WAS WRITTEN TO MEASURE, AND IS KEPT ON PURPOSE. There really
 * were TWO ANSWERS, and three of this file's cases asserted them. It is now the agreement test, and
 * each inverted case quotes what it used to assert — renaming it would buy a tidier name at the
 * cost of making three citations stale, which is the hazard this project records at length.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE ASSERTED BEFORE THE DECISION, AND NOW ASSERTS
 * -------------------------------------------------------------------------------------------------
 *
 * | case                                   | asserted before                      | asserts now |
 * |---|---|---|
 * | the charge's scope                     | 0.00 on the NAMED product            | 10.00 on it |
 * | the preview's scope                    | 10.00 on the NAMED product           | unchanged   |
 * | an excluded product                    | charge 0.00, preview 10.00           | both 0.00   |
 * | one predicate or two                   | `ApiController` does NOT call it     | it DOES     |
 *
 * The figures are the same two-product basket throughout: one named and one unnamed product at
 * 100.00 each, qty 1, with the coupon configured at 10.00 per product.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE AMOUNT, WHICH WAS STILL TWO ANSWERS UNTIL A SECOND RULING THE SAME DAY
 * -------------------------------------------------------------------------------------------------
 *
 * **THIS SECTION USED TO END HERE, verbatim:** *"The scope is one rule. The AMOUNT is not: the
 * preview subtracts `$amount * $item->qty` (per UNIT) and the charge subtracts `discount_amount`
 * once per LINE, so on a line with qty > 1 the two still report different money — measured below as
 * a figure rather than asserted away. The ruling is about WHICH products a coupon is for; what a
 * per-product discount means on a quantity is a separate product question."*
 *
 * It is no longer separate. OWNER RULING, 2026-12-06: *"the CHARGE is correct and the PREVIEW is
 * wrong. Fix the preview."* Per line is the established semantic — pinned by name in
 * `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line` — and the preview's
 * `x quantity` was the outlier on the side that OVERSTATES what the shopper receives. Both sides
 * now ask `FixedProductDiscountScope::lineTotalAfter()`, which carries the charge's subtraction and
 * the charge's floor, so the pair has one scope and one amount:
 *
 * | case                                   | asserted before                      | asserts now |
 * |---|---|---|
 * | the amount on a two-unit line          | charge 10.00, preview 20.00          | both 10.00  |
 * | a coupon worth more than the line      | (no case; the preview had no floor)  | both cap at the line |
 * | one predicate or two                   | scope only                           | scope AND amount |
 *
 * WHAT IS STILL NOT MEASURED, and is this row's next work rather than a claim: the preview carries
 * a flash-sale exemption (`! in_array($item->product_id, $saleproduct)`) that the charge has no
 * counterpart for. That is a FOURTH candidate divergence in the same pair of handlers, and it is
 * named here rather than assumed either way.
 */
class FixedProductDiscountTwoAnswersTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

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

    /** The PREVIEW endpoint's raw answer, accepted or refused. */
    private function previewAnswer(): array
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
            . '`status: 0`, so a refusal is 200 too and the status is read by the caller.');

        return (array) $response->json();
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

    /**
     * INVERTED BY THE 2026-12-06 DECISION. It read:
     *
     *     assertSame(0.0, $named)       "MEASURED, NOT WANTED: `Cart::getCouponTotalAmount()`
     *                                    gives the NAMED product 0.00"
     *     assertSame(10.00, $unnamed)   "and it gives the UNNAMED product the whole per-product
     *                                    discount, which is the inversion `P4-F118` names"
     *
     * Both figures swap. The charge now takes 10.00 off the product the coupon names and nothing
     * off the one it does not, which is the ruling and is what the dead fifth branch of the arm
     * this replaced already said (`if (in_array($productId, $coupon_applied))`).
     */
    public function test_the_charge_discounts_the_product_the_coupon_names(): void
    {
        $named = $this->chargeDiscountFor($this->products['named']);
        $unnamed = $this->chargeDiscountFor($this->products['unnamed']);

        $this->assertSame(self::UNIT_DISCOUNT, $named, sprintf(
            'the CHARGE must take the per-product discount off the product the coupon NAMES. It '
            . 'gave %s. Before the decision this assertion was its exact opposite — see the '
            . 'docblock — so a regression here is a return of the sign error, not a new rule.',
            number_format($named, 2)
        ));

        $this->assertSame(0.0, $unnamed, sprintf(
            'and it must take NOTHING off a product the coupon does not name. It gave %s, which is '
            . 'the inversion `P4-F118` recorded.',
            number_format($unnamed, 2)
        ));
    }

    // =============================================================================================
    //  THE PREVIEW'S RULE — THE OPPOSITE ONE
    // =============================================================================================

    public function test_the_preview_discounts_the_product_the_coupon_does_name(): void
    {
        $this->assertSame(self::UNIT_DISCOUNT, $this->previewDiscount(), sprintf(
            'THE PREVIEW MUST REPORT WHAT THE CHARGE WILL TAKE, which is %s off the one named '
            . 'product on this basket. This case is UNCHANGED by the 2026-12-06 decision — the '
            . 'preview was already right about the direction — and it is now an AGREEMENT '
            . 'assertion: the case above measures the charge on the same basket and expects the '
            . 'same figure on the same line. A shopper who sees this number is charged it.',
            number_format(self::UNIT_DISCOUNT, 2)
        ));
    }

    /**
     * THE FOURTH SUB-DEFECT, FOUND BY MUTATING THIS FILE, AND NOW CLOSED. It read:
     *
     *     assertSame(0.0, charge)       "premise: the CHARGE honours `exclude_product`"
     *     assertSame(10.00, preview)    "MEASURED, NOT WANTED: the PREVIEW still reports 10.00 off
     *                                    a product the coupon EXPLICITLY EXCLUDES"
     *
     * `P4-F118` named three defects, all in the charge's copy. Proving the preview's direction
     * assertion could fail meant making the preview discount nothing, so the named product was
     * added to `exclude_product` — and the preview discounted it anyway. That is the only reason
     * the fourth defect is on the record, and it is why `FixedProductDiscountScope` asks the
     * exclusion FIRST and lets it win over every inclusion. Both sites now answer 0.00.
     */
    public function test_an_excluded_product_is_refused_by_both_sites(): void
    {
        DB::table('coupons')->where('id', $this->coupon->id)
            ->update(['exclude_product' => (string) $this->products['named']->id]);
        (new Coupon)->flushCache();
        $this->coupon = Coupon::withoutGlobalScopes()->findOrFail($this->coupon->id);

        $this->assertSame(0.0, $this->chargeDiscountFor($this->products['named']),
            'the CHARGE must refuse a product the merchant has excluded, even though the same '
            . 'coupon names it. An exclusion is absolute.');

        $this->assertSame(0.0, $this->chargeDiscountFor($this->products['unnamed']),
            'and the unnamed product earns nothing either, so this basket has no line in scope at '
            . 'all — which is what makes the preview\'s answer below the interesting one');

        $answer = $this->previewAnswer();

        /*
         * AND THE PREVIEW NOW REFUSES THE COUPON OUTRIGHT RATHER THAN REPORTING 0.00, which is a
         * BETTER answer than the one this case was written to demand and is not a new behaviour:
         * `apply_coupon()`'s own pre-existing tail is `if ($coupon->discount_amount != 0 &&
         * $discount_amounts == 0) return $this->error(...)`. It was unreachable on this
         * configuration while the nest discounted an excluded product. So the shopper is told the
         * coupon does not apply to their basket instead of being shown a discount they will not
         * get. Asserted on the MESSAGE, not on a status code: `ApiResponser::error()` answers
         * HTTP 200.
         */
        $this->assertSame(0, $answer['status'] ?? null, sprintf(
            'the PREVIEW must not accept a coupon that applies to nothing in the basket. Before '
            . 'the 2026-12-06 decision it reported %s off a product the coupon EXPLICITLY '
            . 'EXCLUDES — see the docblock. It answered: %s',
            number_format(self::UNIT_DISCOUNT, 2),
            json_encode($answer['data'] ?? $answer)
        ));

        $this->assertSame(
            __(' Sorry, this coupon is not applicable to selected products.'),
            $answer['data']['message'] ?? null,
            'and the refusal must be the handler\'s own existing sentence — which was already '
            . 'written for exactly this case and could not be reached while the nest discounted an '
            . 'excluded product. No new string, so no untranslated message reaches an Arabic '
            . 'shopper.'
        );
    }

    /**
     * THE AMOUNT ON A LINE WITH A QUANTITY — AND THE TWO SITES NOW AGREE, UNDER THE SECOND RULING
     * OF 2026-12-06.
     *
     * **WHAT THIS CASE USED TO ASSERT, verbatim, because it is the defect report the ruling
     * answered:** *"So the scope now agrees and the FIGURE still does not, on any line with qty > 1
     * … the CHARGE `$subTotal - $coupon->discount_amount` -> once per LINE, the PREVIEW
     * `$amount * $item->qty` -> once per UNIT … it is a product question — a merchant configuring
     * "10.00 off this product" may mean either, and `coupon_limit_x_item` exists beside it, which
     * suggests per unit was intended and is not evidence enough to act on … Choosing per-unit would
     * double the discount on every multi-unit line of every such coupon; choosing per-line would
     * halve what the preview has been promising. Both are re-pricings, and this lane's stop
     * condition is exactly that."* Its own failure message named the successor: *"If both of these
     * now agree, the amount question has been decided and this case should become an agreement
     * assertion rather than be deleted."* It has, and this is that assertion.
     *
     * THE RULING, verbatim: *"the CHARGE is correct and the PREVIEW is wrong. Fix the preview."*
     * The ground, which is a reading of the codebase rather than a preference: *"the established
     * semantic is per line, and it is already pinned by name —
     * `MultiLineCouponArithmeticTest::test_a_fixed_product_discount_stays_per_line` … The preview's
     * `x quantity` is the outlier, and it is the outlier on the side that OVERSTATES what the
     * shopper will receive, which is the worse direction: a shopper promised 20.00 and charged
     * 10.00 less than they expected has been misled at the moment of payment."*
     *
     * MEASURED HERE, in minor units, on the same two-unit line of the named product: before, the
     * charge took 1,000 and the preview offered 2,000; after, both answer **1,000**. The preview is
     * the side that moved, by exactly the 1,000 it had been overstating.
     */
    public function test_the_two_sites_take_the_same_amount_on_a_line_with_a_quantity(): void
    {
        DB::table('carts')
            ->where('customer_id', $this->shopper->id)
            ->where('product_id', $this->products['named']->id)
            ->update(['qty' => 2]);

        $lineSubtotal = self::UNIT_PRICE * 2;

        $charge = $lineSubtotal - (float) Cart::getCouponTotalAmount(
            $this->coupon,
            $lineSubtotal,
            $this->products['named']->id,
            $this->categoryId
        );

        $this->assertSame(self::UNIT_DISCOUNT, $charge, sprintf(
            'the CHARGE takes the discount ONCE PER LINE: %s off a two-unit line of the named '
            . 'product, and it is the side the ruling calls correct. If this is now %s the '
            . 'established per-line semantic has been changed, which is a re-pricing of every '
            . 'multi-unit line of every such coupon.',
            number_format($charge, 2),
            number_format(self::UNIT_DISCOUNT * 2, 2)
        ));

        $this->assertSame($charge, $this->previewDiscount(), sprintf(
            'THE PREVIEW NO LONGER AGREES WITH THE CHARGE ON THE AMOUNT. It offered %s against a '
            . 'charged %s before the 2026-12-06 amount ruling, because it multiplied by the line '
            . 'quantity; both now ask `FixedProductDiscountScope::lineTotalAfter()`. A preview '
            . 'ABOVE the charge misleads the shopper at the moment of payment, which is why that '
            . 'direction was the one ruled wrong.',
            number_format(self::UNIT_DISCOUNT * 2, 2),
            number_format(self::UNIT_DISCOUNT, 2)
        ));

        $this->assertSame(self::UNIT_DISCOUNT, $this->previewDiscount(),
            'and the figure they agree on is the per-line one, not some third number');
    }

    /**
     * AND THE AGREEMENT HOLDS WHERE THE COUPON IS WORTH MORE THAN THE LINE, which is where the
     * preview had no floor at all.
     *
     * The charge has always ended in `max(0, $coupon_price)` — *"a coupon may reduce a line to
     * nothing; it may not pay the shopper"* — while the preview subtracted without a floor, so with
     * the per-unit multiplication removed a coupon larger than the line would have put a NEGATIVE
     * line price into its `array_sum($total_price)` and reported a discount bigger than the basket.
     * `FixedProductDiscountScope::lineTotalAfter()` carries the floor for both sides. MEASURED in
     * minor units on a single unit of the named product with the coupon raised to 15,000 against a
     * 10,000 line: both answer **10,000**, i.e. the line and no more.
     */
    public function test_a_coupon_worth_more_than_the_line_cannot_pay_the_shopper_on_either_side(): void
    {
        DB::table('coupons')->where('id', $this->coupon->id)
            ->update(['discount_amount' => self::UNIT_PRICE + 50.0]);
        (new \App\Models\Coupon)->flushCache();

        /* The in-memory coupon the charge helper is handed must carry the new figure too. */
        $coupon = \App\Models\Coupon::withoutGlobalScopes()->find($this->coupon->id);

        $charge = self::UNIT_PRICE - (float) Cart::getCouponTotalAmount(
            $coupon,
            self::UNIT_PRICE,
            $this->products['named']->id,
            $this->categoryId
        );

        $this->assertSame(self::UNIT_PRICE, $charge,
            'the CHARGE caps the discount at the line: a coupon worth more than the line reduces '
            . 'it to nothing and no further. A figure above ' . number_format(self::UNIT_PRICE, 2)
            . ' means the floor has gone and the basket is paying the shopper.');

        $this->assertSame($charge, $this->previewDiscount(),
            'AND SO DOES THE PREVIEW NOW. It had no floor of its own: with the per-unit '
            . 'multiplication removed, an over-large coupon would otherwise have sent a negative '
            . 'line price into `array_sum($total_price)` and reported a discount larger than the '
            . 'basket itself.');
    }

    /**
     * INVERTED, AND THIS IS THE CASE THE DECISION ASKED FOR BY NAME. It read:
     *
     *     assertStringNotContainsString('Cart::getCouponTotalAmount', $api)
     *         "THE PREVIEW NOW CALLS THE CHARGE'S PREDICATE, which is the unification `P4-F118`'s
     *          residual asks for. If that is deliberate, the two cases above are no longer
     *          opposites and this file should be rewritten to assert the single rule"
     *
     * It was a tripwire against a silent unification; it is now a guard against a silent
     * DIVERGENCE. Both sites must reference `FixedProductDiscountScope`, and neither may carry a
     * membership test of its own over `applied_product` — which is the spelling both sign errors
     * were written in, and the thing a reader "simplifying" either site would reach for first.
     */
    public function test_the_two_sites_are_one_shared_predicate(): void
    {
        /*
         * COMMENTS STRIPPED, AND IT WAS NOT OPTIONAL: both sites' new docblocks QUOTE the old
         * `! in_array($productId, $coupon_applied)` limb while explaining that it is gone, so a
         * census over the raw bytes reads prose about the defect as the defect. This is the
         * census-reads-comments trap landing inside the change that records it, which is the
         * ninth instance `CLAUDE.md` tracks.
         */
        $cart = $this->sourceWithoutComments('app/Models/Cart.php');
        $api = $this->sourceWithoutComments('app/Http/Controllers/Api/ApiController.php');

        $this->assertStringContainsString('fixed product discount', $cart,
            'premise: the charge still has an arm for this coupon type at all');
        $this->assertStringContainsString('fixed product discount', $api,
            'premise: and so does the preview');

        foreach (['app/Models/Cart.php' => $cart, 'app/Http/Controllers/Api/ApiController.php' => $api] as $file => $source) {
            $this->assertStringContainsString('FixedProductDiscountScope::appliesTo', $source, sprintf(
                '%s no longer asks the shared scope predicate. The 2026-12-06 decision is "one '
                . 'rule, both sites"; a site that answers for itself again is how this figure came '
                . 'to have two expressions with opposite signs.',
                $file
            ));

            $this->assertStringNotContainsString('$coupon_applied', $source, sprintf(
                '%s has a membership list of its own again. `$coupon_applied` is the spelling both '
                . 'copies of the inverted rule were written in, so its return is the signature of '
                . 'the defect rather than merely a style question.',
                $file
            ));

            /*
             * THE SECOND AXIS, added with the 2026-12-06 amount ruling. The pair diverged twice:
             * once on WHICH lines the coupon reaches and once on HOW MUCH comes off each. A guard
             * over the scope alone would have let the amount drift apart again in silence, which is
             * what it had already done.
             */
            $this->assertStringContainsString('FixedProductDiscountScope::lineTotalAfter', $source, sprintf(
                '%s no longer asks the shared AMOUNT either. One rule, both sites, applies to the '
                . 'figure as well as the scope: the preview multiplied by the line quantity and the '
                . 'charge did not, so a shopper was promised twice what they were charged on a '
                . 'two-unit line.',
                $file
            ));

            $this->assertStringNotContainsString('* $item->qty', $source, sprintf(
                '%s multiplies by a line quantity again. That is the spelling the preview\'s '
                . 'overstatement was written in, and `test_the_two_sites_take_the_same_amount_on_a_'
                . 'line_with_a_quantity` measures the consequence.',
                $file
            ));
        }
    }
}
