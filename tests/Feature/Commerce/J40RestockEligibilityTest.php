<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ReturnInspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `J40` / `RET-002` — RETURN INSPECTION AND **EXPLICIT** RESTOCK ELIGIBILITY.
 *
 * The owner's ruling of 2026-12-02, verbatim:
 *
 *   *"Implement return inspection and explicit restock eligibility. Support optional inspection
 *   policies without silently blocking existing merchants. Never restock damaged, unreceived or
 *   otherwise ineligible inventory as though it were available."*
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT WAS ALREADY THERE, AND WHAT THE RULING ADDS — three things, and the first is the one
 * engineering had declined
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `GAP-363` shipped the recorded-verdict half: `order_return_inspections`,
 * `App\Services\ReturnInspection` with `resellable`/`damaged`/`quarantined`, and
 * `blocksRestock()` consulted at all three post-delivery restock doors. What it did NOT build was
 * *requiring* an inspection, and the `J40` entry of `OWNER-DECISION-PACKAGE.md` recommended leaving
 * it unbuilt because *"every store on the platform has zero verdicts, so mandating inspection would
 * stop every restock everywhere on day one"*.
 *
 * **The ruling overrules that recommendation and resolves the objection in the same sentence.**
 * *"Support **optional** inspection policies **without silently blocking existing merchants**"* is
 * not "mandate inspection" — it is "let a merchant ask for it". So:
 *
 *   1. **An optional per-store policy**, `RefundPolicy::REQUIRE_INSPECTION`, in the
 *      `order_refund_settings` shape the other three toggles already use. **Absent is OFF**, which
 *      is the state of every store on the platform, so nothing is blocked for anybody who has not
 *      asked. That is the whole of *"without silently blocking existing merchants"* and it is
 *      asserted twice below, in both directions.
 *   2. **`unreceived` as a first-class verdict.** The ruling names it: *"Never restock damaged,
 *      **unreceived** or otherwise ineligible inventory"*. The shipped vocabulary had no way to say
 *      *"the customer says they sent it back and it never arrived"* — a merchant could only record
 *      `quarantined`, which means something else (received, not yet judged). It is now
 *      `ReturnInspection::VERDICT_NOT_RECEIVED` and it is not resellable, which is the "never
 *      restock" half.
 *   3. **An EXPLICIT eligibility answer**, {@see ReturnInspection::restockEligibility()}, replacing a
 *      bare boolean. *"Explicit restock eligibility"* is the ruling's own phrase, and a `true`/`false`
 *      cannot say WHY — which matters now that there are two independent reasons to withhold a line
 *      (a recorded verdict, and a policy with no verdict) and they need different logs, different
 *      merchant messages and, as below, opposite failure directions.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE FAILURE DIRECTION NOW FOLLOWS THE STORE'S OWN CHOICE, AND THAT IS THE SUBTLEST PART
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `blocksRestock()` fails **OPEN** on an unreadable table, deliberately and against this project's
 * usual posture: it BLOCKS an action rather than refusing one, so failing closed would withhold
 * goods a merchant physically holds on no evidence, and would break every environment that has not
 * run the migration.
 *
 * **That reasoning is unchanged for a store that has not opted in, and it inverts for one that
 * has.** A merchant who switched `require_inspection` on has said *"do not return goods to sale
 * until somebody has looked at them"*, and *"I could not read whether anybody looked"* is not
 * somebody having looked. Failing open there would restock uninspected goods against an explicit
 * instruction — which is exactly what the ruling's last sentence forbids. So the direction is the
 * store's own: open by default, closed for a store that asked. Both halves are driven, because a
 * single direction would be wrong for one of the two populations and nothing else would say so.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * WHAT THIS FILE DOES NOT ASSERT, named rather than left to be discovered
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The three doors' own behaviour with a recorded `damaged` verdict is already pinned by
 * `ReturnConditionInspectionTest` (10 cases driving all three) and is not re-driven here. This file
 * is about the eligibility ANSWER and the policy, and it drives one door end to end
 * (`Order::performProductReturn()`) so the policy is proved to reach real stock rather than only the
 * predicate.
 */
