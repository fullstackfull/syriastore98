<?php

namespace Tests\Unit\Catalogue;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCustomisation;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductCustomisations;
use App\Support\Catalogue\CustomisationCheckoutHandover;
use App\Support\Catalogue\CustomisationFieldType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `PRD-004` — HANDING THE BASKET'S ANSWERS TO THE COMMITTED ORDER, AND REFUSING TO HAND OVER
 * ANOTHER STORE'S.
 * =================================================================================================
 *
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * `ProductCustomisations::attachCartToOrder()` shipped with `PRD-003` and had **no caller in
 * `app/`** — measured before this slice. So a shopper's engraving was written against a basket line
 * that the next statement deleted, and the merchant was never told what to make.
 * {@see CustomisationCheckoutHandover} is the caller, at the three `clearCartLines()` sites.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THESE CASES AVOID PASSING FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **EVERY ROW ASSERTION IS RAW.** `Cart` IS in `config/tenancy.php`'s `scoped_models`, so a
 *    `Cart::where(...)` from a test body answers against whichever tenant happens to be resolved
 *    rather than against the table — `CLAUDE.md` records a cart test that reported a store-B row
 *    deleted while the raw table still held it. Every check below reads
 *    `DB::table('product_customisation_values')`.
 *
 * 2. **EVERY REFUSAL CASE HAS A POSITIVE CONTROL IN THE SAME METHOD.** A handover that moved
 *    nothing at all would satisfy "it did not move store B's answer", "it did not move an answer
 *    to a foreign order" and "it did not move an answer for an unresolvable tuple" all at once.
 *    So each of those drives store A's own answer through the same call and asserts it DID move.
 *
 * 3. **NEITHER STORE IS STORE 1 AND NEITHER STORE'S ID IS ITS OWNER'S.** Two throwaway tenants are
 *    created first, so "the store under test", "store 1" and "its owner's id" are three different
 *    numbers and a wrong-store mutant cannot survive by coincidence.
 *
 * 4. **THE TWO PREDICATES ARE COMPARED AS SOURCE, NOT TRUSTED AS PROSE.** The whole correctness
 *    argument is that {@see CustomisationCheckoutHandover::cartIdsFor()} resolves exactly the rows
 *    `clearCartLines()` is about to delete. A divergence is the defect — wider re-points an answer
 *    off a line that is not part of this order, narrower leaves one on a row about to vanish — and
 *    nothing in the type system says so, so
 *    {@see test_the_handover_resolves_the_rows_the_delete_will_delete()} asserts the limbs are
 *    present in both, with comments stripped: `CLAUDE.md` records eight censuses satisfied or
 *    broken by prose about the thing they measure, and these files' docblocks discuss the
 *    predicate at length.
 */
