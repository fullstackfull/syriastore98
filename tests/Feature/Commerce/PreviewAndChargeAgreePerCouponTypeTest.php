<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Product;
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
            "/'([^']+)'\s*=>\s*'[^']*'/",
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
     * DIVERGENCE 1 — a `flat` coupon worth more than the basket. The charge caps it at the basket;
     * the preview reports the configured figure and publishes a NEGATIVE field with it.
     *
     * MEASURED on a 5000.00 flat coupon against the 220.00 basket: the charge is **220.00** (the
     * `P4-2` cap, `min(basket, discount_amount)`), the preview's `amount` is **5000.00**, and its
     * `discount_price` is **-4780.00** while its own `final_price` in the same payload is 0.00 — so
     * the response contradicts itself as well as the charge.
     *
     * THIS IS `P4-F120`'s FIRST HALF ARRIVING ON THE PREVIEW. That finding is about
     * `orders.coupon_price` recording the headline amount; the root is the same expression, and the
     * owner's 2026-12-06 ruling on `F120` was about the ORDER columns and did not reach this
     * payload. Reported for a ruling rather than fixed: the figure a shopper is shown is a product
     * decision, the negative field goes out to the shipped Flutter app, and this lane's instruction
     * is to report divergences with their figures first.
     */
    public function test_a_flat_coupon_larger_than_the_basket_is_capped_by_the_charge_and_not_by_the_preview(): void
    {
        $this->coupon('flat', 'SWBIG', 5000.0);

        $charge = $this->charge('SWBIG');
        $preview = $this->preview('SWBIG');

        $this->assertSame(1, $preview['status'] ?? 0, 'premise: the preview accepted it');

        $this->assertSame(self::BASKET, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'the CHARGE caps the discount at the basket, which is `P4-2`\'s fix. If this is now '
            . '5000.00 a coupon pays the shopper and that is a live money defect, not a '
            . 'representation one.');

        $this->assertSame(5000.0, round((float) ($preview['data']['amount'] ?? -1), 2),
            'MEASURED, NOT WANTED: the PREVIEW reports the coupon\'s configured 5000.00 against a '
            . 'basket that can lose at most ' . self::BASKET . '. If this now reads '
            . self::BASKET . ' the divergence has been ruled on and closed — check '
            . '`discount_price` below moved with it rather than deleting this case.');

        $this->assertSame(-4780.0, round((float) ($preview['data']['discount_price'] ?? 0), 2),
            'MEASURED, NOT WANTED: and the same payload publishes a NEGATIVE `discount_price` '
            . '(basket ' . self::BASKET . ' - configured 5000.00) beside its own `final_price` of '
            . '0.00. A negative money field reaches the shipped Flutter app, which is why this is '
            . 'pinned separately from the figure above.');

        $this->assertSame(0.0, round((float) ($preview['data']['final_price'] ?? -1), 2),
            'and the self-contradiction is the point: the payload says the shopper pays nothing '
            . 'and that the discount is -4780.00');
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
     * Reported rather than fixed: which of the two a client should read is a contract question
     * about a payload the shipped app decodes.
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
    }

    /**
     * DIVERGENCE 3 — `coupons.sale_items`, the merchant's *"do not stack this coupon on flash-sale
     * products"* switch, is honoured by the PREVIEW ALONE. The charge path never reads the column.
     *
     * CENSUS, not a reading of one handler: `sale_items` appears in `app/` only in
     * `Api\ApiController::apply_coupon()` (five arms) and in `CouponController`'s two writers.
     * `Cart` — which is the whole of the charge arithmetic for every order writer — never mentions
     * it. `DiscountStackPolicy` calls the flag *"the approved business flag"* for exactly this
     * purpose.
     *
     * MEASURED on this basket with both lines in an active flash sale and `sale_items = 1`:
     *
     *     flat 30.00                 preview REFUSED "This coupon has expired."   charge 30.00
     *     fixed product disc. 10.00  preview REFUSED (same message)               charge 10.00
     *
     * and with ONLY the named line on sale the fixed type's preview refuses with
     * *" Sorry, this coupon is not applicable to selected products."* against a charge of 10.00.
     *
     * THE DIRECTION IS THE OPPOSITE OF THE OTHER THREE AND THAT IS WHY IT MATTERS SEPARATELY: here
     * the shopper is told the coupon is dead and is then charged as though it applied, so the
     * MERCHANT pays a discount their own coupon excluded. The other three overstated what the
     * shopper would get; this one understates it and costs the merchant.
     *
     * Reported, not fixed: making the charge honour `sale_items` changes what every such coupon
     * takes off a live basket, which is the re-pricing class the owner has ruled on twice today and
     * this lane's instruction is to bring the figures first.
     */
    public function test_the_flash_sale_exemption_is_honoured_by_the_preview_alone(): void
    {
        $this->coupon('flat', 'SWSALE', 30.0, ['sale_items' => 1]);

        DB::table('flash_sales')->insert([
            'name' => 'sweep-sale-' . uniqid(),
            'sale_product' => json_encode([(string) $this->ssProduct->id, (string) $this->second->id]),
            'is_active' => 1, 'created_by' => $this->ssStore->created_by,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\FlashSale)->flushCache();

        $charge = $this->charge('SWSALE');
        $preview = $this->preview('SWSALE');

        $this->assertSame(0, $preview['status'] ?? 1,
            'MEASURED, NOT WANTED: the PREVIEW refuses the coupon outright because every line is '
            . 'on flash sale and `sale_items` is on. If this now accepts, either the exemption has '
            . 'been withdrawn or the refusal has moved — check the charge figure below with it.');

        $this->assertSame('This coupon has expired.', trim((string) ($preview['data']['message'] ?? '')),
            'and the refusal reaches the shopper as "This coupon has expired.", which is not what '
            . 'happened — the coupon is live and the basket is on sale. The wording is reported '
            . 'with the figures because it is what the shopper actually reads.');

        $this->assertSame(30.0, round((float) ($charge['total_coupon_price'] ?? -1), 2),
            'AND THE CHARGE GIVES THE FULL 30.00 ANYWAY, because `Cart` never reads '
            . '`coupons.sale_items`. So the merchant pays a discount their coupon excluded while '
            . 'the shopper was told the coupon was dead. If this now reads 0.00 the charge has '
            . 'started honouring the flag — which is the fix this case is reported FOR, and this '
            . 'file should then assert agreement instead.');
    }

    /**
     * AND THE CENSUS BEHIND DIVERGENCE 3, so the claim *"the charge never reads the flag"* is
     * asserted rather than asserted-once-and-trusted. Enumerated over the whole of `app/`, with
     * comments stripped, because this file's own prose names the column while explaining it.
     */
    public function test_premise_only_the_preview_reads_the_flash_sale_flag(): void
    {
        $readers = [];

        foreach ($this->phpFilesUnder(base_path('app')) as $file) {
            $source = $this->withoutPhpComments((string) file_get_contents($file));

            if (strpos($source, 'sale_items') !== false) {
                $readers[] = str_replace(base_path() . '/', '', $file);
            }
        }

        sort($readers);

        $this->assertSame([
            'app/Http/Controllers/Api/ApiController.php',
            'app/Http/Controllers/CouponController.php',
        ], $readers,
            'THE SET OF FILES THAT MENTION `sale_items` HAS CHANGED. Divergence 3 rests on there '
            . 'being exactly two — the preview endpoint and the merchant form\'s writers — and no '
            . 'charge-path file. A new entry may be the fix (if it is `Cart` or an order writer) or '
            . 'a second copy of the flag\'s meaning. Found: ' . implode(', ', $readers));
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
}
