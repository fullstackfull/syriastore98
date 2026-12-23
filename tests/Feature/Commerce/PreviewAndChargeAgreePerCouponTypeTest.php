<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Product;
use App\Support\Commerce\FlashSaleExemption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SeedsTaxedCheckoutFixture;

/**
 * `P04-P2-03` — DOES THE PREVIEW REPORT WHAT THE CHARGE TAKES, FOR EVERY COUPON TYPE THE PRODUCT
 * OFFERS? ONE BASKET, BOTH SIDES, EVERY TYPE.
 * =================================================================================================
 *
 * OWNER INSTRUCTION, 2026-12-06, after three divergences had been found in this one pair of
 * handlers — scope, exclusions and amount, each of them invisible until somebody drove both sides
 * on the same basket:
 *
 *     "for each coupon type the product supports, drive `apply_coupon()` and the charge path on one
 *      identical basket and assert they agree, on both the figure and which lines carry it.
 *      Enumerate the types from their own definition rather than a list you write by hand — a
 *      hand-written list is short by the one nobody thought of ... Where a type diverges, report the
 *      figures before changing anything ... Where a type agrees, the agreement is the deliverable
 *      and a passing case is the evidence."
 *
 * THE TWO SIDES, NAMED SO NEITHER IS A PARAPHRASE:
 *
 *   - the **PREVIEW** is `POST api/{slug}/apply-coupon` (`Api\ApiController::apply_coupon()`), what
 *     a shopper is told before paying and what the shipped Flutter app shows;
 *   - the **CHARGE** is `POST api/{slug}/cart-list` (`Cart::cart_list()` → `total_coupon_price`),
 *     the figure every order writer reduces the basket by. It is the charge because the order
 *     writers take it, not because this file says so: `ApiController::ordersave()` accepts
 *     `apply_coupon`'s answer only when it is positive and no larger than the basket and otherwise
 *     keeps the cart's own total, and the gateway writers price from `CouponBasketAllocator` over
 *     this same cart payload.
 *
 * -------------------------------------------------------------------------------------------------
 * THE ENUMERATION IS READ FROM THE MERCHANT FORMS, WHICH ARE THE TYPES' OWN DEFINITION
 * -------------------------------------------------------------------------------------------------
 * There is no `Coupon` constant and no enum column: `coupons.coupon_type` is a `string` whose
 * migration comment says only *"percentage / flat"* and is already wrong by one. What a merchant
 * can actually create is the `Form::select('coupon_type', [...])` option list in
 * `resources/views/coupon/create.blade.php` and `coupon/edit.blade.php`, so THAT is parsed, both
 * copies are compared with each other, and the result is compared with this file's own case map.
 * A fourth type added to either form fails this file rather than slipping past it — which is the
 * default-deny shape `CLAUDE.md` asks for, and the reason a hand-written list was refused.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT IS MEASURED, ALL OF IT ON ONE BASKET: two 100.00 lines, quantity 1 each, 10% tax exclusive
 * -------------------------------------------------------------------------------------------------
 *
 *     type                       coupon              charge      preview `amount`   verdict
 *     percentage                 10%                  22.00      22.00              AGREE
 *     flat                       30.00                30.00      30.00              AGREE
 *     fixed product discount     10.00, one line      10.00      10.00              AGREE
 *     flat                       5000.00              220.00     5000.00            DIVERGE
 *     percentage (second field)  10%                  22.00      10.00 as
 *                                                                `coupon_discount_amount`
 *                                                                                   DIVERGE
 *     any type, `sale_items` on, basket on sale   30.00 / 10.00  REFUSED             DIVERGE
 *
 * The three agreements are the deliverable the instruction asks for. The three divergences are
 * pinned as MEASUREMENTS, not as desired behaviour: each case says what it read, what it would mean
 * if it changed, and that it is reported for a ruling rather than fixed here. That is the same
 * posture the scope and amount divergences were recorded in before they were ruled on, and both
 * rulings cited the measurement.
 *
 * SQLite, `CACHE_STORE=array`: `Coupon`, `Cart`, `Product` and `FlashSale` are all `Cachable`, so
 * every raw insert here is followed by a `flushCache()` or the handler reads a pre-insert table.
 */
class PreviewAndChargeAgreePerCouponTypeTest extends SecurityTestCase
{
    use RefreshDatabase;
    use SeedsTaxedCheckoutFixture;

    private const UNIT = 100.0;

    /** The basket before any coupon: two 100.00 lines with the 10% band embedded. MEASURED. */
    private const BASKET = 220.0;

    /**
     * EVERY TYPE, AND WHAT EACH IS DRIVEN WITH. The keys are compared against the merchant forms'
     * own option list, so this map cannot silently fall behind the product.
     *
     * @var array<string, array{code: string, amount: float, agreed: float}>
     */
    private const CASES = [
        'percentage' => ['code' => 'SWPCT', 'amount' => 10.0, 'agreed' => 22.0],
        'flat' => ['code' => 'SWFLAT', 'amount' => 30.0, 'agreed' => 30.0],
        'fixed product discount' => ['code' => 'SWFIX', 'amount' => 10.0, 'agreed' => 10.0],
    ];

    /** @var \App\Models\Product */
    private $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedTaxedCheckout(self::UNIT, 1, 10.0, 25.00, [
            'price_type' => 'exclusive', 'shop_price' => 'exclusive',
        ]);

        /* A SECOND LINE, so "which lines carry it" is a question this basket can answer at all. */
        $this->second = Product::forceCreate([
            'name' => 'Sweep second', 'slug' => 'sweep-second-' . uniqid(),
            'price' => self::UNIT, 'sale_price' => self::UNIT, 'product_stock' => 500,
            'track_stock' => 1, 'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->ssStore->id, 'created_by' => $this->ssStore->created_by,
            'tax_id' => (string) $this->ssTax->id,
        ]);

