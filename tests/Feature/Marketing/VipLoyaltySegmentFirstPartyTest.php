<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\CustomerSegment;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use App\Support\Marketing\CampaignAudience;
use App\Support\Segments\SegmentDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\BuildsARewardedDeliveredOrder;

/**
 * `GAP-966` / `MKT-005` — «VIP» WAS BUILT ON THE PROGRAMME THAT IS NOT IN FORCE.
 * =================================================================================================
 *
 * `MKT-005` names three things in one clause — «نقاط ولاء وVIP وإحالات مع سجل حركات», *loyalty
 * points, VIP and referrals, with a transaction log*. The VIP half shipped as the
 * `min_loyalty_points` segment rule, which is the right architecture (`ARCH-002` forbids a second
 * engine, and a VIP tier IS a saved predicate over customers). It was keyed on
 * `customers.total_club_point` — the column a VENDORED module declares.
 *
 * **SO THE ONLY EXPRESSION OF «VIP» IN THE PRODUCT WAS UNAVAILABLE ON EVERY STORE THAT RUNS THE
 * FIRST-PARTY LOYALTY PROGRAMME**, which is every store that has not installed `RewardClubPoint`:
 * `LoyaltyProgramme::substrateAvailable()` is `LoyaltyLedger::available() && !
 * LoyaltyBalance::available()`, so the two are mutually exclusive by construction. Measured before
 * this change, on a store whose shoppers held real balances: `availableRules()` did not offer the
 * rule, the segment form did not list it, and a definition that already carried it narrowed to
 * `1 = 0`. A merchant with a working points programme could not build a VIP segment at all — and
 * therefore could not aim a campaign at one, since `CampaignAudience` resolves its audience from a
 * segment.
 *
 * This is the same fault as `GAP-965` one surface along: a rule read by only one of its two
 * readers. `GAP-965` fixed the merchant's view of one customer's points; this fixes the only
 * feature that acts on them.
 *
 * **WHAT THIS FILE DOES NOT CHANGE.** The capability gate itself is right and stays: where there is
 * NEITHER programme the rule is still not offered and a stored threshold still narrows to nothing
 * rather than being ignored — `VipTierSegmentRuleTest` holds that line, re-pointed in the same
 * change to remove both substrates instead of only the vendored column, because dropping the
 * vendored column alone is now precisely the state in which the rule MUST work.
 *
 * THE FIRST-PARTY BALANCE IS DERIVED, SO THE RULE IS LIVE: {@see test_a_settled_exchange_moves_a_customer_out_of_the_vip_segment}
 * drives a real exchange through `OrderExchange` and watches the shopper leave the segment, which
 * is the property a stored tier column could not have.
 */
final class VipLoyaltySegmentFirstPartyTest extends SecurityTestCase
{
    use BuildsARewardedDeliveredOrder;
    use RefreshDatabase;