class J40RestockEligibilityTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 7;
    private const STORE_B = 9;
    private const ACTOR = 11;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(
            Schema::hasTable(ReturnInspection::TABLE),
            'premise: the ' . ReturnInspection::TABLE . ' migration must have run, or every case '
            . 'here would measure the fail-open arm instead of the gate'
        );
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function orderWithLines(int $storeId, array $lines): Order
    {
        $order = new Order();
        $order->store_id = $storeId;
        $order->product_json = json_encode($lines);
        $order->final_price = 100;
        $order->delivered_status = 1;
        $order->save();

        return $order;
    }

    /** @return array<string, mixed> */
    private function line($productId, $variantId, int $qty): array
    {
        return [
            'product_id' => $productId,
            'variant_id' => $variantId,
            'qty' => $qty,
            'final_price' => 10 * $qty,
        ];
    }

    /**
     * Switch the per-store policy on, through the same table the Settings screen writes.
     *
     * `user_id` is a REAL user: `order_refund_settings` carries a foreign key to `users` (it is in
     * `UserDeletionSafety::CASCADE_DEPENDENCIES` for that reason), so an invented id is refused by
     * the engine and the case would fail on the fixture rather than on the gate.
     */
    private function requireInspection(int $storeId, int $isActive = 1): void
    {
        DB::table('order_refund_settings')->insert([
            'name' => \App\Services\RefundPolicy::REQUIRE_INSPECTION,
            'is_active' => $isActive,
            'store_id' => $storeId,
            'user_id' => $this->someUserId(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Any existing user, or one made for the purpose. The setting's owner is not what is under test. */
    private function someUserId(): int
    {
        $existing = DB::table('users')->orderBy('id')->value('id');

        return $existing !== null ? (int) $existing : (int) $this->makeMerchant()->id;
    }

    // ═══════════════════════════════════════════════════════════ 1. THE NEW VERDICT

    /**
     * `unreceived` IS A VERDICT, AND IT IS NOT RESELLABLE.
     *
     * The ruling names three ineligible kinds — *"damaged, unreceived or otherwise ineligible"* —
     * and the shipped vocabulary could express only the first and a generic hold. Recording
     * *"never arrived"* as `quarantined` would have been a false statement about goods the merchant
     * does not physically hold, and `quarantined` is read by the merchant screen as "set aside",
     * which is a different operational instruction.
     */
    public function test_goods_that_never_arrived_are_a_recordable_verdict_and_are_not_resellable(): void
    {
        $this->assertArrayHasKey(
            ReturnInspection::VERDICT_NOT_RECEIVED,
            ReturnInspection::VERDICTS,
            'the ruling names "unreceived" inventory explicitly; there must be a way to record it'
        );

        $this->assertFalse(
            ReturnInspection::VERDICTS[ReturnInspection::VERDICT_NOT_RECEIVED],
            'goods that never arrived must never be restocked as though they were available'
        );

        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);
        $service = app(ReturnInspection::class);

        $this->assertTrue(
            $service->record(self::STORE_A, $order->id, 501, 0, ReturnInspection::VERDICT_NOT_RECEIVED, self::ACTOR),
            'the verdict must be storable, or the vocabulary entry is decoration'
        );

        $this->assertTrue(
            $service->blocksRestock(self::STORE_A, $order->id, 501, 0),
            'a line recorded as never received was still eligible for restock'
        );

        $this->assertSame(
            0,
            (int) DB::table(ReturnInspection::TABLE)->where('order_id', $order->id)->value('resellable'),
            'the stored boolean must be derived from VERDICTS and not from the caller'
        );
    }

    // ═══════════════════════════════════════════════════════════ 2. THE EXPLICIT ANSWER

    /**
     * EVERY WAY A LINE CAN BE ELIGIBLE OR NOT, WITH THE REASON NAMED.
     *
     * The states are asserted as a set, so a new one cannot arrive without a reader deciding which
     * side of the eligibility question it falls on — the same property
     * `J74ReaderSideOversellGuardTest`'s vocabulary case has, for the same reason.
     */
    public function test_the_eligibility_answer_names_its_reason(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);
        $service = app(ReturnInspection::class);

        $noVerdict = $service->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertTrue($noVerdict['eligible'], 'no verdict and no policy must stay eligible');
        $this->assertSame(ReturnInspection::ELIGIBLE_NOT_INSPECTED, $noVerdict['state']);
        $this->assertNull($noVerdict['verdict'], 'there is no verdict, so none may be reported');

        $service->record(self::STORE_A, $order->id, 501, 0, ReturnInspection::VERDICT_RESELLABLE, self::ACTOR);
        $resellable = $service->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertTrue($resellable['eligible']);
        $this->assertSame(ReturnInspection::ELIGIBLE_INSPECTED, $resellable['state']);
        $this->assertSame(ReturnInspection::VERDICT_RESELLABLE, $resellable['verdict']);

        $service->record(self::STORE_A, $order->id, 501, 0, ReturnInspection::VERDICT_DAMAGED, self::ACTOR);
        $damaged = $service->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertFalse($damaged['eligible']);
        $this->assertSame(ReturnInspection::INELIGIBLE_RECORDED, $damaged['state']);
        $this->assertSame(
            ReturnInspection::VERDICT_DAMAGED,
            $damaged['verdict'],
            'the reason a merchant is shown must be the verdict they recorded, not a generic refusal'
        );
    }

    /** The boolean the three doors call is derived from the explicit answer, not computed twice. */
    public function test_the_doors_boolean_agrees_with_the_explicit_answer_in_every_state(): void
    {
        $service = app(ReturnInspection::class);

        $scenarios = [
            'no verdict' => null,
            ReturnInspection::VERDICT_RESELLABLE => ReturnInspection::VERDICT_RESELLABLE,
            ReturnInspection::VERDICT_DAMAGED => ReturnInspection::VERDICT_DAMAGED,
            ReturnInspection::VERDICT_QUARANTINED => ReturnInspection::VERDICT_QUARANTINED,
            ReturnInspection::VERDICT_NOT_RECEIVED => ReturnInspection::VERDICT_NOT_RECEIVED,
        ];

        foreach ($scenarios as $label => $verdict) {
            $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);

            if ($verdict !== null) {
                $service->record(self::STORE_A, $order->id, 501, 0, $verdict, self::ACTOR);
            }

            $this->assertSame(
                ! $service->restockEligibility(self::STORE_A, $order->id, 501, 0)['eligible'],
                $service->blocksRestock(self::STORE_A, $order->id, 501, 0),
                'blocksRestock() and restockEligibility() disagree for "' . $label . '". They must be '
                . 'one decision, or the three doors and the merchant screen can say opposite things '
                . 'about the same line.'
            );
        }
    }

    // ═══════════════════════════════════════════════════════════ 3. THE OPTIONAL POLICY

    /**
     * **THE COMPATIBILITY ASSERTION, AND IT IS THE WHOLE OF *"WITHOUT SILENTLY BLOCKING EXISTING
     * MERCHANTS"*.**
     *
     * No row in `order_refund_settings` means the policy is off, which is the state of every store
     * on the platform. A line with no verdict must stay eligible, and real stock must still come
     * back through a real door.
     */
    public function test_a_store_that_has_not_asked_for_inspection_is_unaffected(): void
    {
        $this->assertSame(
            0,
            DB::table('order_refund_settings')->count(),
            'premise: nothing seeds this table, so "never configured" is the platform\'s state'
        );

        $f = $this->tenantWithProduct();

        $this->assertTrue(
            app(ReturnInspection::class)
                ->restockEligibility($f['store_id'], $f['order']->id, $f['product']->id, 0)['eligible'],
            'a store that has recorded no inspection and asked for no policy was blocked'
        );

        Order::product_return([
            'order_id' => $f['order']->id,
            'product_id' => $f['product']->id,
            'variant_id' => 0,
        ]);

        $this->assertSame(
            9,
            (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'),
            'the units did not come back through the real return door, so the "unaffected" claim is '
            . 'about a predicate and not about stock'
        );
    }

    /**
     * WITH THE POLICY ON AND NO VERDICT, THE LINE IS WITHHELD — AND REAL STOCK DOES NOT MOVE.
     *
     * Driven through `Order::performProductReturn()`, the door with the fewest controls of its own,
     * so this is a measurement of stock and not of a boolean.
     */
    public function test_a_store_that_asked_for_inspection_withholds_an_uninspected_line(): void
    {
        $f = $this->tenantWithProduct();
        $this->requireInspection($f['store_id']);

        $answer = app(ReturnInspection::class)
            ->restockEligibility($f['store_id'], $f['order']->id, $f['product']->id, 0);

        $this->assertFalse($answer['eligible']);
        $this->assertSame(ReturnInspection::INELIGIBLE_INSPECTION_REQUIRED, $answer['state']);
        $this->assertNull($answer['verdict'], 'no verdict exists, so none may be reported as the reason');

        Order::product_return([
            'order_id' => $f['order']->id,
            'product_id' => $f['product']->id,
            'variant_id' => 0,
        ]);

        $this->assertSame(
            7,
            (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'),
            'the store requires an inspection and none was recorded, yet the units were credited'
        );

        $fresh = Order::withoutGlobalScopes()->find($f['order']->id);
        $lines = json_decode((string) $fresh->product_json, true);

        $this->assertSame(
            1,
            (int) ($lines[0]['return'] ?? 0),
            'the RETURN itself must still be recorded — RET-007 keeps the sales record, and this '
            . 'policy decides only the shelf'
        );

        $this->assertFalse(
            Order::lineStockAlreadyRestored($lines[0]),
            'a withheld line must NOT be stamped as restored: every return, refund and cancel '
            . 'surface reads that marker as "the goods are already back", so a false claim here is '
            . 'what would stop the legitimate credit once somebody inspects the item'
        );
    }

    /** And once the goods are inspected and passed, the same line credits normally. */
    public function test_an_inspected_and_passed_line_credits_under_the_policy(): void
    {
        $f = $this->tenantWithProduct();
        $this->requireInspection($f['store_id']);

        app(ReturnInspection::class)->record(
            $f['store_id'], $f['order']->id, $f['product']->id, 0,
            ReturnInspection::VERDICT_RESELLABLE, self::ACTOR
        );

        Order::product_return([
            'order_id' => $f['order']->id,
            'product_id' => $f['product']->id,
            'variant_id' => 0,
        ]);

        $this->assertSame(
            9,
            (int) DB::table('products')->where('id', $f['product']->id)->value('product_stock'),
            'the policy is satisfied by a resellable verdict and the units must come back; without '
            . 'this control the case above only proves the door can refuse everything'
        );
    }

    /** An explicit 0 in the settings row is off, exactly as the Settings screen renders it. */
    public function test_an_explicitly_switched_off_policy_blocks_nothing(): void
    {
        $f = $this->tenantWithProduct();
        $this->requireInspection($f['store_id'], 0);

        $this->assertTrue(
            app(ReturnInspection::class)
                ->restockEligibility($f['store_id'], $f['order']->id, $f['product']->id, 0)['eligible'],
            'a row whose is_active is 0 must read as off — "configured off" and "never configured" '
            . 'are the same claim to the merchant, which is what the Settings screen shows'
        );
    }

    /** The policy belongs to one store and cannot reach another's returns. */
    public function test_one_stores_policy_does_not_block_another_stores_return(): void
    {
        $f = $this->tenantWithProduct();
        $this->requireInspection(self::STORE_B);

        $this->assertTrue(
            app(ReturnInspection::class)
                ->restockEligibility($f['store_id'], $f['order']->id, $f['product']->id, 0)['eligible'],
            'store B switched the policy on and store A\'s uninspected line was withheld — the '
            . 'policy read is not store-scoped'
        );
    }

    // ═══════════════════════════════════════════════════════════ 4. THE FAILURE DIRECTIONS

    /**
     * AN UNREADABLE TABLE BLOCKS NOTHING FOR A STORE THAT DID NOT ASK — unchanged, and the reason
     * is the one `ReturnInspection`'s docblock already gives.
     */
    public function test_an_unreadable_table_still_blocks_nothing_without_the_policy(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);
        app(ReturnInspection::class)->record(self::STORE_A, $order->id, 501, 0, ReturnInspection::VERDICT_DAMAGED, self::ACTOR);

        $this->assertTrue(
            app(ReturnInspection::class)->blocksRestock(self::STORE_A, $order->id, 501, 0),
            'premise: the verdict blocks while the table is readable, or dropping it proves nothing'
        );

        Schema::drop(ReturnInspection::TABLE);

        $answer = app(ReturnInspection::class)->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertTrue(
            $answer['eligible'],
            'a store that asked for no policy must not have goods withheld because a table could '
            . 'not be read — that withholds a merchant\'s own stock on no evidence, and it would '
            . 'break every environment that has not run the migration'
        );
        $this->assertSame(ReturnInspection::ELIGIBLE_UNREADABLE, $answer['state']);
    }

    /**
     * **AND IT INVERTS FOR A STORE THAT DID ASK.** The merchant said *"do not return goods to sale
     * until somebody has looked"*; *"I could not read whether anybody looked"* is not somebody
     * having looked.
     *
     * This is the only place in the codebase where a gate's failure direction is taken from a
     * merchant setting rather than fixed, so it is asserted rather than described.
     */
    public function test_an_unreadable_table_withholds_for_a_store_that_asked_for_inspection(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);
        $this->requireInspection(self::STORE_A);

        Schema::drop(ReturnInspection::TABLE);

        $answer = app(ReturnInspection::class)->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertFalse(
            $answer['eligible'],
            'the store requires an inspection and the verdict table could not be read, so nothing '
            . 'can show that anybody looked. Crediting the units there is the "restock ineligible '
            . 'inventory as though it were available" the ruling forbids.'
        );
        $this->assertSame(ReturnInspection::INELIGIBLE_INSPECTION_REQUIRED, $answer['state']);
    }

    /**
     * AN UNREADABLE **SETTINGS** TABLE LEAVES THE POLICY OFF, so the gate degrades to exactly the
     * pre-ruling behaviour rather than to a platform-wide block.
     *
     * `RefundPolicy::allows()` already fails closed — which for a question phrased *"does this store
     * require inspection"* means "no" — and this case is what stops that composition being an
     * accident.
     */
    public function test_an_unreadable_settings_table_leaves_the_policy_off(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);

        Schema::drop('order_refund_settings');

        $answer = app(ReturnInspection::class)->restockEligibility(self::STORE_A, $order->id, 501, 0);

        $this->assertTrue(
            $answer['eligible'],
            'an unreadable settings table must leave the policy OFF, so a store that never asked '
            . 'for inspection is never blocked by a schema problem'
        );
        $this->assertSame(ReturnInspection::ELIGIBLE_NOT_INSPECTED, $answer['state']);
    }

    // ═══════════════════════════════════════════════════════════ 5. THE REFUSAL IS READABLE

    /** A withheld line says why, once, naming the door — or a merchant cannot explain their stock. */
    public function test_a_policy_refusal_is_logged_with_the_door_that_asked(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);
        $this->requireInspection(self::STORE_A);

        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = [$message->level, $message->message, $message->context];
        });

        app(ReturnInspection::class)->blocksRestock(self::STORE_A, $order->id, 501, 0, 'TestDoor::restock');

        $policyLines = array_values(array_filter(
            $logged,
            static fn ($e) => str_contains($e[1], 'requires an inspection')
        ));

        $this->assertCount(
            1,
            $policyLines,
            'exactly one line must explain a policy refusal. Logged: '
            . json_encode(array_map(static fn ($e) => $e[0] . ': ' . $e[1], $logged))
        );

        $this->assertSame('warning', $policyLines[0][0]);
        $this->assertSame('TestDoor::restock', $policyLines[0][2]['site'] ?? null,
            'the door that asked must be named, or a merchant cannot tell which action withheld the goods');
        $this->assertSame(501, $policyLines[0][2]['product_id'] ?? null);
        $this->assertSame($order->id, $policyLines[0][2]['order_id'] ?? null);
    }

    /** A store with no policy logs nothing, so the line cannot become noise for the whole platform. */
    public function test_no_policy_logs_no_refusal(): void
    {
        $order = $this->orderWithLines(self::STORE_A, [$this->line(501, 0, 2)]);

        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });

        app(ReturnInspection::class)->blocksRestock(self::STORE_A, $order->id, 501, 0, 'TestDoor::restock');

        $this->assertSame(
            [],
            array_values(array_filter($logged, static fn ($m) => str_contains($m, 'requires an inspection'))),
            'a store that asked for nothing produced a refusal line. Every return at every store '
            . 'would write one.'
        );
    }

    // ═══════════════════════════════════════════════════════════ FIXTURE

    /**
     * A real merchant, a real store, a real stock-tracked product and a delivered order carrying it.
     *
     * The product starts at 7 and the line carries 2, so a credited return reads 9 and a withheld
     * one reads 7 — two figures that cannot be confused, which a 0-or-2 fixture would allow.
     *
     * @return array{store_id:int, product:Product, order:Order}
     */
    private function tenantWithProduct(): array
    {
        $decoy = $this->makeMerchant();
        $this->makeStore($decoy);

        [$merchant, $store] = $this->makeTenant();
        $merchant = User::find($merchant->id);

        $product = Product::forceCreate([
            'name' => 'Returned scarf',
            'slug' => 'returned-scarf-' . uniqid(),
            'description' => 'x',
            'price' => 10,
            'track_stock' => 1,
            'trending' => 0,
            'stock_status' => 'in_stock',
            'product_stock' => 7,
            'status' => 1,
            'variant_product' => 0,
            'stock_order_status' => \App\Support\Commerce\BackorderPolicy::NOT_ALLOW,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        $order = $this->orderWithLines((int) $store->id, [$this->line($product->id, 0, 2)]);

        return ['store_id' => (int) $store->id, 'product' => $product, 'order' => $order];
    }
}
