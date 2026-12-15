<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Support\Segments\SegmentDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` — THE SPEND-BASED VIP TIER, built under the owner's 2026-12-12 delegation.
 * =================================================================================================
 *
 * `MKT-005` is «نقاط ولاء وVIP وإحالات» — loyalty points, VIP and referrals. The loyalty-POINTS tier
 * (`min_loyalty_points`) and the points/ledger/referral/reversal machinery already shipped; this is
 * the SPEND tier, which `J37`/`J381` had recorded as "deliberately not offered" because a dynamic
 * segment cannot refuse a mixed-currency total the way the metric layer does.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION, AND WHAT THIS FILE PROVES
 * -------------------------------------------------------------------------------------------------
 *
 * The rule `min_spend` carries an AMOUNT and the CURRENCY the amount is in. {@see SegmentDefinition::applySpend()}
 * sums `orders.final_price` only over the orders taken in THAT ONE currency — the currency is a
 * bound `WHERE orders.currency_code = ?` applied before the `SUM`, so the aggregate is a per-currency
 * sum by construction and a second currency can never be added into it. That is "handle the currency
 * problem rather than duck it": the naive cross-currency `SUM` the metric layer refuses is never
 * built.
 *
 * THE DECISIVE CASE is {@see test_a_second_currency_is_never_added_into_the_threshold}: a customer
 * who spent 300 USD + 300 EUR does NOT clear a 500-USD tier (300 < 500), even though a naive sum of
 * 600 would — and a 600-EUR customer clears a 500-EUR tier but not a 500-USD one. A mis-handling of
 * the second currency fails here in BOTH directions.
 *
 * The rule is capability-gated on `orders.currency_code` existing, is OFF until a merchant configures
 * a segment with it, and — like the loyalty rule — narrows an unevaluable definition to NOTHING
 * rather than ignoring it, so "at least 2 orders AND spent 500 USD" cannot silently widen to every
 * two-order customer when the currency column is absent.
 *
 * @see \App\Support\Segments\SegmentDefinition::applySpend()
 * @see \Tests\Feature\Marketing\VipTierSegmentRuleTest  the loyalty-points sibling
 */
final class VipSpendSegmentRuleTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function customer($store, string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Vip', 'last_name' => 'Spender',
            'email' => $email, 'store_id' => $store->id, 'status' => 1,
        ]);
    }

    /** An order in a named currency, attributed to a real (non-guest) customer in this store. */
    private function spend($store, Customer $customer, string $currency, float $amount): void
    {
        $this->makeOrder($store, [
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'currency_code' => $currency,
            'final_price' => $amount,
        ]);
    }

    private function dynamic($store, array $rules): CustomerSegment
    {
        $segment = new CustomerSegment();
        $segment->name = 'Vip spend ' . $this->uniqueFixtureRef();
        $segment->kind = CustomerSegment::KIND_DYNAMIC;
        $segment->definition = SegmentDefinition::fromArray($rules)->toStored();
        $segment->store_id = $store->id;
        $segment->created_by = 1;
        $segment->save();

        return $segment;
    }

    /** @return array<int> the ids a segment resolves to, sorted */
    private function idsIn(CustomerSegment $segment): array
    {
        return $segment->customers()->pluck('customers.id')
            ->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    /** A spend rule's stored value, the shape the form posts. */
    private function threshold(int $amount, string $currency): array
    {
        return ['min_spend' => ['amount' => $amount, 'currency' => $currency]];
    }

    /**
     * Run a body with `orders.currency_code` absent, then restore it.
     *
     * The suite's schema HAS the column (a first-party migration declares it), so to exercise the
     * "capability absent" branch it is dropped for the duration — the mirror of
     * `VipTierSegmentRuleTest::withNeitherLoyaltyProgramme()`. Restored in a `finally` so a failing
     * assertion cannot leave the connection in a state a later case inherits.
     *
     * @param  callable():void  $body
     */
    private function withoutOrderCurrencyColumn(callable $body): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'currency_code'),
            'premise: the column is present before it is dropped, so the gate case is about a '
            . 'removal rather than a schema that never had it.');

        Schema::table('orders', function ($table): void {
            $table->dropColumn('currency_code');
        });

        try {
            $this->assertFalse(Schema::hasColumn('orders', 'currency_code'),
                'premise: the column is really gone, which is what the capability gate reads.');

            $body();
        } finally {
            Schema::table('orders', function ($table): void {
                $table->string('currency_code', 3)->nullable();
            });
        }
    }

    // ═══════════════════════════════════════════════ 1 — the capability gate (reachability premise)

    public function test_the_spend_rule_is_offered_where_the_order_currency_column_exists(): void
    {
        $this->assertArrayHasKey('min_spend', SegmentDefinition::availableRules(),
            'with `orders.currency_code` present the spend rule must be offered — otherwise the '
            . 'gate is a one-way door.');

        $this->assertSame('money', SegmentDefinition::RULES['min_spend']['value'],
            'the spend rule must carry both an amount and a currency, which is the whole point of '
            . 'the money value shape.');
    }

    public function test_the_spend_rule_is_withheld_where_the_currency_column_is_absent(): void
    {
        $this->withoutOrderCurrencyColumn(function (): void {
            $this->assertArrayNotHasKey('min_spend', SegmentDefinition::availableRules(),
                'a spend rule with no per-order currency cannot be scoped to one denomination, so '
                . 'offering it would let a merchant save a tier that matches nobody.');

            foreach (['min_orders', 'max_orders', 'ordered_since', 'not_ordered_since', 'has_abandoned_cart'] as $unaffected) {
                $this->assertArrayHasKey($unaffected, SegmentDefinition::availableRules(),
                    "the capability gate must not take `{$unaffected}` down with it.");
            }
        });
    }

    public function test_the_rule_stays_in_the_vocabulary_so_a_stored_definition_round_trips(): void
    {
        $this->assertArrayHasKey('min_spend', SegmentDefinition::RULES,
            'the full vocabulary is what SANITISES a stored row; dropping the rule from it would '
            . 'silently delete a merchant\'s saved spend tier the first time it was read where the '
            . 'column is absent.');

        $stored = SegmentDefinition::fromArray($this->threshold(500, 'USD'))->toStored();

        $this->assertSame(
            ['min_spend' => ['amount' => 500, 'currency' => 'USD']],
            SegmentDefinition::fromStored($stored)->rules(),
            'a round trip must preserve the amount and the currency even where the column is absent.'
        );
    }

    public function test_with_no_capability_the_rule_matches_nobody_rather_than_everybody(): void
    {
        [, $store] = $this->makeTenant();

        $a = $this->customer($store, 'spend-absent-a-' . uniqid() . '@e.test');

        // Orders placed BEFORE the column is dropped (makeOrder needs it to insert a row).
        $this->spend($store, $a, 'USD', 600);
        $this->spend($store, $a, 'USD', 600);

        $segmentSpend = $this->dynamic($store, $this->threshold(500, 'USD'));
        $segmentCombined = $this->dynamic($store, ['min_orders' => 2] + $this->threshold(500, 'USD'));
        $segmentOrdersOnly = $this->dynamic($store, ['min_orders' => 2]);

        $this->withoutOrderCurrencyColumn(function () use ($store, $a, $segmentSpend, $segmentCombined, $segmentOrdersOnly): void {
            $this->assertNotSame([], Customer::withoutGlobalScopes()->where('store_id', $store->id)->pluck('id')->all(),
                'premise: the store HAS a customer, so an empty result is the gate, not an empty table.');

            $this->assertSame([], $this->idsIn($segmentSpend),
                'an unevaluable spend rule must narrow to nothing.');

            $this->assertSame([(int) $a->id], $this->idsIn($segmentOrdersOnly),
                'premise: `min_orders => 2` alone really does select the customer, so the combined '
                . 'case below measures the spend limb narrowing it.');

            $this->assertSame([], $this->idsIn($segmentCombined),
                'adding an unevaluable spend rule must NARROW the result to nothing, not leave it as '
                . '`min_orders` allowed — ignoring it would hand the merchant a VIP on no spend '
                . 'evidence at all.');
        });
    }

    // ═════════════════════════════════════════════════════════ 2 — the rule itself, column present

    public function test_the_rule_selects_customers_at_or_above_the_threshold(): void
    {
        [, $store] = $this->makeTenant();

        $below = $this->customer($store, 'spend-below-' . uniqid() . '@e.test');
        $exactly = $this->customer($store, 'spend-exact-' . uniqid() . '@e.test');
        $above = $this->customer($store, 'spend-above-' . uniqid() . '@e.test');
        $never = $this->customer($store, 'spend-never-' . uniqid() . '@e.test');

        $this->spend($store, $below, 'USD', 200);
        $this->spend($store, $below, 'USD', 299);     // 499 total, below
        $this->spend($store, $exactly, 'USD', 500);   // exactly at
        $this->spend($store, $above, 'USD', 250);
        $this->spend($store, $above, 'USD', 251);     // 501 total, above
        // $never places no order at all.

        $this->assertSame(
            [(int) $exactly->id, (int) $above->id],
            $this->idsIn($this->dynamic($store, $this->threshold(500, 'USD'))),
            'at-or-above, so 499 is out, 500 is in, 501 is in, and a customer who never ordered is out.'
        );

        unset($never);
    }

    /**
     * THE DECISIVE CASE: a second currency is never added into the threshold.
     *
     * A naive `SUM(final_price)` would add 300 USD + 300 EUR to 600 and wrongly clear a 500-USD tier.
     * The per-currency predicate keeps each denomination separate: 300 USD < 500, so that customer
     * is out of the USD tier — and the 600-EUR customer is out of the USD tier but clears the EUR
     * tier, which is the merchant's second-segment path stated in the rule's docblock.
     */
    public function test_a_second_currency_is_never_added_into_the_threshold(): void
    {
        [, $store] = $this->makeTenant();

        $usdOnly = $this->customer($store, 'spend-usd-' . uniqid() . '@e.test');
        $mixed = $this->customer($store, 'spend-mixed-' . uniqid() . '@e.test');
        $eurOnly = $this->customer($store, 'spend-eur-' . uniqid() . '@e.test');

        $this->spend($store, $usdOnly, 'USD', 300);
        $this->spend($store, $usdOnly, 'USD', 300);   // 600 USD

        $this->spend($store, $mixed, 'USD', 300);
        $this->spend($store, $mixed, 'EUR', 300);     // 300 USD + 300 EUR — a cross-currency 600

        $this->spend($store, $eurOnly, 'EUR', 600);   // 600 EUR, 0 USD

        $this->assertSame(
            [(int) $usdOnly->id],
            $this->idsIn($this->dynamic($store, $this->threshold(500, 'USD'))),
            'a 500-USD tier must contain ONLY the 600-USD customer: the mixed customer\'s USD spend '
            . 'is 300, and summing their EUR into it to reach 600 is exactly the cross-currency bug '
            . 'this rule exists to avoid; the EUR-only customer is a different currency entirely.'
        );

        $this->assertSame(
            [(int) $eurOnly->id],
            $this->idsIn($this->dynamic($store, $this->threshold(500, 'EUR'))),
            'a 500-EUR tier contains only the 600-EUR customer — the merchant tiers on a second '
            . 'currency with a second segment, which is the stated limitation working as intended. '
            . 'The mixed customer\'s 300 EUR is below it, which also proves EUR is summed on its own.'
        );
    }

    public function test_the_rule_does_not_reach_another_stores_customers(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->customer($storeA, 'spend-mine-' . uniqid() . '@e.test');
        $theirs = $this->customer($storeB, 'spend-theirs-' . uniqid() . '@e.test');

        $this->spend($storeA, $mine, 'USD', 900);
        $this->spend($storeB, $theirs, 'USD', 900);

        $this->assertSame([(int) $mine->id], $this->idsIn($this->dynamic($storeA, $this->threshold(500, 'USD'))),
            'store B\'s 900-USD customer is not store A\'s VIP.');
        $this->assertSame([(int) $theirs->id], $this->idsIn($this->dynamic($storeB, $this->threshold(500, 'USD'))),
            'premise: and the other direction holds, so the case is not satisfied by an empty fixture.');
    }

    /**
     * `applyTo()` CARRIES ITS OWN STORE PREDICATE, asserted directly rather than through the model —
     * the same control `VipTierSegmentRuleTest` keeps for the loyalty rule.
     */
    public function test_apply_to_scopes_the_store_itself_and_not_only_through_the_model(): void
    {
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();

        $mine = $this->customer($storeA, 'spend-direct-mine-' . uniqid() . '@e.test');
        $theirs = $this->customer($storeB, 'spend-direct-theirs-' . uniqid() . '@e.test');

        $this->spend($storeA, $mine, 'USD', 900);
        $this->spend($storeB, $theirs, 'USD', 900);

        $ids = SegmentDefinition::fromArray($this->threshold(500, 'USD'))
            ->applyTo(Customer::withoutGlobalScopes()->disableCache(), (int) $storeA->id)
            ->pluck('customers.id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        $this->assertSame([(int) $mine->id], $ids,
            'given a builder with no predicate at all, applyTo() must scope the store itself.');
    }

    /** A guest checkout is not a customer's spend, mirroring the order-count rule's `is_guest = 0`. */
    public function test_guest_orders_are_not_counted_towards_a_customer(): void
    {
        [, $store] = $this->makeTenant();

        $customer = $this->customer($store, 'spend-guest-' . uniqid() . '@e.test');

        // A guest order that happens to carry this customer's id — not their spend.
        $this->makeOrder($store, [
            'customer_id' => $customer->id, 'is_guest' => 1,
            'currency_code' => 'USD', 'final_price' => 900,
        ]);

        $this->assertSame([], $this->idsIn($this->dynamic($store, $this->threshold(500, 'USD'))),
            'a guest basket carrying a customer id must not be summed as that customer\'s spend.');
    }

    // ═══════════════════════════════════════════════════════════════════════ 3 — the sanitiser

    public function test_the_threshold_and_currency_are_sanitised(): void
    {
        // A usable pair round-trips, with the currency upper-cased canonically.
        $this->assertSame(
            ['min_spend' => ['amount' => 500, 'currency' => 'USD']],
            SegmentDefinition::fromArray(['min_spend' => ['amount' => '500', 'currency' => 'usd']])->rules(),
            'a numeric-string amount and a lower-case currency from a form must coerce and upper-case.'
        );

        // Each of these is a half-stated or unusable rule and must be dropped whole.
        $bad = [
            ['amount' => 500],                                  // no currency
            ['currency' => 'USD'],                              // no amount
            ['amount' => 0, 'currency' => 'USD'],               // a zero tier is not a tier
            ['amount' => -5, 'currency' => 'USD'],              // negative
            ['amount' => 'abc', 'currency' => 'USD'],           // non-numeric amount
            ['amount' => 500, 'currency' => 'US'],              // not a 3-letter code
            ['amount' => 500, 'currency' => 'DOLLARS'],         // not a code
            ['amount' => 500, 'currency' => ''],                // empty currency
            500,                                                // a scalar, not a money shape
            'USD',                                              // a scalar, not a money shape
        ];

        foreach ($bad as $value) {
            $this->assertTrue(
                SegmentDefinition::fromArray(['min_spend' => $value])->isEmpty(),
                'a malformed spend rule must be dropped, not stored: ' . var_export($value, true)
            );
        }
    }

    /** A hostile stored amount or currency cannot reach the query as SQL text. */
    public function test_a_hostile_stored_definition_cannot_reach_the_query(): void
    {
        [, $store] = $this->makeTenant();
        $customer = $this->customer($store, 'spend-inj-' . uniqid() . '@e.test');
        $this->spend($store, $customer, 'USD', 900);

        $hostile = '{"min_spend":{"amount":"0 OR 1=1 --","currency":"USD\" OR \"1\"=\"1"}}';

        $definition = SegmentDefinition::fromStored($hostile);

        $this->assertTrue($definition->isEmpty(),
            'a non-integer amount and a non-code currency are both dropped by the sanitiser before '
            . 'they can reach a builder.');

        $segment = new CustomerSegment();
        $segment->name = 'Vip spend hostile ' . $this->uniqueFixtureRef();
        $segment->kind = CustomerSegment::KIND_DYNAMIC;
        $segment->store_id = $store->id;
        $segment->created_by = 1;
        $segment->save();

        DB::table('customer_segments')->where('id', $segment->id)->update(['definition' => $hostile]);
        $segment = CustomerSegment::withoutGlobalScopes()->find($segment->id);

        $this->assertSame([], $this->idsIn($segment),
            'an empty definition matches NOTHING, so a dropped spend rule cannot become "no filter, '
            . 'so all customers".');
    }

    // ═════════════════════════════════════════════════════════════════════ 4 — the merchant screen

    /**
     * The create form offers the spend rule where the capability is present, and withholds it where
     * it is absent — driven through the real route, because a gate nothing drives through the screen
     * is a gate on paper (the exact mutation `VipTierSegmentRuleTest` records surviving without this).
     */
    public function test_the_segment_screen_offers_the_spend_rule_when_the_capability_is_present(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Customer');
        $merchant->current_store = $store->id;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get('/customer-segments');
        $response->assertOk();

        $rules = $response->original->getData()['rules'] ?? null;
        $this->assertIsArray($rules, 'premise: the screen really hands the view a rule list.');
        $this->assertArrayHasKey('min_orders', $rules, 'premise: and it is the vocabulary list.');

        $this->assertArrayHasKey('min_spend', $rules,
            'the create form must offer the spend rule where `orders.currency_code` exists.');
    }

    public function test_the_segment_screen_withholds_the_spend_rule_when_the_capability_is_absent(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Customer');
        $merchant->current_store = $store->id;
        $merchant->save();

        $response = null;

        $this->withoutOrderCurrencyColumn(function () use ($merchant, &$response): void {
            $response = $this->actingAs($merchant->fresh())->get('/customer-segments');
        });

        $response->assertOk();

        $rules = $response->original->getData()['rules'] ?? null;
        $this->assertIsArray($rules);
        $this->assertArrayNotHasKey('min_spend', $rules,
            'the screen offered a spend rule that cannot be evaluated in this environment.');
    }

    /**
     * A stored spend rule renders on the show screen by its LABEL and as "amount currency", and is
     * named even where the capability is absent — the full `RULES` list the controller hands `show()`.
     */
    public function test_the_show_screen_names_a_stored_spend_rule(): void
    {
        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Customer');
        $merchant->current_store = $store->id;
        $merchant->save();

        $segment = $this->dynamic($store, $this->threshold(500, 'USD'));

        $this->assertSame(['min_spend' => ['amount' => 500, 'currency' => 'USD']], $segment->rule()->rules(),
            'premise: the stored spend rule survived sanitising.');

        $response = $this->actingAs($merchant->fresh())->get('/customer-segments/' . $segment->id);

        $response->assertOk();
        $response->assertSee(__(SegmentDefinition::RULES['min_spend']['label']), false);
        $response->assertSee('500', false);
        $response->assertSee('USD', false);
        $response->assertDontSee('min_spend', false);
    }
}
