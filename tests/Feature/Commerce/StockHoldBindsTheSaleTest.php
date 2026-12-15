<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PaymentController;
use App\Models\Product;
use App\Services\PaymentService;
use App\Services\ProductStockService;
use App\Services\StockHolds;
use App\Support\Commerce\SaleAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `INV-002` — A RESERVATION STOPS A SALE, AT THE ONE PLACE WHERE REFUSING IS FREE.
 * =================================================================================================
 *
 * «مصدر موحد للكميات الفعلية والمحجوزة والمتاحة.» / *a single source for actual, reserved and
 * available quantities*, §04-B.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THIS SUITE EXISTS AND WHAT IT WOULD HAVE CAUGHT
 * -------------------------------------------------------------------------------------------------
 *
 * The ledger shipped on 2026-12-06 recording reservations and preventing nothing, because making a
 * hold refuse a sale is a change to stock business rules that `CLAUDE.md` §2 reserves to the owner.
 * **The coordinator ruled the same day that a hold binds**: *"a ledger that records reservations and
 * never prevents a second sale of the same unit is a reporting feature wearing a reservation's
 * name."* This suite is the behavioural half of that ruling, and three of its cases exist because
 * the first draft of the binding was wrong in a way no figure would have shown:
 *
 *   1. **THE REFUSAL HAD NO EFFECT WHERE IT WAS FIRST PUT.** `ProductStockService`'s conditional
 *      `UPDATE` is not where a checkout is refused: every one of the `decrementStockOrFail()` call
 *      sites in `app/` passes `$rejectOnShortfall = false`, so a refusal there is converted into a
 *      FORCED decrement and a `Log::critical`. A hold that bound only the service would have been
 *      overridden on every real checkout. It binds in `PaymentController::assertStockAvailable()`,
 *      the pre-flight, where a refusal costs a message and nothing else —
 *      {@see test_a_cart_whose_units_are_all_promised_is_refused_before_anything_moves}.
 *   2. **THE NEW REFUSAL REASON TOOK THE *CARRY ON* EXIT.** Both decrement helpers discriminated on
 *      `$result['reason'] !== ProductStockService::INSUFFICIENT` and treated anything else as
 *      *nothing to decrement*, so a hold-bound refusal would have placed the order with the units
 *      never taken off the shelf — worse than overselling, because the shop then ships goods it
 *      still counts as in stock. {@see test_a_held_refusal_is_not_read_as_nothing_to_decrement}
 *      drives that branch directly.
 *   3. **THE SHOPPER WOULD HAVE BEEN TOLD THE WRONG FACT.** Three separate sites hard-coded
 *      *"Insufficient stock"*, so a unit promised to somebody else read as an empty shelf. The
 *      coordinator's condition is explicit — *"a unit held for someone else is not 'out of
 *      stock'"* — and {@see test_the_refusal_sentence_separates_a_promise_from_an_empty_shelf}
 *      asserts both directions rather than only the new one.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS PROVEN HERE, AND WHAT IS DELIBERATELY SOMEWHERE ELSE
 * -------------------------------------------------------------------------------------------------
 *
 * PROVEN: that the pre-flight refuses a promised cart and allows an unpromised one; that the policy
 * is honoured in both directions; that the sentence follows the reason; that the refusal gives back
 * everything the line before it took; and that a store with no holds is refused nothing at all.
 *
 * NOT HERE, AND NOT FOR LACK OF TRYING: **the concurrency case**. `lockForUpdate()` compiles to
 * nothing on SQLite and each `:memory:` connection is a separate database, so two racing sales
 * cannot be driven in this suite at all — a green assertion here would be evidence of nothing.
 * `tests/Support/Security/bin/verify-inv002-stock-holds-on-mysql.php` drives it on a real MariaDB,
 * and keeps the HALF-LOCKED shape as a permanent control because that shape measured WORSE than no
 * guard at all on this project's own server.
 */
class StockHoldBindsTheSaleTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const STORE = 71;

    private const OTHER_STORE = 72;

    /** See `StockHoldLedgerTest::product()` for why this is a raw insert. */
    private function product(int $stock, string $backorder = 'not_allow'): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'P-' . uniqid(),
            'slug' => 'p-' . uniqid(),
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => $stock,
            'stock_order_status' => $backorder,
            'store_id' => self::STORE,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function hold(int $productId, int $quantity, array $overrides = []): string
    {
        return StockHolds::place(array_merge([
            'store_id' => self::STORE,
            'product_id' => $productId,
            'quantity' => $quantity,
            'holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'holder_id' => 'order-' . $productId,
            'expires_at' => now()->addDays(5)->format('Y-m-d'),
        ], $overrides));
    }

    /** The store row the pre-flight is given: an object carrying an id, which is all it reads. */
    private function store(int $id = self::STORE): object
    {
        return (object) ['id' => $id];
    }

    private function line(int $productId, int $qty, int $variantId = 0): object
    {
        return (object) ['product_id' => $productId, 'variant_id' => $variantId, 'qty' => $qty];
    }

    /**
     * A VARIANT WHOSE OWN ROW HOLDS THE STOCK.
     *
     * `manage_stock` among the `variation_option` values is the platform's own test for which row a
     * variant line is decremented against — `App\Models\Cart`, `Api\ApiController` and the
     * destructive loop all use it — so the pre-flight must read the same column, and the HOLD must
     * be keyed on the same row. See
     * {@see test_a_variant_line_is_judged_against_the_promise_on_the_row_that_holds_its_stock}.
     */
    private function variant(int $productId, int $stock, string $options = 'manage_stock,color'): int
    {
        return DB::table('product_variants')->insertGetId([
            'product_id' => $productId,
            'variant' => 'v-' . uniqid(),
            'sku' => 's-' . uniqid(),
            'price' => 10,
            'stock' => $stock,
            'stock_order_status' => 'not_allow',
            'variation_option' => $options,
            'store_id' => self::STORE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function preflight(array $lines, ?int $storeId = self::STORE): ?array
    {
        $method = new \ReflectionMethod(PaymentController::class, 'assertCartAvailable');

        return $method->invokeArgs(
            new PaymentController(app(PaymentService::class)),
            [$lines, $this->store($storeId ?? self::STORE), ['stock_management' => 'on']]
        );
    }

    // ───────────────────────────────────────────────────────── THE PRE-FLIGHT IS WHERE IT BINDS

    public function test_a_cart_whose_units_are_all_promised_is_refused_before_anything_moves(): void
    {
        $product = $this->product(3);
        $this->assertSame('', $this->hold($product, 3));

        /* THE BASELINE IS TAKEN AFTER THE FIXTURE, not asserted as zero: placing the hold is a
           write, and a case that asserted an empty movements table would be measuring the
           fixture rather than the pre-flight. */
        $movements = DB::table('stock_movements')->count();

        $refusal = $this->preflight([$this->line($product, 1)]);

        $this->assertNotNull(
            $refusal,
            'the checkout pre-flight allowed a line whose every unit is promised to an order. The '
            . 'service\'s own predicate cannot save this: every decrementStockOrFail() call site '
            . 'passes $rejectOnShortfall = false, so a refusal there is forced through'
        );
        $this->assertSame($product, $refusal['product_id'], 'the refusal does not name the line');

        /* NOTHING MOVED. This is the property that makes refusing here safe, and it is asserted
           rather than argued: the coordinator's instruction says to name what has already happened
           at the point of refusal instead of writing "nothing is written yet". */
        $this->assertSame(
            3,
            (int) Product::withoutGlobalScopes()->find($product)->product_stock,
            'the pre-flight moved stock, so a refused checkout now costs the merchant inventory'
        );
        $this->assertSame(
            3,
            StockHolds::heldFor(self::STORE, $product),
            'the pre-flight touched the hold. A refused sale must leave the promise standing'
        );
        $this->assertSame(
            $movements,
            DB::table('stock_movements')->count(),
            'a read-only pre-flight recorded a movement'
        );
    }

    public function test_a_cart_with_free_units_beside_promised_ones_still_sells_them(): void
    {
        $product = $this->product(10);
        $this->assertSame('', $this->hold($product, 4));

        $this->assertNull(
            $this->preflight([$this->line($product, 6)]),
            'six free units were refused because four others are promised, so a reservation now '
            . 'blocks the stock it does not cover'
        );
        $this->assertNotNull(
            $this->preflight([$this->line($product, 7)]),
            'seven units were allowed where only six are free, so the subtraction is not happening'
        );
    }

    public function test_a_store_with_no_holds_is_refused_exactly_what_it_was_before(): void
    {
        $product = $this->product(3);

        $this->assertNull(
            $this->preflight([$this->line($product, 3)]),
            'a store with no holds at all was refused its own stock, so the absence of the feature '
            . 'is no longer the previous behaviour -- the coordinator\'s stop-condition'
        );
        $this->assertNotNull(
            $this->preflight([$this->line($product, 4)]),
            'the pre-existing shortfall refusal stopped working'
        );
    }

    public function test_the_policy_is_honoured_in_both_directions(): void
    {
        $product = $this->product(3);
        $this->assertSame('', $this->hold($product, 3));

        $this->assertNotNull($this->preflight([$this->line($product, 1)]), 'the default does not bind');

        $this->assertSame('', StockHolds::rememberBindingPolicy(self::STORE, StockHolds::BINDS_NOTHING, 1));

        $this->assertNull(
            $this->preflight([$this->line($product, 3)]),
            'a store that switched binding off was still refused, so the high-turnover shop cannot '
            . 'opt out and the policy is decoration'
        );
        $this->assertSame(
            3,
            StockHolds::heldFor(self::STORE, $product),
            'switching binding off released the promises. The policy decides what REFUSES a sale, '
            . 'not what is promised'
        );

        $this->assertSame('', StockHolds::rememberBindingPolicy(self::STORE, StockHolds::BINDS_COMMITMENTS, 1));
        $this->assertNotNull($this->preflight([$this->line($product, 1)]), 'the policy cannot be switched back on');
    }

    public function test_a_backorder_product_is_not_made_stricter_by_a_promise(): void
    {
        $product = $this->product(3, 'allow');
        $this->assertSame('', $this->hold($product, 3));

        $this->assertNull(
            $this->preflight([$this->line($product, 9)]),
            'a hold refused a product whose merchant explicitly permitted ordering beyond stock. '
            . 'That is a SECOND oversell vocabulary for one column, which ARCH-002 forbids and '
            . 'J74 settled -- and `StockHolds::place()` lets the same row be held past zero for '
            . 'exactly the same reason'
        );
    }

    public function test_another_stores_promise_cannot_refuse_this_stores_sale(): void
    {
        $product = $this->product(3);
        $this->assertSame('', $this->hold($product, 3));

        /* THE SAME PRODUCT, ASKED FOR BY A DIFFERENT STORE. `product_stock_holds` has no Eloquent
           model and no global scope, so the explicit store_id is the whole control -- and a store
           that could read another's holds could also be refused by them, which is a denial of
           service dressed as a reservation. */
        $this->assertNull(
            $this->preflight([$this->line($product, 3)], self::OTHER_STORE),
            'one store\'s promise refused another store\'s checkout'
        );
    }

    /**
     * THE HOLD IS READ AGAINST THE ROW THE LOOP WILL DECREMENT, AND THIS CASE EXISTS BECAUSE THE
     * MUTATION ROSTER FOUND THE GAP RATHER THAN A REVIEWER.
     *
     * `tests/Support/bin/mutate-inv002-stock-holds.py` broke the line key — collapsing a variant
     * line onto the PRODUCT's hold — and every case in this file stayed green, because every other
     * one drives a plain product line. A guard keyed on the wrong row is wrong in both directions
     * at once: it refuses a variant whose own units are free because the parent is promised, and it
     * sells a variant whose own units are promised because the parent is not.
     *
     * Both directions are therefore asserted here, and the second needs the first to be meaningful.
     */
    public function test_a_variant_line_is_judged_against_the_promise_on_the_row_that_holds_its_stock(): void
    {
        $product = $this->product(50);
        $variant = $this->variant($product, 2);

        /* THE PROMISE IS ON THE VARIANT'S OWN LINE. */
        $this->assertSame('', $this->hold($product, 2, [
            'variant_id' => $variant,
            'holder_id' => 'order-variant',
        ]));

        $this->assertNotNull(
            $this->preflight([$this->line($product, 1, $variant)]),
            'a variant whose own two units are promised was sold anyway. The hold is being read '
            . 'against the parent product -- which has 50 -- rather than against the row the '
            . 'destructive loop will decrement'
        );

        /* AND THE OTHER DIRECTION: a promise on the PARENT's line must not refuse a variant line,
           because the loop will not decrement the parent's column for a `manage_stock` variant. */
        $other = $this->product(4);
        $otherVariant = $this->variant($other, 4);

        $this->assertSame('', $this->hold($other, 4, ['holder_id' => 'order-parent-line']));

        $this->assertNull(
            $this->preflight([$this->line($other, 4, $otherVariant)]),
            'a promise recorded against the PRODUCT refused a variant line whose own stock is free. '
            . 'The two line keys are different rows and the guard must follow the same one the '
            . 'loop decrements, or it disagrees with the gate it guards'
        );
    }

    /**
     * THE VARIANT LIMB OF THE SALE GATE REFUSES TOO, AND ITS STORE COMES FROM THE PARENT.
     *
     * SECOND GAP FOUND BY THE MUTATION ROSTER RATHER THAN BY A REVIEWER. Breaking the binding in
     * `ProductStockService::decrementVariantStock()` left every case green: the pre-flight cases
     * above go through `assertStockAvailable()`, and the one test that mentioned a variant hold
     * measured the FIGURE (`bindingHeldFor`) rather than the GATE. A limb of a money path that no
     * test drives is a limb that can be deleted by a later refactor without a red run.
     *
     * AND IT IS THE LIMB WHERE THE TENANT IS SUBTLE, which is the second reason to drive it here:
     * `product_variants.store_id` is nullable, so this limb takes the store from
     * `StockHolds::storeForProduct($variant->product_id)` -- the PARENT -- exactly as the holds
     * path does. A variant written with no store of its own must still be refused over its own
     * promise, and that is the row this case uses.
     */
    public function test_the_variant_limb_of_the_sale_gate_refuses_a_promised_unit(): void
    {
        $product = $this->product(50);

        /* NO STORE OF ITS OWN -- the legacy and importer shape, and the one where a column
           predicate would have made the hold invisible to the gate. */
        $variantId = DB::table('product_variants')->insertGetId([
            'product_id' => $product,
            'variant' => 'v-' . uniqid(),
            'sku' => 's-' . uniqid(),
            'price' => 10,
            'stock' => 2,
            'stock_order_status' => 'not_allow',
            'variation_option' => 'manage_stock,color',
            'store_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull(
            DB::table('product_variants')->where('id', $variantId)->value('store_id'),
            'premise: this case is about a variant with NO store of its own'
        );

        $this->assertSame('', $this->hold($product, 2, [
            'variant_id' => $variantId,
            'holder_id' => 'order-for-the-variant',
        ]));

        $variant = \App\Models\ProductVariant::withoutGlobalScopes()->find($variantId);
        $service = app(\App\Services\ProductStockService::class);

        $refused = $service->decrementVariantStock($variant, 1, false, false, [
            'store_id' => self::STORE,
            'reason' => \App\Services\StockMovement::REASON_ORDER_PLACE,
        ]);

        $this->assertFalse(
            $refused['applied'],
            'the variant limb sold a unit promised to an order. Its store comes from the PARENT '
            . 'product, so a NULL `product_variants.store_id` must not make the promise invisible'
        );
        $this->assertSame(
            ProductStockService::HELD_FOR_OTHERS,
            $refused['reason'],
            'the variant limb refused for the wrong stated reason, so the shopper is told the '
            . 'shelf is empty for a unit that is on it'
        );
        $this->assertSame(
            2,
            (int) DB::table('product_variants')->where('id', $variantId)->value('stock'),
            'the refused variant decrement moved stock anyway'
        );

        /* THE POSITIVE HALF: release the promise and the same call goes through, so the refusal
           above is the binding and not some unrelated failure of this limb. */
        $this->assertSame(1, StockHolds::releaseConsumed([
            'hold_holder_type' => StockHolds::HOLDER_ORDER_FULFILMENT,
            'hold_holder_id' => 'order-for-the-variant',
            'store_id' => self::STORE,
        ], $product, $variantId));

        $applied = $service->decrementVariantStock(
            \App\Models\ProductVariant::withoutGlobalScopes()->find($variantId),
            1,
            false,
            false,
            ['store_id' => self::STORE, 'reason' => \App\Services\StockMovement::REASON_ORDER_PLACE]
        );

        $this->assertTrue(
            $applied['applied'],
            'with the promise released the variant will not sell at all, so the case above proved '
            . 'nothing about the binding'
        );
    }

    /** A variant line with no manage_stock is judged on the parent, and so is its promise. */
    public function test_a_variant_without_its_own_stock_is_judged_on_the_parents_promise(): void
    {
        $product = $this->product(3);
        $variant = $this->variant($product, 500, 'color,size');

        $this->assertSame('', $this->hold($product, 3, ['holder_id' => 'order-parent']));

        $this->assertNotNull(
            $this->preflight([$this->line($product, 1, $variant)]),
            'without `manage_stock` the parent product is the stock of record and its promise must '
            . 'refuse, whatever the variant row happens to say'
        );
    }

    // ───────────────────────────────────────────────────────────── THE SENTENCE FOLLOWS THE FACT

    public function test_the_refusal_sentence_separates_a_promise_from_an_empty_shelf(): void
    {
        $promised = $this->product(3);
        $this->assertSame('', $this->hold($promised, 3));

        $held = $this->preflight([$this->line($promised, 1)]);

        $this->assertSame(
            SaleAvailability::HELD_FOR_OTHERS,
            $held['availability'] ?? null,
            'the refusal does not say which fact it is, so no caller can tell a promise from an '
            . 'empty shelf'
        );
        $this->assertSame(
            SaleAvailability::note(SaleAvailability::HELD_FOR_OTHERS),
            $held['message'],
            'the held refusal does not use the one wording `SaleAvailability` owns, so the basket, '
            . 'the product page and this refusal can drift into three sentences'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'out of stock',
            $held['message'],
            'a unit held for someone else is being called out of stock, which is the exact '
            . 'conflation the ruling of 2026-12-06 forbids'
        );

        /* AND THE OTHER DIRECTION, which is the half that makes this a ratchet rather than a
           feature test: an empty shelf must still say what it always said. */
        $empty = $this->product(0);
        $shortfall = $this->preflight([$this->line($empty, 1)]);

        $this->assertSame(
            __('Insufficient stock. Please review your cart and try again.'),
            $shortfall['message'],
            'the pre-existing shortfall wording changed, which every client reading this message '
            . 'would see as a new string'
        );
        $this->assertArrayNotHasKey('availability', $shortfall, 'an empty shelf claims to be a promise');
    }

    // ────────────────────────────── THE REFUSAL IS NOT READ AS "THERE WAS NOTHING TO DECREMENT"

    /**
     * THE BRANCH THE FIRST DRAFT GOT WRONG, DRIVEN DIRECTLY.
     *
     * `PaymentService::decrementStockOrFail()` read `$result['reason'] !== INSUFFICIENT` as
     * *nothing to decrement, carry on*. With a second refusal reason that is a free order: the
     * gate declines, the writer carries on, and `new Order()` is reached with the units still on
     * the shelf. `ProductStockService::refusedTheSale()` enumerates the three reasons that mean
     * *do not abandon anything* and treats everything else as a refusal, so the NEXT reason cannot
     * acquire the wrong exit by being forgotten.
     */
    public function test_a_held_refusal_is_not_read_as_nothing_to_decrement(): void
    {
        $first = $this->product(5);
        $second = $this->product(3);
        $this->assertSame('', $this->hold($second, 3));

        $service = app(PaymentService::class);
        $method = new \ReflectionMethod(PaymentService::class, 'decrementStockOrFail');

        $applied = [];
        $rowOne = Product::withoutGlobalScopes()->find($first);

        $this->assertNull(
            $method->invokeArgs($service, [&$applied, 'product', $rowOne, 2, true]),
            'the first line was refused, so this case cannot measure what it exists for'
        );
        $this->assertSame(3, (int) Product::withoutGlobalScopes()->find($first)->product_stock);

        $rowTwo = Product::withoutGlobalScopes()->find($second);
        $outcome = $method->invokeArgs($service, [&$applied, 'product', $rowTwo, 1, true]);

        $this->assertNotNull(
            $outcome,
            'a hold-bound refusal was read as "nothing to decrement" and the writer was told to '
            . 'carry on, so the order would be placed with the units never taken off the shelf'
        );
        $this->assertSame(
            SaleAvailability::HELD_FOR_OTHERS,
            $outcome['availability'] ?? null,
            'the abandoning exit reports an empty shelf for a promised unit'
        );

        /* AND THE LINE BEFORE IT WAS GIVEN BACK. This is the compensation the coupon-cap defect
           was missing: a refusal inside a sequence that has already moved things is only safe if
           it returns them. */
        $this->assertSame(
            5,
            (int) Product::withoutGlobalScopes()->find($first)->product_stock,
            'the refusal did not give back the line that had already been decremented, so a '
            . 'refused checkout costs the merchant inventory on paper'
        );
        $this->assertSame(
            3,
            (int) Product::withoutGlobalScopes()->find($second)->product_stock,
            'the refused line moved anyway'
        );
    }

    /**
     * THE SAFE SET IS ENUMERATED, so a reason added later is a refusal by default.
     *
     * `CLAUDE.md` §3: a list of dangerous spellings is always short by the one nobody thought of.
     * This is that rule applied to a reason code, and it is asserted in both directions.
     */
    public function test_every_reason_is_classified_and_an_unknown_one_defaults_to_refusal(): void
    {
        foreach ([ProductStockService::APPLIED, ProductStockService::OVERSOLD, ProductStockService::SKIPPED] as $carryOn) {
            $this->assertFalse(
                ProductStockService::refusedTheSale($carryOn),
                $carryOn . ' is being treated as a refusal, so a successful decrement would '
                . 'abandon the order'
            );
        }

        foreach ([
            ProductStockService::INSUFFICIENT,
            ProductStockService::HELD_FOR_OTHERS,
            'a_reason_nobody_has_written_yet',
            '',
            null,
        ] as $refusal) {
            $this->assertTrue(
                ProductStockService::refusedTheSale($refusal),
                'a reason outside the safe set is being treated as "carry on", which is the exit '
                . 'that places an order with the stock never taken'
            );
        }
    }

    /** Both decrement helpers must ask, because a fix in one copy only is half a fix. */
    public function test_neither_decrement_helper_still_discriminates_on_one_reason(): void
    {
        foreach ([
            'app/Services/PaymentService.php',
            'app/Http/Controllers/Concerns/AppliesCartStockChanges.php',
        ] as $file) {
            $source = $this->sourceWithoutComments($file);

            $this->assertStringNotContainsString(
                "!== ProductStockService::INSUFFICIENT",
                $source,
                $file . ' still decides whether to abandon the order by comparing against ONE '
                . 'reason, so the next refusal reason added will take the "carry on" exit'
            );
            $this->assertStringContainsString(
                'refusedTheSale(',
                $source,
                $file . ' no longer asks the service which reasons are refusals'
            );
        }
    }
}