    /**
     * A shopper in this store.
     *
     * **NAMED `shopperIn` AND NOT `customer`, WHICH IS A MEASURED FACT RATHER THAN A PREFERENCE.**
     * `BuildsARewardedDeliveredOrder` declares its own `customer(int $storeId, int $code, int
     * $usedCode)` and a CLASS method shadows a trait's, so a `customer($store, $email)` here made
     * the trait's own fixture call this one -- "Attempt to read property id on int", from a line
     * nothing in the failing test mentions.
     */
    private function shopperIn($store, string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Vip', 'last_name' => 'Fixture',
            'email' => $email, 'store_id' => $store->id, 'status' => 1,
        ]);
    }

    private function dynamic($store, array $rules): CustomerSegment
    {
        $segment = new CustomerSegment();
        $segment->name = 'Vip ' . $this->uniqueFixtureRef();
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

    /** Points on this store's own programme, through the ledger's own writer. */
    private function points(int $storeId, int $customerId, float $delta, float $after): void
    {
        LoyaltyLedger::record(
            storeId: $storeId, customerId: $customerId, kind: LoyaltyLedger::EARN,
            delta: $delta, balanceBefore: $after - $delta, balanceAfter: $after,
            source: LoyaltyProgramme::SOURCE, orderId: null,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the rule is offered where the programme is the authority
    |--------------------------------------------------------------------------
    */

    /** THE REGRESSION CASE. The rule was withheld from every store running the programme. */
    public function test_the_rule_is_offered_where_the_first_party_programme_is_the_authority(): void
    {
        $this->assertFalse(Schema::hasColumn('customers', 'total_club_point'),
            'premise: the vendored column is absent, which is the state the rule was withheld in.');
        $this->assertTrue(LoyaltyProgramme::substrateAvailable(),
            'premise: and the first-party programme is the authority.');

        $this->assertArrayHasKey(
            'min_loyalty_points',
            SegmentDefinition::availableRules(),
            'the only expression of MKT-005\'s «VIP» is still unavailable on a store whose '
            . 'shoppers hold points.'
        );

        foreach (['min_orders', 'max_orders', 'ordered_since', 'not_ordered_since', 'has_abandoned_cart'] as $unaffected) {
            $this->assertArrayHasKey($unaffected, SegmentDefinition::availableRules(), sprintf(
                'premise: `%s` is still offered, so the change widened the capability rather than '
                . 'disabling the gate.', $unaffected
            ));
        }
    }

    /** And the merchant's own segment screen offers it, which is where a VIP tier is built. */
    public function test_the_segment_screen_offers_the_rule_on_a_store_running_the_programme(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Customer');

        $merchant->current_store = $store->id;
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get('/customer-segments');
        $response->assertOk();

        $rules = $response->original->getData()['rules'] ?? null;

        $this->assertIsArray($rules, 'premise: the screen hands the view a rule list.');
        $this->assertArrayHasKey('min_orders', $rules, 'premise: and it is the vocabulary list.');

        $this->assertArrayHasKey('min_loyalty_points', $rules,
            'the screen a merchant builds a segment on does not offer the VIP rule, so the '
            . 'capability widening never reaches the journey.');

        $this->assertStringContainsString(
            'Has at least this many loyalty points',
            (string) $response->getContent(),
            'and the rule must be on the rendered page, not only in the view data.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the rule selects on the derived balance
    |--------------------------------------------------------------------------
    */

    public function test_the_threshold_selects_on_the_first_party_balance(): void
    {
        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $vip = $this->shopperIn($store, 'vip-fp-a-' . uniqid() . '@e.test');
        $nearly = $this->shopperIn($store, 'vip-fp-b-' . uniqid() . '@e.test');
        $nobody = $this->shopperIn($store, 'vip-fp-c-' . uniqid() . '@e.test');

        $this->points($storeId, (int) $vip->id, 280.0, 280.0);
        $this->points($storeId, (int) $nearly->id, 100.0, 100.0);

        $this->assertSame(280.0, LoyaltyProgramme::balanceFor($storeId, (int) $vip->id),
            'premise: the derived balance really is 280.');

        $this->assertSame(
            [(int) $vip->id],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 200])),
            'the threshold did not select on the first-party balance.'
        );

        $bothIds = [(int) $vip->id, (int) $nearly->id];
        sort($bothIds);

        $this->assertSame(
            $bothIds,
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 100])),
            'the comparison is `>=`, so a customer sitting exactly on the threshold is in.'
        );

        unset($nobody);
    }

    /**
     * A SETTLED EXCHANGE MOVES A CUSTOMER OUT OF THE TIER, WITHOUT ANYTHING RECOMPUTING A TIER.
     *
     * The balance is the sum of its own log (`GAP-964` took 160 of 280 back when the exchange's
     * refund difference settled), and the segment is a saved predicate, so membership follows the
     * money with no stored tier to drift. Driven through the real services rather than by writing
     * ledger rows, because that is the claim.
     */
    public function test_a_settled_exchange_moves_a_customer_out_of_the_vip_segment(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $store = $f['store'];
        $storeId = $f['store_id'];
        $shopper = $f['shopper'];

        $vipAt200 = $this->dynamic($store, ['min_loyalty_points' => 200]);

        $this->assertSame(
            [(int) $shopper->id],
            $this->idsIn($vipAt200),
            'premise: the shopper is a VIP on the 280 points the order earned.'
        );

        $this->settleTheRefundDifference($f, '40.00');

        $this->assertSame(120.0, LoyaltyProgramme::balanceFor($storeId, (int) $shopper->id),
            'premise: the settled difference really took 160 points back.');

        $this->assertSame(
            [],
            $this->idsIn($vipAt200),
            'the shopper is still in the 200-point tier on a balance of 120. A segment over a '
            . 'derived balance must follow the reversal with nothing to recompute.'
        );

        $this->assertSame(
            [(int) $shopper->id],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 100])),
            'and they must still be in a tier their remaining balance does reach.'
        );
    }

    /**
     * "AT LEAST ZERO POINTS" INCLUDES THE CUSTOMERS WHO NEVER EARNED ONE.
     *
     * The vendored branch handles this explicitly (`NULL >= 0` is NULL, i.e. excluded, so it adds
     * `orWhereNull`). The derived branch has the same trap in a different shape: a customer with no
     * rows at all contributes no group to the aggregate, so a subquery would omit precisely the
     * customers the threshold plainly includes.
     */
    public function test_a_threshold_of_zero_includes_a_customer_who_never_earned_a_point(): void
    {
        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $earner = $this->shopperIn($store, 'vip-fp-zero-a-' . uniqid() . '@e.test');
        $never = $this->shopperIn($store, 'vip-fp-zero-b-' . uniqid() . '@e.test');

        $this->points($storeId, (int) $earner->id, 10.0, 10.0);

        $this->assertSame([], DB::table('loyalty_point_transactions')
            ->where('customer_id', $never->id)->pluck('id')->all(),
            'premise: the second customer has no movement at all.');

        $bothIds = [(int) $earner->id, (int) $never->id];
        sort($bothIds);

        $this->assertSame(
            $bothIds,
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 0])),
            'a zero threshold must include a customer who has never earned a point.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — whose points they are
    |--------------------------------------------------------------------------
    */

    /**
     * ANOTHER STORE'S MOVEMENTS DO NOT MAKE THIS STORE'S CUSTOMER A VIP.
     *
     * `LoyaltyPointTransaction` is absent from `config/tenancy.php`'s `scoped_models`, so no global
     * scope filters it for ANY principal and `customers.id` values repeat across tenants in a
     * shared database. The predicate is the segment's own store, which `applyTo()` is handed.
     */
    public function test_another_stores_points_do_not_make_this_stores_customer_a_vip(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();

        $shopper = $this->shopperIn($store, 'vip-fp-tenant-' . uniqid() . '@e.test');

        /* The SAME customer id, credited under the OTHER store. */
        $this->points((int) $other->id, (int) $shopper->id, 500.0, 500.0);

        $this->assertSame(500.0, LoyaltyProgramme::balanceFor((int) $other->id, (int) $shopper->id),
            'premise: the foreign rows really exist and really sum to 500.');
        $this->assertSame(0.0, LoyaltyProgramme::balanceFor((int) $store->id, (int) $shopper->id),
            'premise: and they are not this store\'s.');

        $this->assertSame(
            [],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 200])),
            'another tenant\'s points made this store\'s customer a VIP.'
        );
    }

    /**
     * THE STORE IS THE SEGMENT'S OWN, NOT THE SIGNED-IN ONE — ASSERTED WHERE THE TWO DIFFER.
     *
     * `applyTo()` takes the store as a parameter and `getCurrentStore()` is never asked, which is
     * the rule the whole project follows after F169: the helper hands an operator with no
     * `current_store` the hardcoded literal `1`, and reads the DEFAULT guard, so a storefront or
     * console caller resolves somebody else's store or none. The case above proves a foreign
     * store's points do not COUNT; this one proves the predicate is not merely absent — it is the
     * right store — because a mutant reading `getCurrentStore()` answers "nothing matched" there
     * and would survive it.
     */
    public function test_the_store_predicate_is_the_segments_own_store(): void
    {
        $this->makeTenant();
        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $this->assertNotSame(1, $storeId,
            'premise: the segment\'s store is not 1, so "their store" and the helper\'s literal '
            . 'are two different numbers and a mutant has somewhere wrong to land.');
        $this->assertNotSame($storeId, (int) getCurrentStore(),
            'premise: and nothing in this test body resolves that store as the current one.');

        $shopper = $this->shopperIn($store, 'vip-fp-store-' . uniqid() . '@e.test');
        $this->points($storeId, (int) $shopper->id, 300.0, 300.0);

        $this->assertSame(
            [(int) $shopper->id],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 200])),
            'the tier read a store other than the segment\'s own, so a segment resolves against '
            . 'whichever store the caller happens to have.'
        );
    }

    /**
     * AN UNKNOWN CAPABILITY IS NOT MET, which is the safe direction and the one a mutation can
     * reach. A rule added later with a capability nobody taught `capabilityMet()` is withheld from
     * the form and narrows to nothing; the other way round, a typo in a capability name would make
     * a rule unconditionally available and silently unevaluable — which is the exact failure this
     * whole gate exists to prevent, arriving through a spelling mistake.
     *
     * Reached by reflection deliberately: the method is private because no caller outside the class
     * should ask, and the alternative — adding a fake rule to `RULES` — would change the vocabulary
     * every other test reads.
     */
    public function test_an_unknown_capability_is_not_met(): void
    {
        $method = new \ReflectionMethod(SegmentDefinition::class, 'capabilityMet');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke(null, ['value' => 'int']),
            'premise: a rule declaring no capability is met, so the assertion below is about the '
            . 'unknown name and not about the guard clause.');

        $this->assertFalse(
            $method->invoke(null, ['value' => 'int', 'needs_capability' => 'loyalty_balanc']),
            'a capability name this method does not know was reported as MET, so a typo would '
            . 'offer a merchant a rule that cannot be evaluated.'
        );
    }

    /**
     * THE SOURCE PREDICATE IS NOT DECORATION. The same table holds the VENDORED observer's rows,
     * whose deltas describe the OTHER balance; summing both would invent a third figure that is
     * neither, and `LoyaltyProgramme::balanceFor()` states exactly that.
     */
    public function test_the_vendored_observers_rows_do_not_count_toward_the_tier(): void
    {
        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $shopper = $this->shopperIn($store, 'vip-fp-source-' . uniqid() . '@e.test');

        LoyaltyLedger::record(
            storeId: $storeId, customerId: (int) $shopper->id, kind: LoyaltyLedger::EARN,
            delta: 900.0, balanceBefore: 0.0, balanceAfter: 900.0,
            source: 'customer-observer', orderId: null,
        );

        $this->assertNotSame([], DB::table('loyalty_point_transactions')
            ->where('customer_id', $shopper->id)->pluck('id')->all(),
            'premise: the row exists, so an empty segment below is the source predicate.');

        $this->assertSame(
            [],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 200])),
            'a vendored-observer row was counted toward the first-party tier, which sums two '
            . 'different balances into one figure that belongs to neither.'
        );
    }

    /**
     * WHERE THE VENDORED COLUMN EXISTS IT IS STILL THE AUTHORITY, and the first-party rows are
     * ignored. `substrateAvailable()` is false there, so reading both would be the same defect
     * mirrored — a merchant on `RewardClubPoint` would get a tier built from a balance their store
     * does not use.
     */
    public function test_where_the_vendored_column_exists_it_is_still_the_authority(): void
    {
        Schema::table('customers', function ($table) {
            $table->float('total_club_point', 15, 2)->nullable();
        });

        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $onTheColumn = $this->shopperIn($store, 'vip-vendored-a-' . uniqid() . '@e.test');
        $onTheLedger = $this->shopperIn($store, 'vip-vendored-b-' . uniqid() . '@e.test');

        DB::table('customers')->where('id', $onTheColumn->id)->update(['total_club_point' => 400.0]);
        (new Customer)->flushCache();

        $this->points($storeId, (int) $onTheLedger->id, 900.0, 900.0);

        $this->assertFalse(LoyaltyProgramme::substrateAvailable(),
            'premise: the first-party programme stands down where the column exists.');

        $this->assertSame(
            [(int) $onTheColumn->id],
            $this->idsIn($this->dynamic($store, ['min_loyalty_points' => 200])),
            'the vendored column must remain the authority on a schema that has it.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the journey the tier exists for
    |--------------------------------------------------------------------------
    */

    /**
     * A CAMPAIGN AIMED AT THE VIP SEGMENT RESOLVES TO THE VIP AND NOBODY ELSE.
     *
     * This is why the rule matters rather than being a filter on a list: `CampaignAudience` takes
     * its audience from a segment, so with no VIP segment a merchant cannot aim a campaign at one.
     * NOTHING IS SENT HERE — `resolve()` is the preview walk and carries no transport.
     */
    public function test_a_campaign_aimed_at_the_vip_segment_resolves_to_the_vip_alone(): void
    {
        [, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $vip = $this->shopperIn($store, 'vip-campaign-a-' . uniqid() . '@e.test');
        $ordinary = $this->shopperIn($store, 'vip-campaign-b-' . uniqid() . '@e.test');

        $this->points($storeId, (int) $vip->id, 300.0, 300.0);

        $segment = $this->dynamic($store, ['min_loyalty_points' => 200]);

        $resolved = app(CampaignAudience::class)->resolve($storeId, (int) $segment->id);

        $this->assertSame(
            [(int) $vip->id],
            array_map(static fn (array $row): int => (int) $row['customer_id'], $resolved),
            'a campaign aimed at the VIP tier resolved to the wrong audience.'
        );

        unset($ordinary);
    }
}