class CustomisationCheckoutHandoverTest extends TestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private Store $storeA;

    private Store $storeB;

    private Product $mugA;

    private Product $mugB;

    private string $guestCookie;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Decoys first — see trap 3. The THIRD one is a store with no merchant of its own, which
         * is the part that matters: two whole tenants advance the store id and the user id
         * together, so the store under test came out with store id == owner id (measured: both
         * 3). An extra store under an existing merchant moves one sequence and not the other.
         */
        [$decoy] = $this->makeTenant('hv-decoy-a');
        $this->makeTenant('hv-decoy-b');

        Store::forceCreate([
            'name' => 'Store hv-decoy-c',
            'email' => 'store-hv-decoy-c@example.test',
            'slug' => 'hv-decoy-c',
            'theme_id' => 'stylique',
            'created_by' => $decoy->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        [, $this->storeA] = $this->makeTenant('hv-store-a');
        [, $this->storeB] = $this->makeTenant('hv-store-b');

        $this->assertNotSame(1, (int) $this->storeA->id, 'premise: the store under test is store 1');
        $this->assertNotSame((int) $this->storeA->created_by, (int) $this->storeA->id,
            'premise: the store id equals its owner\'s user id, so two wrong answers are one number');

        $this->mugA = $this->product($this->storeA, 'Blue mug');
        $this->mugB = $this->product($this->storeB, 'Red mug');

        $this->guestCookie = 'handover' . bin2hex(random_bytes(10));

        ProductCustomisations::forget();

        $this->assertTrue(ProductCustomisations::available(),
            'premise: the customisation tables are absent, so every case below would measure the '
            . 'production-shaped arm rather than the feature');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug): array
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
            'default_language' => 'en',
        ]);

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'hv-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Kitchen', 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 40.00,
            'product_stock' => 5,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function field(Store $store, Product $product, string $label = 'Engraving'): ProductCustomisation
    {
        return ProductCustomisation::forceCreate([
            'store_id' => $store->id,
            'product_id' => $product->id,
            'type' => CustomisationFieldType::TEXT,
            'label' => $label,
            'required' => 0,
            'position' => 1,
            'status' => 1,
            'max_length' => 40,
        ]);
    }

    /**
     * A guest basket line with one answer on it, planted through the service that owns the rule.
     *
     * @return array{0: int, 1: array{customer_id: null, cookie_session_id: string, product_id: int, variant_id: int, store_id: int}}
     */
    private function answeredLine(Store $store, Product $product, string $answer): array
    {
        $field = $this->field($store, $product);

        $cartId = DB::table('carts')->insertGetId([
            'customer_id' => 0,
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => 1,
            'price' => 40.00,
            'store_id' => $store->id,
            'cookie_session_id' => $this->guestCookie,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $outcome = ProductCustomisations::record(
            $store->id,
            $product->id,
            $cartId,
            [$field->id => $answer]
        );

        $this->assertSame(1, $outcome['stored'], 'premise: the answer was not recorded at all ('
            . json_encode($outcome['errors']) . '), so nothing below has anything to hand over');

        return [$cartId, [
            'customer_id' => null,
            'cookie_session_id' => $this->guestCookie,
            'product_id' => (int) $product->id,
            'variant_id' => 0,
            'store_id' => (int) $store->id,
        ]];
    }

    private function order(Store $store): Order
    {
        return Order::forceCreate([
            'product_order_id' => 'HV' . bin2hex(random_bytes(4)),
            'store_id' => $store->id,
            'customer_id' => 0,
            'final_price' => 40.00,
            'payment_type' => 'cod',
            'is_guest' => 1,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // oracles — raw, see trap 1
    // ---------------------------------------------------------------------------------------------

    /** @return array<int, array{cart_id: ?int, order_id: ?int, store_id: int, value: ?string}> */
    private function rows(): array
    {
        return DB::table('product_customisation_values')
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => [
                'cart_id' => $row->cart_id === null ? null : (int) $row->cart_id,
                'order_id' => $row->order_id === null ? null : (int) $row->order_id,
                'store_id' => (int) $row->store_id,
                'value' => $row->value,
            ])
            ->all();
    }

    /** @return list<string> the answers this order now carries, by value */
    private function answersOn(Order $order): array
    {
        return DB::table('product_customisation_values')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->pluck('value')
            ->all();
    }

    // =============================================================================================
    // the handover itself
    // =============================================================================================

    #[Test]
    public function test_the_answer_moves_from_the_basket_line_to_the_order(): void
    {
        [$cartId, $tuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');
        $order = $this->order($this->storeA);

        $this->assertSame([[
            'cart_id' => $cartId, 'order_id' => null,
            'store_id' => (int) $this->storeA->id, 'value' => 'For Dad',
        ]], $this->rows(), 'premise: the answer is not on the basket line this case is about');

        $moved = CustomisationCheckoutHandover::fromCartLines([$tuple], $order);

        $this->assertSame(1, $moved);
        $this->assertSame([[
            'cart_id' => null, 'order_id' => (int) $order->id,
            'store_id' => (int) $this->storeA->id, 'value' => 'For Dad',
        ]], $this->rows(), 'the answer did not move, so the merchant is not told what to make. '
            . 'The basket row is deleted one statement later and the row has no foreign key, so it '
            . 'would orphan silently.');
    }

    #[Test]
    public function test_two_differently_engraved_lines_both_move_and_keep_their_own_answer(): void
    {
        [$firstCart, $firstTuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');

        // A second line of the SAME product, engraved differently — the shape `lineCarries()`
        // creates and the reason this feature cannot merge them.
        $secondField = $this->field($this->storeA, $this->mugA, 'Second engraving');
        $secondCart = DB::table('carts')->insertGetId([
            'customer_id' => 0, 'product_id' => $this->mugA->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 40.00, 'store_id' => $this->storeA->id,
            'cookie_session_id' => $this->guestCookie,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $secondCart,
            [$secondField->id => 'For Mum']);

        $order = $this->order($this->storeA);

        $moved = CustomisationCheckoutHandover::fromCartLines([$firstTuple], $order);

        $this->assertSame(2, $moved, 'one identity tuple names BOTH lines of the same product in '
            . 'the same basket — which is exactly what `clearCartLines()` deletes with it — so '
            . 'both answers have to move or one is orphaned.');

        $this->assertSame(['For Dad', 'For Mum'], $this->answersOn($order));
        $this->assertNotSame($firstCart, $secondCart);
    }

    #[Test]
    public function test_the_handover_is_idempotent(): void
    {
        [, $tuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');
        $order = $this->order($this->storeA);

        $this->assertSame(1, CustomisationCheckoutHandover::fromCartLines([$tuple], $order));
        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([$tuple], $order),
            'a second pass moved something again. `clearCartLines()` is advisory and a retry is '
            . 'ordinary; a row whose `cart_id` is already null must not be re-stamped.');
        $this->assertSame(['For Dad'], $this->answersOn($order));
    }

    // =============================================================================================
    // the refusals — each with its own positive control, see trap 2
    // =============================================================================================

    #[Test]
    public function test_another_stores_answer_is_not_swept_onto_this_order(): void
    {
        [$mineCart, $mineTuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');
        [$theirsCart, $theirsTuple] = $this->answeredLine($this->storeB, $this->mugB, 'Store B engraving');

        $order = $this->order($this->storeA);

        // The attacker's shape: store A's order, with store B's line in the tuple list and store
        // B's own store id on it. `attachCartToOrder()` refuses the group whose store does not own
        // the order.
        $moved = CustomisationCheckoutHandover::fromCartLines([$mineTuple, $theirsTuple], $order);

        $this->assertSame(1, $moved, 'the handover moved more than this store\'s own answer.');

        $rows = collect($this->rows())->keyBy('value')->all();

        $this->assertSame((int) $order->id, $rows['For Dad']['order_id'],
            'PREMISE: store A\'s own answer did not move either, so the refusal below proves '
            . 'nothing');
        $this->assertNull($rows['Store B engraving']['order_id'],
            'store B\'s answer was stamped with store A\'s order id. `forOrder()` filters by '
            . 'store, so store A would see an answer under an order number it does not own while '
            . 'store B\'s own read shows nothing.');
        $this->assertSame($theirsCart, $rows['Store B engraving']['cart_id'],
            'store B\'s answer was detached from its own basket line.');
        $this->assertNotSame($mineCart, $theirsCart);
    }

    #[Test]
    public function test_an_order_belonging_to_another_store_takes_nothing(): void
    {
        [$cartId, $tuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');

        $foreign = $this->order($this->storeB);

        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([$tuple], $foreign),
            'store A\'s answer was handed to store B\'s order. `Order` carries no `StoreScope` and '
            . 'no `config/tenancy.php` entry, so nothing in the framework compares an order id '
            . 'with a store — the guard in `attachCartToOrder()` is the whole of it.');

        $this->assertSame($cartId, $this->rows()[0]['cart_id']);

        // THE CONTROL: the same tuple and the same answer DO move to this store's own order, so
        // the refusal above is about the order's owner and not about an unreachable fixture.
        $own = $this->order($this->storeA);

        $this->assertSame(1, CustomisationCheckoutHandover::fromCartLines([$tuple], $own));
    }

    #[Test]
    public function test_a_tuple_naming_neither_a_customer_nor_a_cookie_resolves_nothing(): void
    {
        [$cartId, $tuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');
        $order = $this->order($this->storeA);

        $blind = $tuple;
        $blind['customer_id'] = 0;
        $blind['cookie_session_id'] = null;

        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([$blind], $order),
            'a tuple naming neither a customer nor a cookie matched rows anyway. Against 0 it '
            . 'would match every guest line in the store — the reason `clearCartLines()` has the '
            . 'same `continue`.');

        $this->assertSame($cartId, $this->rows()[0]['cart_id']);

        // THE CONTROL: the real tuple does resolve.
        $this->assertSame(1, CustomisationCheckoutHandover::fromCartLines([$tuple], $order));
    }

    #[Test]
    public function test_a_signed_in_shoppers_line_is_resolved_by_their_id_and_not_by_a_cookie(): void
    {
        $customer = Customer::forceCreate([
            'first_name' => 'Signed', 'last_name' => 'Shopper',
            'email' => 'hv-shopper@example.test', 'password' => bcrypt('x'),
            'store_id' => $this->storeA->id, 'created_by' => $this->storeA->created_by,
        ]);

        $field = $this->field($this->storeA, $this->mugA);

        $cartId = DB::table('carts')->insertGetId([
            'customer_id' => $customer->id, 'product_id' => $this->mugA->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 40.00, 'store_id' => $this->storeA->id,
            'cookie_session_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        ProductCustomisations::record($this->storeA->id, $this->mugA->id, $cartId, [$field->id => 'For Dad']);

        $order = $this->order($this->storeA);

        $moved = CustomisationCheckoutHandover::fromCartLines([[
            'customer_id' => $customer->id,
            'cookie_session_id' => null,
            'product_id' => $this->mugA->id,
            'variant_id' => 0,
            'store_id' => $this->storeA->id,
        ]], $order);

        $this->assertSame(1, $moved, 'a signed-in shopper\'s answer was not handed over. '
            . '`cookie_session_id` is NULL on their line, so the cookie limb cannot find it.');
        $this->assertSame(['For Dad'], $this->answersOn($order));
    }

    #[Test]
    public function test_nothing_at_all_is_an_absence_and_not_an_error(): void
    {
        $order = $this->order($this->storeA);

        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([], $order));
        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([['store_id' => 0]], $order));
        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([[]], $order));
        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([['store_id' => 'x']], $order));
    }

    #[Test]
    public function test_a_missing_order_never_throws_into_a_committed_checkout(): void
    {
        [$cartId, $tuple] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');

        /*
         * AND IT DOES NOT LOG AN ERROR EITHER, which is the half that separates the early return
         * from the `catch`. Without the guard the call still answers 0 — the `\Throwable` arm
         * swallows the null dereference — so a test that only checked the return value cannot tell
         * "refused cleanly" from "crashed and was caught", and the roster measured exactly that
         * (`mutate-prd004-order-record.py` #18 survived). An ordinary absence writing an
         * `error`-level line to a merchant's log is noise that hides the real failures.
         */
        \Illuminate\Support\Facades\Log::spy();

        foreach ([null, 'an order', 17, (object) [], (object) ['id' => 0]] as $notAnOrder) {
            $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([$tuple], $notAnOrder),
                var_export($notAnOrder, true) . ' was accepted as an order. The money has already '
                . 'moved at this point in the checkout, so this call must never throw.');
        }

        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([], $this->order($this->storeA)));

        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error');

        $this->assertSame($cartId, $this->rows()[0]['cart_id']);
    }

    /**
     * A TUPLE THE QUERY BUILDER CANNOT BIND IS SWALLOWED AND LOGGED, NOT THROWN.
     *
     * This is the case the `catch` exists for, and it is not the same case as a missing order: the
     * guard above returns early, while this one really does raise inside the builder. The money has
     * moved and the order is committed by the time this runs, so a throw here would turn a
     * recoverable annoyance into a 500 on a paid checkout — the failure direction `clearCartLines()`
     * chose for itself and the reason this method mirrors it.
     *
     * `\Throwable` AND NOT `\Exception` OR `\RuntimeException`: what comes out of a bad binding is
     * an `Error` in PHP 8, which an `\Exception` arm does not catch. The roster narrows the arm
     * (`mutate-prd004-order-record.py` #19) and this case is what notices.
     */
    #[Test]
    public function test_a_tuple_the_builder_cannot_bind_is_swallowed_rather_than_thrown(): void
    {
        [$cartId] = $this->answeredLine($this->storeA, $this->mugA, 'For Dad');
        $order = $this->order($this->storeA);

        $unbindable = [
            'customer_id' => null,
            'cookie_session_id' => $this->guestCookie,
            // An object is not a bindable value; the builder raises rather than matching nothing.
            'product_id' => (object) ['id' => $this->mugA->id],
            'variant_id' => 0,
            'store_id' => (int) $this->storeA->id,
        ];

        $this->assertSame(0, CustomisationCheckoutHandover::fromCartLines([$unbindable], $order),
            'an unbindable tuple propagated out of the handover, which would 500 a checkout whose '
            . 'money has already moved.');

        $this->assertSame($cartId, $this->rows()[0]['cart_id'],
            'the failed pass moved something anyway.');

        // THE CONTROL: the same basket and the same order DO hand over once the tuple is usable,
        // so the refusal above is about the binding and not about an empty fixture.
        $usable = $unbindable;
        $usable['product_id'] = (int) $this->mugA->id;

        $this->assertSame(1, CustomisationCheckoutHandover::fromCartLines([$usable], $order));
    }

    // =============================================================================================
    // the predicate agreement — trap 4
    // =============================================================================================

    #[Test]
    public function test_the_handover_resolves_the_rows_the_delete_will_delete(): void
    {
        $handover = $this->sourceWithoutComments(
            dirname(__DIR__, 3) . '/app/Support/Catalogue/CustomisationCheckoutHandover.php'
        );

        $limbs = [
            "where('product_id'",
            "where('variant_id'",
            "where('store_id'",
            'forCustomer(',
            'forGuestCookie(',
        ];

        foreach ($limbs as $limb) {
            $this->assertStringContainsString($limb, $handover,
                'the handover no longer builds the predicate `clearCartLines()` builds. A '
                . 'divergence re-points an answer off a line that is not part of this order, or '
                . 'leaves one on a row about to vanish.');
        }

        foreach ([
            'app/Services/PaymentService.php',
            'app/Http/Controllers/PaymentController.php',
        ] as $relative) {
            $deleter = $this->sourceWithoutComments(dirname(__DIR__, 3) . '/' . $relative);

            foreach ($limbs as $limb) {
                $this->assertStringContainsString($limb, $deleter,
                    $relative . ' no longer builds the predicate the handover mirrors.');
            }

            $this->assertStringContainsString('CustomisationCheckoutHandover::fromCartLines(', $deleter,
                $relative . ' empties the basket without handing the answers over first. The '
                . 'answer rows have no foreign key, so they orphan silently.');
        }
    }

    #[Test]
    public function test_the_handover_runs_before_the_delete_at_every_site(): void
    {
        foreach ([
            'app/Services/PaymentService.php' => 1,
            'app/Http/Controllers/PaymentController.php' => 2,
        ] as $relative => $expectedSites) {
            $source = $this->sourceWithoutComments(dirname(__DIR__, 3) . '/' . $relative);

            $handovers = [];
            $clears = [];
            $offset = 0;

            while (($at = strpos($source, 'CustomisationCheckoutHandover::fromCartLines(', $offset)) !== false) {
                $handovers[] = $at;
                $offset = $at + 1;
            }

            $offset = 0;

            while (($at = strpos($source, '$this->clearCartLines($cartLinesToClear)', $offset)) !== false) {
                $clears[] = $at;
                $offset = $at + 1;
            }

            $this->assertCount($expectedSites, $clears, $relative . ' has a different number of '
                . 'basket-emptying sites than this case knows about, so one of them may have no '
                . 'handover at all.');
            $this->assertCount($expectedSites, $handovers, $relative . ' does not hand the '
                . 'answers over at every basket-emptying site.');

            foreach ($clears as $index => $clearAt) {
                $this->assertLessThan($clearAt, $handovers[$index], $relative . ' hands the '
                    . 'answers over AFTER emptying the basket. `$cartLinesToClear` holds identity '
                    . 'tuples rather than cart ids, so by then there is nothing left to resolve.');
            }
        }
    }
}