        Cart::forceCreate([
            'customer_id' => $this->ssShopper->id, 'product_id' => $this->second->id,
            'variant_id' => 0, 'qty' => 1, 'price' => self::UNIT, 'store_id' => $this->ssStore->id,
        ]);
        (new Cart)->flushCache();
    }

    // =============================================================================================
    //  THE TWO SIDES, AND THE TYPE ENUMERATION
    // =============================================================================================

    private function coupon(string $type, string $code, float $amount, array $extra = []): void
    {
        DB::table('coupons')->insert(array_merge([
            'coupon_name' => 'sweep ' . $type, 'coupon_code' => $code, 'coupon_type' => $type,
            'discount_amount' => $amount, 'coupon_limit' => 50, 'status' => 1,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));

        (new Coupon)->flushCache();
    }

    private function token(): string
    {
        return $this->ssShopper->createToken('sweep')->plainTextToken;
    }

    /** What the CHARGE takes off this basket: the cart's own `total_coupon_price`. */
    private function charge(string $code): array
    {
        $data = (array) ($this->withHeaders(['Authorization' => 'Bearer ' . $this->token()])
            ->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
                'customer_id' => $this->ssShopper->id, 'coupon_code' => $code,
            ])->json('data') ?? []);

        $this->assertCount(2, $data['product_list'] ?? [],
            'premise: the charge read a two-line basket. A shorter one cannot show which lines '
            . 'carry a discount, and a coupon compared on an empty basket agrees with anything.');

        $this->assertSame(self::BASKET, round((float) ($data['final_price'] ?? -1), 2),
            'premise: the pre-coupon basket is ' . self::BASKET . ' — two 100.00 lines with the '
            . '10% band embedded. Every figure in this file is a fraction of it, the percentage '
            . 'base included, so if this moved nothing below means what it says.');

        return $data;
    }

    /**
     * THE GUEST TWIN OF `charge()`, AND IT EXISTS BECAUSE "WIRED IDENTICALLY" IS NOT EVIDENCE.
     *
     * `Cart::cart_list_cookie()` is the reader a shopper with no account is charged through, and it
     * takes the same `qualifyingUnits()` fourth argument as the signed-in reader. Until this helper
     * existed, the only thing said about it was that it LOOKS like the path next door — and a money
     * path whose evidence is a resemblance is the shape this project keeps paying for: mutating the
     * guest call site alone reddened nothing.
     *
     * A guest basket is REAL `carts` rows whose identity is `cookie_session_id`, not cookie-encoded
     * data, so the rows are created here and the cookie is set on the current request, which is
     * where `Cookie::get()` resolves from.
     *
     * AND THE PREMISE ASSERTION BELOW IS THE FOURTH-WAY-OF-PASSING IN ITS MOST ORDINARY DRESS.
     * ---------------------------------------------------------------------------------------------
     * The first version of this helper read `product_list` off the TOP LEVEL of the return value.
     * `cart_list_cookie()` does not return the basket: it returns the WRAPPED responder payload,
     * `{status, message, data}`, with the basket under `data`. So both guest cases were reading a
     * key that does not exist, and every figure they asserted would have been compared against a
     * default. **The premise assertion FAILED instead of agreeing with the expectation** — it said
     * *"actual size 0 matches expected size 2"* — and that is the only reason the mistake was
     * found. There was no syntax error, no exception and no 500; an `?? []` and a tolerant
     * comparison would have published two green cases over a path neither of them touched.
     *
     * Which is the whole argument for a premise assertion on a helper: the expensive failure is not
     * the wrong figure, it is the right figure asserted against nothing.
     *
     * @param  array<int, array{0: \App\Models\Product, 1: int}>  $lines  product and quantity
     */
    private function guestCharge(string $code, array $lines): array
    {
        $sid = 'sweep-guest-' . uniqid();

        foreach ($lines as [$product, $qty]) {
            Cart::forceCreate([
                'customer_id' => 0, 'product_id' => $product->id, 'variant_id' => 0,
                'qty' => $qty, 'price' => self::UNIT, 'store_id' => $this->ssStore->id,
                'cookie_session_id' => $sid,
            ]);
        }
        (new Cart)->flushCache();

        request()->cookies->set('cart', $sid);

        /*
         * `cart_list_cookie()` returns the WRAPPED responder payload -- `{status, message, data}`
         * -- not the basket. The first version of this helper read `product_list` off the top
         * level, got an empty array, and the premise assertion below said so instead of agreeing
         * with the expectation. That is the premise check doing its job: unwrapped, the two guest
         * cases would have asserted against a key that does not exist.
         */
        $payload = json_decode(json_encode(Cart::cart_list_cookie(
            ['slug' => $this->ssStore->slug, 'coupon_code' => $code],
            $this->ssStore->id
        )), true);

        $data = (array) ($payload['data'] ?? []);

        $this->assertCount(count($lines), $data['product_list'] ?? [],
            'premise: the GUEST reader saw the basket this case built. A guest resolves no tenant '
            . 'and `null_tenant => open` adds no predicate, so an empty read here would agree with '
            . 'any expectation rather than failing.');

        return $data;
    }

    /** What the PREVIEW reports for the same basket, accepted or refused. */
    private function preview(string $code): array
    {
        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $this->token(),
            'Accept' => 'application/json',
        ])->postJson('/api/' . $this->ssStore->slug . '/apply-coupon', [
            'coupon_code' => $code,
            'customer_id' => $this->ssShopper->id,
            'sub_total' => self::UNIT * 2,
        ]);

        $this->assertSame(200, $response->status(),
            'premise: the preview answered. `ApiResponser::error()` is HTTP 200 with `status: 0`, '
            . 'so a refusal is 200 too and the status field is what distinguishes them.');

        return (array) $response->json();
    }

    /**
     * The coupon types a merchant can create, read from the `Form::select` option list in a
     * merchant form. Comments are irrelevant here — the list is parsed out of the directive itself
     * — but the pattern is anchored on the field name so a different select cannot match.
     *
     * @return array<int, string>
     */
    private function typesOfferedBy(string $view): array
    {
        $source = (string) file_get_contents(base_path($view));

        $this->assertMatchesRegularExpression("/Form::select\(\s*'coupon_type'/", $source,
            $view . ' no longer builds the type control with `Form::select(\'coupon_type\', ...)`, '
            . 'so this enumeration is reading nothing and every type case below could be absent '
            . 'without anything failing. Re-read the form before trusting this file.');

        /*
         * THE OPTION ARRAY ONLY, BY BALANCED BRACKETS. A fixed-length window after
         * `'coupon_type'` was the first attempt and it read the control's ATTRIBUTE array too, so
         * the enumeration came back with `class`, `id` and `data-role` in it as coupon types -- a
         * census that matched more than its subject and would have been satisfied by the wrong
         * thing. The second argument of the directive is the list; nothing else is.
         */
        $offset = (int) strpos($source, "'coupon_type'");
        $open = (int) strpos($source, '[', $offset);
        $depth = 0;
        $close = $open;

        for ($i = $open; $i < strlen($source); $i++) {
            if ($source[$i] === '[') {
                $depth++;
            } elseif ($source[$i] === ']') {
                $depth--;

                if ($depth === 0) {
                    $close = $i;
                    break;
                }
            }
        }

        $this->assertGreaterThan($open, $close,
            $view . ': the option array after `\'coupon_type\'` does not close, so this '
            . 'enumeration read nothing');

        preg_match_all(
            "/'([^']+)'\s*=>\s*(?:__\()?'[^']*'/",
            substr($source, $open, $close - $open + 1),
            $matches
        );

        return array_values(array_unique($matches[1]));
    }

    public function test_premise_the_types_are_enumerated_from_the_merchant_forms_and_not_by_hand(): void
    {
        $create = $this->typesOfferedBy('resources/views/coupon/create.blade.php');
        $edit = $this->typesOfferedBy('resources/views/coupon/edit.blade.php');

        $this->assertNotEmpty($create, 'premise: the create form offers at least one type');

        sort($create);
        sort($edit);

        $this->assertSame($create, $edit,
            'THE TWO MERCHANT FORMS OFFER DIFFERENT COUPON TYPES, so "the types the product '
            . 'supports" has two answers and a coupon may be creatable but not editable, or the '
            . 'reverse. create: ' . implode(', ', $create) . ' / edit: ' . implode(', ', $edit));

        $driven = array_keys(self::CASES);
        sort($driven);

        $this->assertSame($create, $driven,
            'A COUPON TYPE THE MERCHANT FORM OFFERS IS NOT DRIVEN BY THIS FILE (or one driven here '
            . 'is no longer offered). This is the whole point of parsing the form instead of '
            . 'writing the list down: a new type arrives with no preview-versus-charge evidence at '
            . 'all, and three divergences have already been found in the three that exist. '
            . 'offered: ' . implode(', ', $create) . ' / driven: ' . implode(', ', $driven));
    }

    // =============================================================================================
    //  THE AGREEMENTS — the deliverable
    // =============================================================================================

    /**
     * `percentage`: 10% of the basket. The interesting half is the BASE — the charge takes 10% of
     * 220.00 (the tax INSIDE the base), so a preview that took 10% of the 200.00 of goods would
     * report 20.00 against a charged 22.00. It does not: both read 22.00.
     */
    public function test_the_two_sides_agree_on_a_percentage_coupon_including_the_base(): void
    {
        $this->assertAgreement('percentage');
    }

    /** `flat`: a fixed amount, once per basket, where the basket can afford it. */
    public function test_the_two_sides_agree_on_a_flat_coupon_within_the_basket(): void
    {
        $this->assertAgreement('flat');
    }

    /**
     * `fixed product discount`: after the two owner rulings of 2026-12-06 the scope and the amount
     * are each one shared expression, so this agreement is the one that was bought rather than
     * found. `FixedProductDiscountTwoAnswersTest` holds the per-line detail; this case is here so
     * the type is covered by the same sweep as the others and a regression shows up in both.
     */
    public function test_the_two_sides_agree_on_a_fixed_product_discount(): void
    {
        $this->assertAgreement('fixed product discount', [
            'applied_product' => (string) $this->second->id,
            'exclude_product' => '', 'applied_categories' => '', 'exclude_categories' => '',
        ]);
    }

    /**
     * `P4-F153` — `coupon_limit_x_item`, THE MERCHANT'S PER-ITEM LIMIT: ENFORCED WHERE THE SHOPPER
     * IS SHOWN A FIGURE, INERT WHERE THEY ARE CHARGED.
     *
     * The field is fully configurable — the control is on `coupon/create.blade.php` and
     * `edit.blade.php`, labelled *"Limit usage to X items"* in both catalogues, and
     * `CouponController` writes it on store and on update — and `apply_coupon()` honoured it while
     * `Cart`, `CouponBasketAllocator` and `PaymentService` held **ZERO** occurrences of the column.
     * A merchant could therefore set a limit, read it back on the edit screen, watch the storefront
     * quote it, and still be charged as though they had set nothing. Measured before the fix, on a
     * 10.00 `fixed product discount` naming one line with the limit set to 1:
     *
     *     basket                               charge     preview
     *     two qty-1 lines, one named            10.00       5.00
     *     the named line at qty 2               10.00       3.33
     *     two qty-1 lines plus a third          10.00       3.33
     *
     * THREE THINGS IN ONE TABLE. (a) The charge never moves: the limit is inert where the money is,
     * and the merchant pays twice what they allowed. (b) The third row shows the shopper's OTHER
     * purchase shrinking the merchant's allowance, because the shipped clause divided by
     * `array_sum($quty)` — the whole basket's quantity, qualifying or not. (c) Rows two and three
     * are the SAME figure from different causes, which is the proof that the old divisor was not
     * asking about the coupon at all.
     *
     * AFTER: one expression, `FixedProductDiscountScope::itemLimitFactor()` over
     * `::qualifyingUnits()`, asked by the charge's allocator and by both preview arms —
     * **10.00 / 5.00 / 10.00**, the two sides agreeing on every row.
     */
    public function test_the_per_item_limit_binds_on_the_charge_and_not_only_on_the_preview(): void
    {
        $this->limitedCoupon(1);

        $charge = $this->charge('SWXITEM');
        $preview = $this->preview('SWXITEM');

        $this->assertSame(1, $preview['status'] ?? 0,
            'premise: a limited coupon is still ACCEPTED. A limit narrows what the coupon is worth; '
            . 'it does not refuse it — the same ruling as `sale_items`. It answered: '
            . json_encode($preview['data']['message'] ?? null));

        $this->assertSame(10.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'ONE qualifying unit against a limit of 1, so the limit does not bind and the charge is '
            . 'the undiscounted 10.00. If this reads 5.00 the factor is being applied when units '
            . 'equal the limit, which takes money from the merchant that their own limit allows.');

        $this->assertSame(
            round((float) ($charge['total_coupon_price'] ?? -1), 2),
            round((float) ($preview['data']['amount'] ?? -2), 2),
            'and the preview agrees. It said 5.00 before this fix — half, because it divided the '
            . 'discount by the WHOLE basket quantity (2) and multiplied by the limit (1).'
        );
    }

    /**
     * WHERE THE LIMIT REALLY BINDS, AND THE ONE CHARGE FIGURE THIS SLICE MOVES.
     *
     * The qualifying line holds TWO units against a limit of one, so the coupon keeps half: charge
     * **10.00 -> 5.00**. That is a real re-pricing of a live basket and it is the merchant's own
     * limit taking effect for the first time, which is why it is asserted with the before figure in
     * the message rather than only the after.
     */
    public function test_two_qualifying_units_against_a_limit_of_one_halves_the_discount(): void
    {
        $this->limitedCoupon(1);
        DB::table('carts')->where('product_id', $this->second->id)->update(['qty' => 2]);
        (new Cart)->flushCache();

        $charge = (array) ($this->withHeaders(['Authorization' => 'Bearer ' . $this->token()])
            ->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
                'customer_id' => $this->ssShopper->id, 'coupon_code' => 'SWXITEM',
            ])->json('data') ?? []);
        $preview = $this->preview('SWXITEM');

        $this->assertSame(5.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'TWO qualifying units, limit one: the coupon keeps half. The charge gave the full 10.00 '
            . 'before this slice, ignoring the column entirely — this 5.00 is the only charge '
            . 'figure the limit moves, and it moves it toward what the merchant configured.');

        $this->assertSame(
            round((float) ($charge['total_coupon_price'] ?? -1), 2),
            round((float) ($preview['data']['amount'] ?? -2), 2),
            'and the preview agrees, from the same expression. It said 3.33 before — the discount '
            . 'over THREE basket units rather than two qualifying ones.'
        );
    }

    /**
     * THE DEFECT IN THE OLD DIVISOR, WHICH IS A DIFFERENT DEFECT FROM THE MISSING ENFORCEMENT.
     *
     * A product the coupon does not name is added to the basket, and nothing about the coupon or
     * its limit has changed. Before: the preview fell **5.00 -> 3.33**, because the divisor was the
     * whole basket's quantity — so a shopper's unrelated purchase consumed the merchant's per-item
     * allowance. After: 10.00, unchanged by the third line, because the units are counted over the
     * lines the coupon may actually discount.
     */
    public function test_an_unrelated_product_in_the_basket_cannot_move_the_merchants_limit(): void
    {
        $this->limitedCoupon(1);

        $third = Product::forceCreate([
            'name' => 'Sweep third', 'slug' => 'sweep-third-' . uniqid(),
            'price' => self::UNIT, 'sale_price' => self::UNIT, 'product_stock' => 500,
            'track_stock' => 1, 'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->ssStore->id, 'created_by' => $this->ssStore->created_by,
            'tax_id' => (string) $this->ssTax->id,
        ]);
        Cart::forceCreate([
            'customer_id' => $this->ssShopper->id, 'product_id' => $third->id,
            'variant_id' => 0, 'qty' => 1, 'price' => self::UNIT, 'store_id' => $this->ssStore->id,
        ]);
        (new Cart)->flushCache();

        $charge = (array) ($this->withHeaders(['Authorization' => 'Bearer ' . $this->token()])
            ->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
                'customer_id' => $this->ssShopper->id, 'coupon_code' => 'SWXITEM',
            ])->json('data') ?? []);
        $preview = $this->preview('SWXITEM');

        $this->assertSame(10.0, round((float) ($preview['data']['amount'] ?? -1), 2),
            'A THIRD PRODUCT THE COUPON DOES NOT NAME MUST NOT MOVE THE FIGURE. 3.33 here is the '
            . 'pre-fix reading, in which the shopper buying something else shrank the discount the '
            . 'merchant had authorised on a different product.');

        $this->assertSame(
            round((float) ($charge['total_coupon_price'] ?? -1), 2),
            round((float) ($preview['data']['amount'] ?? -2), 2),
            'and the two sides still agree with a non-qualifying line present'
        );
    }

    /**
     * A LIMIT LARGER THAN THE BASKET MUST NOT INFLATE THE DISCOUNT — THE CASE THAT MAKES THE CAP
     * ONE ASSERTABLE DECISION INSTEAD OF TWO THAT COVER FOR EACH OTHER.
     *
     * `itemLimitFactor()` first read `if ($qualifyingUnits <= $limit) { return 1.0; }` and then
     * divided, which is the same rule twice: mutating that comparison from `<=` to `<` reddened
     * **nothing**, because at units equal to the limit the division returns 1.0 anyway. The
     * comparison is now gone and the ratio is clamped with `min(1.0, ...)`, and this case is what
     * holds the clamp: ONE qualifying unit against a limit of TWO, where the unclamped ratio is
     * **2.0** and would turn the merchant's limit into a DOUBLING — 20.00 taken off a 10.00
     * coupon. Replacing `min` with `max`, or dropping the clamp, reddens this and nothing else.
     *
     * A limit the basket cannot reach is also the common configuration — a merchant who writes
     * "limit 5" on a coupon most shoppers use once — so this is the arithmetic most baskets with a
     * limit set actually take.
     */
    public function test_a_limit_larger_than_the_basket_cannot_inflate_the_discount(): void
    {
        $this->limitedCoupon(2);

        $charge = (array) ($this->withHeaders(['Authorization' => 'Bearer ' . $this->token()])
            ->postJson('/api/' . $this->ssStore->slug . '/cart-list', [
                'customer_id' => $this->ssShopper->id, 'coupon_code' => 'SWXITEM',
            ])->json('data') ?? []);
        $preview = $this->preview('SWXITEM');

        $this->assertSame(10.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'ONE QUALIFYING UNIT AGAINST A LIMIT OF TWO IS THE WHOLE COUPON, NOT DOUBLE IT. '
            . '20.00 here is the unclamped ratio 2/1, i.e. a per-item LIMIT paying out as a '
            . 'per-item BONUS, which is the direction a merchant would never discover from the '
            . 'form.');

        $this->assertSame(10.0, round((float) ($preview['data']['amount'] ?? -1), 2),
            'and the preview takes the same clamp from the same expression');
    }

    /**
     * THE NO-LIMIT PATH IS UNTOUCHED, which is the control for every figure above: the factor is
     * 1.0 for a coupon with no limit set, so the agreement this file already pinned at 10.00 cannot
     * have been bought by the new expression.
     */
    public function test_a_coupon_with_no_item_limit_is_priced_exactly_as_before(): void
    {
        $this->coupon('fixed product discount', 'SWNOLIM', 10.0, [
            'applied_product' => (string) $this->second->id,
            'exclude_product' => '', 'applied_categories' => '', 'exclude_categories' => '',
        ]);

        $this->assertNull(
            Coupon::withoutGlobalScopes()->where('coupon_code', 'SWNOLIM')->firstOrFail()->coupon_limit_x_item,
            'premise: the control coupon really has no limit. `coupon_limit_x_item` is NOT in '
            . '`Coupon::$fillable`, so a value handed to a mass-assigning fixture would be dropped '
            . 'and this control would pass for the wrong reason — the fixture inserts raw.'
        );

        $this->assertSame(10.0, round((float) ($this->charge('SWNOLIM')['total_coupon_price'] ?? -1), 2),
            'an unlimited coupon still takes its 10.00');

        $this->assertSame(10.0, round((float) ($this->preview('SWNOLIM')['data']['amount'] ?? -1), 2),
            'and the preview still agrees');
    }

    /**
     * THE LIMIT IS READ FROM THE PRODUCT AND IS NOT A SECOND ENGINE: a census, because the way this
     * family's defects arrived was one arm of a rule being rewritten and another left behind — four
     * copies of a flash-sale collector with three unguarded (`P4-F152`), three copies of a scope
     * rule with two signs (`P4-F118`).
     */
    public function test_the_item_limit_has_one_implementation_and_every_side_asks_it(): void
    {
        $owners = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            if (str_contains($this->withoutPhpComments((string) file_get_contents($file)), 'coupon_limit_x_item')) {
                $owners[] = basename($file);
            }
        }

        sort($owners);

        $this->assertSame(['CouponController.php', 'FixedProductDiscountScope.php'], $owners,
            'ONLY THE WRITER AND THE PREDICATE MAY NAME THE COLUMN. `apply_coupon()` named it '
            . 'directly and `Cart` never did, which is precisely how one side enforced a limit the '
            . 'other ignored. A third file here is a second reading of the merchant\'s limit; if it '
            . 'is the fix, move the rule into the predicate instead.');
    }

    /** A `fixed product discount` of 10.00 naming the second line, limited to `$x` items. */
    private function limitedCoupon(int $x): void
    {
        $this->coupon('fixed product discount', 'SWXITEM', 10.0, [
            'applied_product' => (string) $this->second->id,
            'exclude_product' => '', 'applied_categories' => '', 'exclude_categories' => '',
            'coupon_limit_x_item' => $x,
        ]);
    }

    private function assertAgreement(string $type, array $extra = []): void
    {
        $case = self::CASES[$type];

        $this->coupon($type, $case['code'], $case['amount'], $extra);

        $charge = $this->charge($case['code']);
        $preview = $this->preview($case['code']);

        $this->assertSame(1, $preview['status'] ?? 0, sprintf(
            'premise: the preview ACCEPTED a `%s` coupon this basket can afford. It answered: %s. '
            . 'A refusal compared against a charge is the `sale_items` divergence below, not this '
            . 'case.',
            $type,
            json_encode($preview['data']['message'] ?? $preview)
        ));

        $chargeFigure = round((float) ($charge['total_coupon_price'] ?? -1), 2);
        $previewFigure = round((float) ($preview['data']['amount'] ?? -1), 2);

        $this->assertSame($case['agreed'], $chargeFigure, sprintf(
            'the CHARGE on a `%s` coupon moved: %s against the %s this basket has always lost. '
            . 'The charge is the side the owner rulings of 2026-12-06 call correct, so a change '
            . 'here is a re-pricing of every such coupon.',
            $type, number_format($chargeFigure, 2), number_format($case['agreed'], 2)
        ));

        $this->assertSame($chargeFigure, $previewFigure, sprintf(
            'THE PREVIEW AND THE CHARGE DISAGREE ON A `%s` COUPON: the shopper is told %s and the '
            . 'basket loses %s. Three divergences in this pair have already been ruled on (scope, '
            . 'exclusions, amount) and in each the preview was the side that was wrong; a preview '
            . 'ABOVE the charge misleads at the moment of payment.',
            $type, number_format($previewFigure, 2), number_format($chargeFigure, 2)
        ));
    }

    // =============================================================================================
    //  THE DIVERGENCES — measured, reported, NOT changed here
    // =============================================================================================

    /**
     * `P4-F149`, RULED AND CLOSED 2026-12-06 — THE PREVIEW CARRIES THE CHARGE'S CAP.
     *
     * **WHAT THIS CASE ASSERTED WHEN IT WAS A DIVERGENCE, verbatim, because it is the report the
     * ruling answered:** *"MEASURED, NOT WANTED: the PREVIEW reports the coupon's configured
     * 5000.00 against a basket that can lose at most 220.00 … and the same payload publishes a
     * NEGATIVE `discount_price` (basket 220.00 - configured 5000.00) beside its own `final_price`
     * of 0.00. A negative money field reaches the shipped Flutter app, which is why this is pinned
     * separately from the figure above."* And: *"and the self-contradiction is the point: the
     * payload says the shopper pays nothing and that the discount is -4780.00"*.
     *
     * THE RULING: *"Publishing `amount` 5000.00 against a charge of 220.00 is bad; publishing
     * `discount_price` -4780.00 beside its own `final_price` of 0.00 is worse, because the payload
     * contradicts ITSELF and a client has no way to tell which number to believe. The charge's
     * `P4-2` cap is correct. Apply the same cap to the preview, and let a discount never exceed the
     * basket."*
     *
     * MEASURED AFTER IT, same coupon and same basket: `amount` **5000.00 → 220.00**,
     * `discount_price` **-4780.00 → 0.00**, charge unchanged at 220.00. The cap is not a second
     * `min()`: `CouponBasketAllocator::basketDiscountFor()` is the expression the CHARGE allocates
     * from, so the two agree by construction.
     */
    public function test_a_flat_coupon_larger_than_the_basket_is_capped_on_both_sides(): void
    {
        $this->coupon('flat', 'SWBIG', 5000.0);

        $charge = $this->charge('SWBIG');
        $preview = $this->preview('SWBIG');

        $this->assertSame(1, $preview['status'] ?? 0, 'premise: the preview accepted it');

        $this->assertSame(self::BASKET, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'the CHARGE caps the discount at the basket, which is `P4-2`\'s fix. If this is now '
            . '5000.00 a coupon pays the shopper and that is a live money defect.');

        $this->assertSame(self::BASKET, round((float) ($preview['data']['amount'] ?? -1), 2),
            'AND SO DOES THE PREVIEW, since the 2026-12-06 ruling. It reported the configured '
            . '5000.00 against a basket that can lose at most ' . self::BASKET . ' until then. A '
            . 'reading of 5000.00 is that divergence back.');

        $this->assertSame(0.0, round((float) ($preview['data']['discount_price'] ?? -1), 2),
            'and `discount_price` is 0.00 rather than the -4780.00 it published beside its own '
            . 'final_price of 0.00 — the payload no longer contradicts itself, which is the half '
            . 'of the ruling about what reaches the shipped Flutter app.');

        $this->assertSame(0.0, round((float) ($preview['data']['final_price'] ?? -1), 2),
            'and the two agree: nothing left to pay, and a discount equal to the basket');
    }

    /**
     * DIVERGENCE 2 — on a `percentage` coupon the preview publishes the configured RATE in a field
     * named like money, beside the money in another field of the same response.
     *
     * MEASURED: `amount` **22.00** (the money, and it agrees with the charge) while
     * `coupon_discount_amount` is **10.00** — the percent. `apply_coupon()` assigns
     * `$coupon_array['coupon_discount_amount'] = $coupon->discount_amount` on the non-fixed arm and
     * `$coupon_array['amount'] = SetNumber($amount)` after the percentage has been resolved to
     * money, so both are true to their own source and the response carries two different numbers
     * for one discount. `coupon_info.coupon_discount_amount` is built from the same value, which is
     * the field a client posts back to `order-save` — harmless for the CHARGE, because
     * `P01-SEC-14` D1 writes the money from the server's own verdict, and a display question
     * otherwise.
     *
     * **RULED AS `D-28`, 2026-12-06, AND THE RULING IS CANDIDATE (B):** *"add
     * `coupon_applied_amount` carrying the money. Do not change what `coupon_discount_amount`
     * returns."* The shipped admin app reads neither key -- measured, both ZERO in its `lib/` --
     * but the storefront themes and the Lynomia chat surface are separate clients and were not
     * measured, so re-pointing the existing key would silently re-price every client reading it
     * today. **No money is wrong on the wire; only the NAME is.**
     *
     * So this case now pins THREE things on one basket where the rate and the money DIFFER, which
     * is the only kind of basket on which any of it is observable: the rate stays where it was, the
     * money arrives under the new name, and **the two are asserted to be different numbers** so
     * that nobody can "simplify" them into one and have the suite agree.
     */
    public function test_the_preview_publishes_the_rate_and_the_money_in_one_response_for_a_percentage_coupon(): void
    {
        $case = self::CASES['percentage'];
        $this->coupon('percentage', $case['code'], $case['amount']);

        $charge = $this->charge($case['code']);
        $preview = $this->preview($case['code']);

        $this->assertSame(22.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'premise: the charge takes 10% of the ' . self::BASKET . ' basket');

        $this->assertSame(22.0, round((float) ($preview['data']['amount'] ?? -1), 2),
            'premise: and `amount` agrees with it, which is why this case is about a second field '
            . 'rather than about the headline figure');

        $this->assertSame(10.0, round((float) ($preview['data']['coupon_discount_amount'] ?? -1), 2),
            'MEASURED, NOT WANTED: `coupon_discount_amount` carries the configured RATE (10) and '
            . 'not the money (22.00), in the same response as `amount`. If this now reads 22.00 '
            . 'the contract question has been decided; if it reads something else again, a third '
            . 'reading of one discount has appeared.');

        $this->assertSame(
            round((float) ($preview['data']['coupon_discount_amount'] ?? -1), 2),
            round((float) ($preview['data']['coupon_info']['coupon_discount_amount'] ?? -2), 2),
            'and `coupon_info.coupon_discount_amount` — the field a client posts back to '
            . '`order-save` — is built from the same value, which is how a display question gets '
            . 'as far as an order payload. The CHARGE is unaffected: `P01-SEC-14` D1 writes the '
            . 'money from the server\'s own verdict.'
        );

        // `D-28`: the money now arrives under a name that cannot be read as a rate, at the top
        // level AND inside the `coupon_info` a client round-trips to `order-save`.
        foreach ([
            'coupon_applied_amount' => $preview['data']['coupon_applied_amount'] ?? null,
            'coupon_info.coupon_applied_amount' => $preview['data']['coupon_info']['coupon_applied_amount'] ?? null,
        ] as $key => $value) {
            $this->assertNotNull($value, "`{$key}` is missing. `D-28` adds it; removing it is a "
                . 'contract break on a key a client may now read.');

            $this->assertSame(22.0, round((float) $value, 2),
                "`{$key}` must be the MONEY -- 10% of the " . self::BASKET . ' basket, the same '
                . 'figure as `amount` and as the charge. Reading 10.00 here means it has been '
                . 'wired to the configured value and the new key is as ambiguous as the old one.');
        }

        $this->assertNotSame(
            round((float) ($preview['data']['coupon_discount_amount'] ?? -1), 2),
            round((float) ($preview['data']['coupon_applied_amount'] ?? -2), 2),
            'AND THE TWO KEYS MUST BE DIFFERENT NUMBERS ON THIS BASKET. This is the assertion that '
            . 'stops a later "simplification" of two fields into one: a 10% coupon on a '
            . self::BASKET . ' basket is the cheapest fixture on which the rate (10.00) and the '
            . 'money (22.00) cannot be confused, and `fixed product discount` and `flat` both make '
            . 'them coincide, which is why neither of those types can carry this case.'
        );

        $this->assertSame(
            10.0,
            round((float) ($preview['data']['coupon_info']['coupon_discount_number'] ?? -1), 2),
            'and `coupon_info.coupon_discount_number` already carried the configured value before '
            . 'this ruling, under the name `order_coupon_details` uses for it — which is the '
            . 'evidence that `coupon_discount_amount` is the key whose NAME is wrong, not its value.'
        );
    }

    /**
     * `P4-F151`, RULED AND CLOSED 2026-12-06 — `coupons.sale_items` NARROWS THE APPLICABLE LINE
     * SET, ON BOTH SIDES, AND REFUSES THE COUPON ON NEITHER.
     *
     * **WHAT THIS CASE ASSERTED WHEN IT WAS A DIVERGENCE, verbatim:** *"MEASURED, NOT WANTED: the
     * PREVIEW refuses the coupon outright because every line is on flash sale and `sale_items` is
     * on … and the refusal reaches the shopper as "This coupon has expired.", which is not what
     * happened — the coupon is live and the basket is on sale … AND THE CHARGE GIVES THE FULL 30.00
     * ANYWAY, because `Cart` never reads `coupons.sale_items`. So the merchant pays a discount
     * their coupon excluded while the shopper was told the coupon was dead."*
     *
     * THE RULING: *"`sale_items` narrows the applicable line set. It does not refuse the coupon …
     * The charge must honour the flag … The preview must stop refusing the coupon, and above all
     * must stop saying 'This coupon has expired' about a LIVE coupon … exclusion narrows the set
     * the coupon applies to; it does not kill the coupon. A basket with one sale line and one
     * ordinary line gets the discount on the ordinary line. A basket where every line is excluded
     * gets no discount and a sentence saying WHY."*
     *
     * MEASURED AFTER IT, in minor units, on the same basket of two 11,000 lines:
     *
     *     every line on sale, flat 3,000      charge 3,000 -> **0**   preview refused, new message
     *     one line on sale, flat 3,000        charge 3,000 = preview 3,000, ON THE ELIGIBLE LINE
     *     named line on sale, fixed 1,000     charge 1,000 -> **0**   preview refuses, no expiry claim
     *
     * The middle row is the one that needed more than a per-line refusal: `flat` is a BASKET amount
     * allocated pro rata, so refusing the sale line alone would have given the eligible line
     * `3,000 x 11,000 / 22,000 = 1,500` and thrown the other half away. The coupon is now worth
     * `min(configured, eligible subtotal)` and is spread over the eligible mass —
     * `FlashSaleExemption::eligibleSubtotal()`, asked by the charge's allocator and by the preview.
     */
    public function test_a_basket_whose_every_line_is_on_sale_gets_no_discount_and_is_told_why(): void
    {
        $this->coupon('flat', 'SWSALE', 30.0, ['sale_items' => 1]);
        $this->flashSale([$this->ssProduct->id, $this->second->id]);

        $charge = $this->charge('SWSALE');
        $preview = $this->preview('SWSALE');

        $this->assertSame(0.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'THE CHARGE MUST HONOUR THE FLAG. It read 30.00 until the 2026-12-06 ruling, because '
            . '`Cart` never asked `coupons.sale_items` at all — the merchant paid a discount their '
            . 'own coupon excluded. A reading of 30.00 is that money leak back.');

        $this->assertSame(0, $preview['status'] ?? 1,
            'and the preview still refuses a basket with no eligible line — "no discount" is the '
            . 'right answer here; what changed is the REASON it gives');

        $this->assertSame('This coupon does not apply to items on sale.',
            trim((string) ($preview['data']['message'] ?? '')),
            'AND IT MUST NOT SAY THE COUPON HAS EXPIRED. The ruling: that message "is false on its '
            . 'face and it is the kind of sentence a merchant reads in a support ticket and cannot '
            . 'explain". The coupon is live; the basket is on sale. Read: '
            . ($preview['data']['message'] ?? '(none)'));
    }

    public function test_a_basket_with_one_sale_line_gets_the_whole_coupon_on_the_other_line(): void
    {
        $this->coupon('flat', 'SWMIX', 30.0, ['sale_items' => 1]);
        $this->flashSale([$this->second->id]);

        $charge = $this->charge('SWMIX');
        $preview = $this->preview('SWMIX');

        $this->assertSame(1, $preview['status'] ?? 0,
            'THE COUPON IS NOT KILLED BY ONE EXCLUDED LINE. It was refused outright until the '
            . 'ruling — "exclusion narrows the set the coupon applies to; it does not kill the '
            . 'coupon". It answered: ' . json_encode($preview['data']['message'] ?? null));

        $this->assertSame(30.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'and the WHOLE 30.00 comes off, not the 15.00 a pro-rata share over the full basket '
            . 'would give: the coupon is worth min(configured, eligible subtotal) and is spread '
            . 'over the eligible mass. 15.00 here means the eligible subtotal is not reaching the '
            . 'allocator and half the discount is being thrown away.');

        $this->assertSame(
            round((float) ($charge['total_coupon_price'] ?? -1), 2),
            round((float) ($preview['data']['amount'] ?? -2), 2),
            'and the preview reports the same figure, from the same definition'
        );

        /*
         * WHICH LINE CARRIES IT, which the instruction asks for and the cart payload cannot answer:
         * `product_list` publishes no per-line coupon share (`discount_price` there is the PRODUCT
         * discount, 0.00 on this fixture). So the charge's own distributor is asked directly —
         * `CouponBasketAllocator` is what `cart_list` calls per line, not a re-implementation of
         * it.
         */
        $coupon = \App\Models\Coupon::withoutGlobalScopes()->where('coupon_code', 'SWMIX')->firstOrFail();
        $lines = [[$this->ssProduct->id, 110.0], [$this->second->id, 110.0]];

        $allocator = \App\Services\Commerce\CouponBasketAllocator::forBasket(
            $coupon,
            220.0,
            \App\Support\Commerce\FlashSaleExemption::eligibleSubtotal($coupon, $lines)
        );

        $this->assertSame(0.0, round($allocator->discountForLine(110.0, $this->second->id, null), 2),
            'the line ON SALE carries none of it');

        $this->assertSame(30.0, round($allocator->discountForLine(110.0, $this->ssProduct->id, null), 2),
            'and the ORDINARY line carries all of it, which is the ruling\'s own sentence: "A '
            . 'basket with one sale line and one ordinary line gets the discount on the ordinary '
            . 'line."');
    }

    /**
     * The per-line type, where the coupon names exactly one product and that product is on sale:
     * nothing applies, on either side, and the preview's refusal is the pre-existing
     * *"not applicable to selected products"* — truthful, and not an expiry claim.
     */
    public function test_a_fixed_product_discount_whose_named_line_is_on_sale_discounts_nothing(): void
    {
        $this->coupon('fixed product discount', 'SWFIXSALE', 10.0, [
            'sale_items' => 1, 'applied_product' => (string) $this->second->id,
            'exclude_product' => '', 'applied_categories' => '', 'exclude_categories' => '',
        ]);
        $this->flashSale([$this->second->id]);

        $charge = $this->charge('SWFIXSALE');
        $preview = $this->preview('SWFIXSALE');

        $this->assertSame(0.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'the charge takes nothing: the only line the coupon names is on sale and the coupon '
            . 'excludes sale items. It took 10.00 until the ruling.');

        $this->assertSame(0, $preview['status'] ?? 1,
            'and the preview offers nothing either, so the two agree in substance');

        $this->assertStringNotContainsString('expired',
            strtolower((string) ($preview['data']['message'] ?? '')),
            'AND NOT BY CLAIMING THE COUPON HAS EXPIRED. The message here is the pre-existing '
            . '"not applicable to selected products", which is truthful about a live coupon whose '
            . 'only named line is excluded. Read: ' . ($preview['data']['message'] ?? '(none)'));
    }

    /**
     * `P4-F152`, FIXED WITH THE RULING: a `flash_sales` row whose `sale_product` is NULL is skipped,
     * not a TypeError.
     *
     * Three of the four copies of the collector spread `array_merge(...)` over a `json_decode` of
     * that column with no `is_array()` guard, so such a row was a fatal rather than a refused line
     * — and this is the only case in the file that would have been a 500 rather than a wrong
     * figure. MEASURED: both sides report 30.00 with the null row present and an active sale that
     * covers nothing.
     */
    public function test_a_flash_sale_row_with_no_products_is_skipped_rather_than_fatal(): void
    {
        $this->coupon('flat', 'SWNULL', 30.0, ['sale_items' => 1]);

        DB::table('flash_sales')->insert([
            'name' => 'sweep-null-' . uniqid(), 'sale_product' => null,
            'is_active' => 1, 'created_by' => $this->ssStore->created_by,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\FlashSale)->flushCache();

        $charge = $this->charge('SWNULL');
        $preview = $this->preview('SWNULL');

        $this->assertSame(1, $preview['status'] ?? 0,
            'premise: the preview answered at all. Before the guard this was a TypeError from '
            . '`array_merge(...)` over a null, i.e. a 500 rather than a coupon decision.');

        $this->assertSame(30.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'and a sale row naming no products excludes nothing, so the coupon applies in full');

        $this->assertSame(30.0, round((float) ($preview['data']['amount'] ?? -1), 2),
            'on both sides');
    }

    /**
     * THE CENSUS BEHIND `P4-F151`, INVERTED BY THE FIX AND KEPT AS THE GUARD.
     *
     * **WHAT IT ASSERTED BEFORE, verbatim:** *"THE SET OF FILES THAT MENTION `sale_items` HAS
     * CHANGED. Divergence 3 rests on there being exactly two — the preview endpoint and the
     * merchant form's writers — and no charge-path file."* That was the defect: the flag's meaning
     * lived in the preview and nowhere in the charge.
     *
     * It now asserts the shape the ruling asked for — *"the flag's meaning lives in one expression
     * that the preview and `Cart` both call, so the two-file census you just wrote stays the guard
     * rather than becoming the thing to work around"* — in both directions:
     *
     *   - the COLUMN is read in exactly two files: the shared predicate, and the merchant writers
     *     that set it. `apply_coupon()` no longer names it at all (its four copies of the collector
     *     are gone);
     *   - and every side that must honour it REFERENCES the predicate: the preview, the charge's
     *     per-line function, and the charge's basket allocator.
     *
     * A third file naming the column is a second copy of the flag's meaning; a side that stops
     * referencing the predicate has gone back to answering for itself.
     */
    /**
     * TWO BASES, NOT ONE, AND USING EITHER WHERE THE OTHER BELONGS IS A MONEY DEFECT.
     *
     * `P4-F151`'s first implementation handed `CouponBasketAllocator` and the preview arm the SAME
     * figure, re-summed out of whichever line array each happened to hold. Both halves were wrong
     * and both were green, because on this lane's fixture the baseline (220.00) and the line sum
     * (220.00) coincide:
     *
     *   - the PRO-RATA DENOMINATOR must be the eligible LINE MASS, because `discountForLine()`
     *     divides a line total by it. **On the one-sale-line case above the two forms both come to
     *     110.00, so swapping them there reddens nothing -- measured, which is why that case cannot
     *     be the guard for this.** They diverge once the baseline holds anything that is in no line:
     *     at 240.00 over two 100.00 lines with one excluded the denominator is 100.00 while
     *     `baseline - excluded` is 140.00, and a flat 30.00 coupon would pay the surviving line
     *     30.00 x 100/140 = 21.43.
     *   - the PERCENTAGE BASE must be the caller's own baseline less the excluded mass, because the
     *     preview prices off `$spendBaseline` (`cart_list`'s `total_final_price`) and re-summing
     *     `product_list` instead moves the base on any basket where the two differ.
     *
     * This case drives both predicates directly, on a baseline deliberately UNEQUAL to the line sum
     * so the coincidence cannot hide a substitution, and asserts they answer different numbers.
     */
    public function test_the_pro_rata_denominator_and_the_percentage_base_are_two_different_figures(): void
    {
        $lines = [[101, 100.00], [102, 100.00]];   // line mass 200.00
        $baseline = 240.00;                        // the caller's own total: 40.00 of it is in no line

        // `sale_items` IS NOT IN `Coupon::$fillable`, so a mass-assigned 1 is silently DROPPED and
        // every assertion below would read the flag-off answer while claiming to test the flag-on
        // one. Set directly, deliberately, and asserted before it is relied on.
        $off = new Coupon(['coupon_type' => 'flat', 'discount_amount' => 30]);
        $off->sale_items = 0;

        $this->assertSame(
            240.00,
            FlashSaleExemption::eligibleBaseline($off, $lines, [], $baseline),
            'With the flag off the baseline form must answer the caller\'s figure UNCHANGED. '
            . 'Answering the line sum (200.00) is the silent re-pricing of the percentage base.'
        );
        $this->assertSame(
            200.00,
            FlashSaleExemption::eligibleSubtotal($off, $lines, []),
            'With the flag off the denominator form must answer the full LINE mass, which is not '
            . 'the baseline. If these two ever return the same number on this fixture, the fixture '
            . 'has stopped separating them and the case proves nothing.'
        );

        $on = new Coupon(['coupon_type' => 'flat', 'discount_amount' => 30]);
        $on->sale_items = 1;

        $this->assertSame(1, (int) $on->sale_items, 'PREMISE: the flag is really set on the fixture.');

        $this->assertSame(
            140.00,
            FlashSaleExemption::eligibleBaseline($on, $lines, ['101'], $baseline),
            'One 100.00 line excluded: the baseline form subtracts that line from 240.00, so the '
            . 'part of the baseline that is in no line stays on the eligible side.'
        );
        $this->assertSame(
            100.00,
            FlashSaleExemption::eligibleSubtotal($on, $lines, ['101']),
            'The denominator form answers the surviving line mass alone, which is what makes the '
            . 'surviving line receive the whole coupon.'
        );

        $this->assertSame(
            0.00,
            FlashSaleExemption::eligibleSubtotal($on, $lines, ['101', '102']),
            'Every line excluded: no eligible mass at all, which is the basket the owner ruled gets '
            . 'no discount and a sentence saying why.'
        );
    }

    public function test_the_flag_has_one_meaning_and_every_side_asks_it(): void
    {
        $naming = [];
        $asking = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $source = $this->withoutPhpComments((string) file_get_contents($file));
            $relative = str_replace(base_path() . '/', '', $file);

            if (strpos($source, 'sale_items') !== false) {
                $naming[] = $relative;
            }

            if (strpos($source, 'FlashSaleExemption') !== false) {
                $asking[] = $relative;
            }
        }

        sort($naming);
        sort($asking);

        $this->assertSame([
            'app/Http/Controllers/CouponController.php',
            'app/Support/Commerce/FlashSaleExemption.php',
        ], $naming,
            'THE COLUMN IS READ SOMEWHERE NEW. `P4-F151` was a flag with one meaning in the '
            . 'preview and none in the charge; the ruling put the meaning in one predicate. A '
            . 'third file naming `sale_items` is a second copy of it — unless it is a new merchant '
            . 'writer. Found: ' . implode(', ', $naming));

        $this->assertSame([
            'app/Http/Controllers/Api/ApiController.php',
            'app/Models/Cart.php',
            'app/Services/Commerce/CouponBasketAllocator.php',
            // `P4-F153`: `FixedProductDiscountScope::qualifyingUnits()` counts the units the coupon
            // may discount, so it has to ASK which lines are excluded. It is a consumer of the
            // predicate, not a second copy of the flag's meaning -- it names no column itself,
            // which is why the census above still reads exactly two writers.
            'app/Support/Commerce/FixedProductDiscountScope.php',
            'app/Support/Commerce/FlashSaleExemption.php',
        ], $asking,
            'A SIDE HAS STOPPED ASKING THE SHARED PREDICATE. The preview (`ApiController`), the '
            . 'charge\'s per-line function (`Cart`), the charge\'s basket allocator and the '
            . 'per-item limit\'s unit count must all go through `FlashSaleExemption`, or the flag '
            . 'has two meanings again. Found: ' . implode(', ', $asking));
    }

    public function test_the_new_refusal_is_translated_in_both_catalogues(): void
    {
        $key = 'This coupon does not apply to items on sale.';

        $en = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $ar = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertArrayHasKey($key, $en,
            'the refusal the ruling asked for is a NEW string and must be declared in English');

        $this->assertArrayHasKey($key, $ar,
            'and translated, or an Arabic-speaking shopper reads an English sentence at the moment '
            . 'the coupon is refused');

        $this->assertNotSame($en[$key], $ar[$key],
            'and the Arabic entry is not the English string copied');
    }

    /**
     * AND THE PER-LINE CHARGE FUNCTION REFUSES AN EXCLUDED LINE ON ITS OWN, which is not the same
     * claim as the three cases above and is the reason this one exists.
     *
     * MEASURED while mutation-testing the fix: blanking the guard inside
     * `Cart::getCouponTotalAmount()` reddened NOTHING, because every live path reaches it through
     * `CouponBasketAllocator`, whose own per-line check fires first. Two call sites of ONE
     * predicate is the shape the ruling asked for — the allocator needs it for `flat`'s pro-rata
     * denominator, where `getCouponTotalAmount()` is never consulted per line — but an unasserted
     * guard is a claim, so this case drives the function directly. `basketDiscountFor()` passes a
     * null product id by design, so the function is also the floor for any future direct caller.
     */
    public function test_the_per_line_charge_function_refuses_an_excluded_line_by_itself(): void
    {
        $this->coupon('flat', 'SWDIRECT', 30.0, ['sale_items' => 1]);
        $this->flashSale([$this->second->id]);

        $coupon = \App\Models\Coupon::withoutGlobalScopes()
            ->where('coupon_code', 'SWDIRECT')->firstOrFail();

        $this->assertSame(110.0,
            round((float) Cart::getCouponTotalAmount($coupon, 110.0, $this->second->id, null), 2),
            'the EXCLUDED line comes back undiscounted. `$subTotal` — not 0 — is this function\'s '
            . 'established "the coupon does not apply to this line"; 0 would mean "this line is '
            . 'free", which is the zeroed-line defect `RefusedCouponLinePriceTest` pins.');

        $this->assertSame(80.0,
            round((float) Cart::getCouponTotalAmount($coupon, 110.0, $this->ssProduct->id, null), 2),
            'and the ordinary line is discounted by the configured 30.00, so the refusal above is '
            . 'the flag and not a coupon that fails to apply at all');
    }

    private function flashSale(array $productIds): void
    {
        DB::table('flash_sales')->insert([
            'name' => 'sweep-sale-' . uniqid(),
            'sale_product' => json_encode(array_map('strval', $productIds)),
            'is_active' => 1, 'created_by' => $this->ssStore->created_by,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\FlashSale)->flushCache();
    }

    /** @return array<int, string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $entry) {
            if ($entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        return $files;
    }

    private function withoutPhpComments(string $source): string
    {
        $out = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    // =============================================================================================
    //  THE GUEST READER, DRIVEN RATHER THAN ASSUMED
    // =============================================================================================

    /**
     * THE GUEST CHARGE HONOURS THE MERCHANT'S PER-ITEM LIMIT, MEASURED ON THE GUEST READER ITSELF.
     *
     * Same basket shape as `::test_two_qualifying_units_against_a_limit_of_one_halves_the_discount`
     * and the same figure — a qualifying line of two units against a limit of one keeps half, so
     * **5.00** — but taken through `Cart::cart_list_cookie()`, which is what a shopper with no
     * account is charged through. Mutating the guest call site's fourth argument reddens this case
     * and nothing in the signed-in set, which is the whole point: the two readers are now each
     * covered by their own evidence instead of one covering for the other.
     */
    public function test_the_guest_charge_honours_the_item_limit_too(): void
    {
        $this->limitedCoupon(1);

        $data = $this->guestCharge('SWXITEM', [[$this->second, 2]]);

        $this->assertSame(5.0, round((float) ($data['total_coupon_price'] ?? -1), 2),
            'THE GUEST READER TAKES THE SAME HALF. 10.00 here is the pre-fix reading in which the '
            . 'guest path ignored `coupon_limit_x_item` exactly as the signed-in one did — and '
            . 'before this case the guest half of that defect rested on the two readers looking '
            . 'alike.');
    }

    /**
     * AND THE GUEST READER CANNOT HAVE ITS LIMIT MOVED BY AN UNRELATED LINE EITHER.
     *
     * The second defect in this family was that the divisor was the WHOLE basket's quantity, so a
     * shopper's other purchase shrank the merchant's allowance. Driven on the guest reader with one
     * qualifying unit and one unrelated unit: the figure is the whole coupon, 10.00, not 5.00.
     */
    public function test_an_unrelated_guest_line_cannot_move_the_merchants_limit(): void
    {
        $this->limitedCoupon(1);

        $data = $this->guestCharge('SWXITEM', [[$this->second, 1], [$this->ssProduct, 1]]);

        $this->assertSame(10.0, round((float) ($data['total_coupon_price'] ?? -1), 2),
            'ONE QUALIFYING UNIT IS WITHIN A LIMIT OF ONE. 5.00 here is the whole-basket divisor '
            . 'reading, in which buying something else cost the merchant half the discount they '
            . 'had authorised on a different product.');
    }
}
