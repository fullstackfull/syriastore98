<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\OrderRefundController;
use App\Models\Customer;
use App\Models\OrderRefund;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Marketing\BuildsARewardedDeliveredOrder;
use Tests\Support\StripsSourceComments;

/**
 * `GAP-965` / `MKT-005` / `P05-11` — THE MERCHANT'S CUSTOMER SCREEN READ THE OTHER PROGRAMME.
 * =================================================================================================
 *
 * `MKT-005` is «نقاط ولاء وVIP وإحالات مع سجل حركات» — loyalty points WITH A TRANSACTION LOG, and
 * `customer.show` is where a merchant reads one customer's. There are TWO loyalty programmes in
 * this codebase and they are MUTUALLY EXCLUSIVE BY CONSTRUCTION:
 *
 *     LoyaltyProgramme::substrateAvailable() === LoyaltyLedger::available() && ! LoyaltyBalance::available()
 *
 * `LoyaltyBalance::available()` is `Schema::hasColumn('customers', 'total_club_point')` — the
 * VENDORED `RewardClubPoint` column, absent from every environment that has not installed that
 * module. So on every store running the FIRST-PARTY programme the vendored reader answers *false*,
 * and `CustomerController::show()` fed that one answer to a view whose whole body sits behind it:
 *
 *     @if (! $ssLoyaltyAvailable) → "The loyalty points programme is not installed on this store,
 *                                   so there are no points and no history to show."
 *
 * MEASURED BEFORE THIS CHANGE: a store with the programme switched on, a shopper holding 120
 * points after an exchange, and that sentence on the merchant's screen. The shopper's own panel
 * shows the balance, what it is worth and every movement; the merchant's store-wide screen shows
 * the outstanding total; and the one screen where a merchant answers *"why did this customer's
 * points change?"* told them the feature was not installed. A false statement, not an empty one —
 * which is the same fault `GAP-191` raised the honest empty state to avoid, arriving from the
 * other side.
 *
 * THE FIX IS THE AUTHORITY, NOT A SECOND READER. `show()` asks WHICH programme is in force and
 * reads that one: the vendored column where it exists (unchanged, including its reconciliation),
 * the first-party ledger where it is the authority, and the honest "not installed" sentence only
 * when there is genuinely neither. The third state — substrate present, programme switched OFF —
 * is named in its own words, because "no points" and "no programme" are different facts.
 *
 * WHY THE RECONCILIATION IS DELIBERATELY ABSENT IN THE FIRST-PARTY BRANCH.
 * `LoyaltyReconciliation::forCustomer()` compares the LEDGER against the VENDORED COLUMN and
 * returns `UNOBSERVABLE` without it. The first-party balance IS the sum of its own log
 * (`LoyaltyProgramme::balanceFor()`), so there is nothing to reconcile and no drift to find; a
 * green "Balance matches the history" badge there would be a vacuous claim and the `UNOBSERVABLE`
 * sentence would read as a fault. The branch says what is true instead.
 *
 * `BuildsARewardedDeliveredOrder` builds the earn and the exchange reversal through the REAL
 * services, so every figure here is one the product produced: 280 earned, 160 reversed when the
 * exchange's refund difference settled, 120 left.
 */
final class MerchantCustomerLoyaltyPanelTest extends SecurityTestCase
{
    use BuildsARewardedDeliveredOrder;
    use RefreshDatabase;
    use StripsSourceComments;

    /** The vendored column, as `CustomerLoyaltyHistoryScreenTest` declares it. */
    private function giveThisSchemaTheVendoredColumn(): void
    {
        if (! Schema::hasColumn('customers', 'total_club_point')) {
            Schema::table('customers', function ($table) {
                $table->float('total_club_point', 15, 2)->default(0);
            });
        }
    }

    private function customerIn(int $storeId, string $email): int
    {
        return (int) DB::table('customers')->insertGetId([
            'first_name' => 'Nadia',
            'last_name' => 'Haddad',
            'email' => $email,
            'password' => bcrypt('x'),
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function flat(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', $html);
    }

    /** The merchant's own customer screen, as a merchant reaches it. */
    private function screenFor(object $actor, int $customerId, array $session = []): string
    {
        $response = $this->actingAs($actor)->withSession($session)->get('/customer/' . $customerId);
        $response->assertOk();

        return $this->flat((string) $response->getContent());
    }

    /**
     * THE FIGURE PRINTED UNDER A NAMED LABEL, AND NOT "THIS NUMBER IS SOMEWHERE ON THE PAGE".
     *
     * **MEASURED, AND IT COST A FALSE READING.** The first form of these cases asserted
     * `<bdi>120.00</bdi>` against the whole body — and mutation 3 of the roster, which stops the
     * controller reading the first-party balance at all, SURVIVED it: the history table's own
     * "Balance after" cell prints the same figure in the same markup, so the stat could have shown
     * "Not available" with the assertion still green. CLAUDE.md's rule, one scope out: *"an
     * assertion over a whole 7,000-line stylesheet answers 'does this string exist anywhere'"*.
     */
    private function assertFigureUnderLabel(string $label, string $figure, string $body, string $why): void
    {
        $this->assertMatchesRegularExpression(
            '/' . preg_quote($label, '/') . '.{0,200}?<bdi>[^<]*' . preg_quote($figure, '/') . '[^<]*<\/bdi>/su',
            $body,
            $why
        );
    }

    /**
     * The whole journey in one fixture: a settled exchange leaves 120 of 280 points.
     *
     * @return array{0: object, 1: int, 2: int}  the merchant, the store id, the customer id
     */
    private function aStoreWhoseShopperHoldsPointsFromRealMovements(): array
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($f, '40.00');

        $this->grantPermission($f['merchant'], 'Show Customer');

        $this->assertSame(
            120.0,
            LoyaltyProgramme::balanceFor($f['store_id'], (int) $f['shopper']->id),
            'PREMISE FAILED: the fixture did not leave 120 points, so every figure below measures '
            . 'something else.'
        );

        return [$f['merchant']->fresh(), $f['store_id'], (int) $f['shopper']->id];
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the defect itself
    |--------------------------------------------------------------------------
    */

    /**
     * THE REGRESSION CASE. The screen showed "not installed" to a store that is running the
     * programme; it now shows the balance the shopper really holds.
     */
    public function test_the_first_party_balance_is_shown_instead_of_the_not_installed_sentence(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $this->assertFalse(Schema::hasColumn('customers', 'total_club_point'),
            'premise: the VENDORED column is absent, which is the state in which the screen lied.');
        $this->assertTrue(LoyaltyProgramme::substrateAvailable(),
            'premise: the first-party programme is the authority here.');

        $body = $this->screenFor($merchant, $customerId);

        $this->assertStringNotContainsString(
            'loyalty points programme is not installed',
            $body,
            'the screen still tells a merchant running the programme that it is not installed. '
            . 'The sentence belongs to the state where there is NEITHER programme.'
        );

        $this->assertStringContainsString('Current points balance', $body);
        $this->assertFigureUnderLabel('Current points balance', '120.00', $body,
            'the balance a shopper can actually spend is not the figure under the balance label '
            . 'on the merchant\'s screen.');
    }

    /** What the balance is worth, in the shop's own currency — 120 points at 0.01. */
    public function test_the_balance_is_shown_with_what_it_is_worth(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $body = $this->screenFor($merchant, $customerId);

        $this->assertStringContainsString('What the balance is worth', $body);
        $this->assertFigureUnderLabel('What the balance is worth', '1.20', $body,
            'the money figure is not under its own label, so it could be any other figure on the '
            . 'page.');
        $this->assertStringContainsString('1.20', $body,
            '120 points at a point value of 0.01 are worth 1.20, and a merchant answering a '
            . 'refund question needs the money figure rather than the count.');

        $this->assertStringContainsString('In your shop currency.', $body,
            'the money figure is unlabelled, so a merchant whose store prices in a currency the '
            . 'figure is not formatted in cannot tell which it is.');
    }

    /**
     * THE DERIVED BALANCE IS EXPLAINED, AND THE VENDORED RECONCILIATION IS NOT SHOWN.
     *
     * Both halves matter. `LoyaltyReconciliation::forCustomer()` answers `UNOBSERVABLE` without the
     * vendored column, which the view would render as a green "matches" badge over the sentence
     * "This history cannot be checked on this store." — a contradiction, and both claims vacuous.
     */
    public function test_the_derived_balance_is_explained_rather_than_reconciled(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $body = $this->screenFor($merchant, $customerId);

        $this->assertStringContainsString('added up', $body,
            'the first-party branch must say where the balance comes from: it IS the movements, so '
            . 'it cannot drift from them.');

        $this->assertStringNotContainsString('Balance matches the history', $body,
            'the vendored reconciliation badge is being shown for a balance it did not check.');
        $this->assertStringNotContainsString('This history cannot be checked on this store', $body,
            'the UNOBSERVABLE sentence reads as a fault on a screen where there is nothing to '
            . 'observe.');
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the other two states are preserved
    |--------------------------------------------------------------------------
    */

    /**
     * THE VENDORED COLUMN STILL WINS, WITH ITS RECONCILIATION. `substrateAvailable()` is false
     * wherever it exists, so the first-party balance is 0 there and showing it would be the same
     * defect mirrored.
     */
    public function test_the_vendored_column_still_takes_precedence_and_keeps_its_reconciliation(): void
    {
        $this->giveThisSchemaTheVendoredColumn();

        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Show Customer');
        $storeId = (int) $store->id;
        $customerId = $this->customerIn($storeId, 'vendored' . uniqid() . '@example.test');

        DB::table('customers')->where('id', $customerId)->update(['total_club_point' => 77.0]);
        (new Customer)->flushCache();

        LoyaltyLedger::record(
            storeId: $storeId, customerId: $customerId, kind: LoyaltyLedger::EARN,
            delta: 77.0, balanceBefore: 0.0, balanceAfter: 77.0,
            source: 'customer-observer', orderId: 4242,
        );

        $this->assertFalse(LoyaltyProgramme::substrateAvailable(),
            'premise: the first-party programme stands down where the vendored column exists.');

        $body = $this->screenFor($merchant, $customerId);

        $this->assertFigureUnderLabel('Current points balance', '77.00', $body,
            'the vendored balance is the authority on this schema and must still be the figure '
            . 'under the balance label.');
        $this->assertStringContainsString('Balance matches the history', $body,
            'the vendored branch keeps its reconciliation: there the ledger really is an observer '
            . 'of a separate column and a drift is findable.');
        $this->assertStringNotContainsString('What the balance is worth', $body,
            'the money figure is the first-party programme\'s point value; the vendored module '
            . 'owns its own and this screen must not invent one for it.');
    }

    /**
     * WITH NEITHER PROGRAMME THE HONEST EMPTY STATE IS UNCHANGED.
     *
     * The ledger table is renamed away so `LoyaltyLedger::available()` is genuinely false — the
     * only state in which there is no loyalty capability at all. `CustomerLoyaltyHistoryScreenTest`
     * holds the same line; it is asserted here too because this change is what moved the branch.
     */
    public function test_with_neither_programme_the_screen_still_says_it_is_not_installed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Show Customer');
        $customerId = $this->customerIn((int) $store->id, 'neither' . uniqid() . '@example.test');

        Schema::rename('loyalty_point_transactions', 'loyalty_point_transactions_absent');

        try {
            $this->assertFalse(LoyaltyLedger::available(),
                'premise: the first-party substrate is really gone.');
            $this->assertFalse(LoyaltyProgramme::substrateAvailable());

            $body = $this->screenFor($merchant, $customerId);

            $this->assertStringContainsString('Loyalty points history', $body,
                'the card stays on the page so a merchant can tell the feature exists.');
            $this->assertStringContainsString('loyalty points programme is not installed', $body,
                'and it must name the reason rather than show an empty table, which would read as '
                . '"this customer never earned a point" (`GAP-191`).');
        } finally {
            Schema::rename('loyalty_point_transactions_absent', 'loyalty_point_transactions');
        }
    }

    /**
     * SWITCHED OFF IS NOT MISSING, AND IT IS NOT ZERO EITHER.
     *
     * A store that has never configured the programme has the substrate and no rule. Saying "not
     * installed" there is false (it is installed and can be switched on in two clicks) and showing
     * a bare 0.00 answers a question the merchant did not ask.
     */
    public function test_a_switched_off_programme_is_named_in_its_own_words(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Show Customer');
        $customerId = $this->customerIn((int) $store->id, 'off' . uniqid() . '@example.test');

        $this->assertTrue(LoyaltyProgramme::substrateAvailable(),
            'premise: the substrate is present.');
        $this->assertFalse(LoyaltyProgramme::forStore((int) $store->id)->rewardsAnything(),
            'premise: and this store has never switched the programme on.');

        $body = $this->screenFor($merchant, $customerId);

        $this->assertStringContainsString('switched off for this store', $body,
            'a merchant must be told the programme is off rather than that it is absent.');
        $this->assertStringNotContainsString('loyalty points programme is not installed', $body,
            'the "not installed" sentence is false on a store that can switch it on.');
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — why each movement happened
    |--------------------------------------------------------------------------
    */

    /**
     * AN EXCHANGE ADJUSTMENT AND A REFUND REVERSAL ARE TOLD APART, ON ONE ORDER.
     *
     * Both are `ADJUST` rows with a negative delta and the badge "Adjustment", so before this they
     * were the same row twice and the merchant could not answer *which* event moved the points.
     * Both are produced by the real writers: `OrderExchange::settleRefundDifference()` and
     * `OrderRefundObserver`.
     */
    public function test_an_exchange_adjustment_is_told_apart_from_a_refund_reversal(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($f, '40.00');
        $this->grantPermission($f['merchant'], 'Show Customer');

        $refund = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $f['order']->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => $f['store_id'],
        ]);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $adjustments = $this->adjustmentsOn($f['store_id'], (int) $f['order']->id);

        $this->assertCount(2, $adjustments,
            'PREMISE FAILED: the fixture did not produce one exchange adjustment and one refund '
            . 'reversal, so "told apart" has nothing to tell apart.');

        $body = $this->screenFor($f['merchant']->fresh(), (int) $f['shopper']->id);

        $this->assertStringContainsString('Adjusted for an exchange', $body,
            'the exchange adjustment is not named, so it is indistinguishable from the reversal '
            . 'below it.');
        $this->assertStringContainsString('Taken back because this order was refunded', $body,
            'and the refund reversal is not named either.');
    }

    /**
     * EACH SENTENCE IS IN THE ROW IT DESCRIBES, and this is not the same assertion as the one
     * above. *"Both sentences are on the page"* is satisfied by a view that prints them on the
     * WRONG rows — swap the two arms of the cause switch and nothing in the case above moves,
     * while the screen then tells a merchant the exchange was a refund. So the row is located by
     * the figure that identifies it (−160.00 for the exchange difference, −120.00 for what the
     * later refund could still take) and the sentence is looked for INSIDE that row.
     *
     * CLAUDE.md's own words for why the scope matters: *"an assertion over a whole 7,000-line
     * stylesheet answers 'does this string exist anywhere'"*.
     */
    public function test_each_cause_sentence_is_in_the_row_it_describes(): void
    {
        $f = $this->deliveredOrderThatPaidBothRewards();
        $this->settleTheRefundDifference($f, '40.00');
        $this->grantPermission($f['merchant'], 'Show Customer');

        $refund = OrderRefund::withoutGlobalScopes()->forceCreate([
            'order_id' => $f['order']->id,
            'refund_status' => OrderRefundController::STATE_ACCEPT,
            'refund_reason' => 'Other',
            'store_id' => $f['store_id'],
        ]);
        $refund->update(['refund_status' => OrderRefundController::STATE_REFUNDED]);

        $body = $this->screenFor($f['merchant']->fresh(), (int) $f['shopper']->id);

        preg_match_all('/<tr\b.*?<\/tr>/s', $body, $rows);

        $this->assertNotEmpty($rows[0], 'premise: the history table rendered rows at all.');

        $rowWith = function (string $figure) use ($rows): string {
            foreach ($rows[0] as $row) {
                if (str_contains($row, $figure)) {
                    return $row;
                }
            }

            $this->fail('premise: no movement row carries ' . $figure . ', so the fixture did not '
                . 'produce the two adjustments this case distinguishes.');
        };

        $this->assertStringContainsString(
            'Adjusted for an exchange',
            $rowWith('-160.00'),
            'the exchange row does not carry the exchange sentence.'
        );
        $this->assertStringNotContainsString(
            'Taken back because this order was refunded',
            $rowWith('-160.00'),
            'the exchange row is labelled as a refund, which is the swap a page-wide assertion '
            . 'cannot see.'
        );
        $this->assertStringContainsString(
            'Taken back because this order was refunded',
            $rowWith('-120.00'),
            'the refund row does not carry the refund sentence.'
        );
        $this->assertStringNotContainsString(
            'Adjusted for an exchange',
            $rowWith('-120.00'),
            'the refund row is labelled as an exchange.'
        );
    }

    /**
     * THE CAUSE MAP IS KEYED ON WHAT THE WRITERS REALLY WRITE.
     *
     * The `reason` column is machine English and is never printed; the screen translates it. So the
     * map is only true while the producers still write those words, and nothing else checks that —
     * a lane rewording `'This order was refunded'` in `OrderRefundObserver` would silently drop
     * every refunded row back to a bare "Adjustment". Sources are read with COMMENTS STRIPPED:
     * CLAUDE.md records eight censuses satisfied by prose about the thing they measure, and this
     * file's own docblock quotes two of these literals.
     */
    public function test_premise_the_cause_map_names_the_reasons_the_real_writers_write(): void
    {
        $refundObserver = $this->sourceWithoutComments('app/Observers/OrderRefundObserver.php');
        $orderObserver = $this->sourceWithoutComments('app/Observers/OrderObserver.php');

        $this->assertStringContainsString("'This order was refunded'", $refundObserver);
        $this->assertStringContainsString("'This order was cancelled'", $orderObserver);
        $this->assertStringContainsString("'This order was returned'", $orderObserver);
        $this->assertStringContainsString("'The payment for this order is no longer settled'", $orderObserver);

        $this->assertSame(LoyaltyProgramme::CAUSE_REFUNDED,
            LoyaltyProgramme::movementCause('This order was refunded'));
        $this->assertSame(LoyaltyProgramme::CAUSE_CANCELLED,
            LoyaltyProgramme::movementCause('This order was cancelled'));
        $this->assertSame(LoyaltyProgramme::CAUSE_RETURNED,
            LoyaltyProgramme::movementCause('This order was returned'));
        $this->assertSame(LoyaltyProgramme::CAUSE_UNSETTLED,
            LoyaltyProgramme::movementCause('The payment for this order is no longer settled'));
        $this->assertSame(LoyaltyProgramme::CAUSE_EXCHANGE,
            LoyaltyProgramme::movementCause(LoyaltyProgramme::exchangeReason(7)));
        $this->assertSame(LoyaltyProgramme::CAUSE_OTHER,
            LoyaltyProgramme::movementCause('Something a later writer invented'));
        $this->assertSame(LoyaltyProgramme::CAUSE_OTHER, LoyaltyProgramme::movementCause(null));
    }

    /**
     * THE SHORTFALL SUFFIX DOES NOT HIDE THE CAUSE. `takeBack()` appends
     * " (short by N points already spent)" when the balance could not cover the reversal, so a
     * cause map keyed on equality would answer "other" on exactly the rows a merchant is most
     * likely to be asked about.
     */
    public function test_a_shortfall_note_does_not_lose_the_cause(): void
    {
        $this->assertSame(
            LoyaltyProgramme::CAUSE_REFUNDED,
            LoyaltyProgramme::movementCause('This order was refunded (short by 40.00 points already spent)')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the door, the tenant and the navigation
    |--------------------------------------------------------------------------
    */

    /** No `Show Customer`, no screen — the balance does not widen the door. */
    public function test_a_merchant_without_the_permission_sees_no_balance(): void
    {
        [, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $stranger = $this->makeMerchant(['current_store' => $storeId]);

        $response = $this->actingAs($stranger)->get('/customer/' . $customerId);

        $response->assertRedirect();
        $this->assertStringNotContainsString(
            '120.00',
            (string) $response->getContent(),
            'a user without `Show Customer` was shown a balance.'
        );
    }

    /**
     * THE BALANCE IS THE CUSTOMER'S OWN STORE'S, NOT `getCurrentStore()`'s.
     *
     * F169's lesson applied to the new figure: the helper hands an operator with no `current_store`
     * the hardcoded literal 1, and the operator branch deliberately skips the customer-store check,
     * so a `getCurrentStore()` predicate would print store 1's total on a store-N customer's page.
     * The second store's id is deliberately not 1, so the mutant has somewhere wrong to land.
     */
    public function test_the_operator_sees_the_customers_own_stores_balance(): void
    {
        $this->makeTenant();
        [$merchant, $store] = $this->makeTenant();
        $storeId = (int) $store->id;

        $this->assertNotSame(1, $storeId, 'premise: two different numbers.');

        $customerId = $this->customerIn($storeId, 'optr' . uniqid() . '@example.test');

        LoyaltyProgramme::saveFor($storeId, (int) $merchant->id, true, 1.0, 0.01, 100, 50, 90);
        LoyaltyLedger::record(
            storeId: $storeId, customerId: $customerId, kind: LoyaltyLedger::EARN,
            delta: 311.0, balanceBefore: 0.0, balanceAfter: 311.0,
            source: LoyaltyProgramme::SOURCE, orderId: 1111,
        );

        /* The SAME customer id in store 1 — where `getCurrentStore()` would point. */
        LoyaltyLedger::record(
            storeId: 1, customerId: $customerId, kind: LoyaltyLedger::EARN,
            delta: 55.0, balanceBefore: 0.0, balanceAfter: 55.0,
            source: LoyaltyProgramme::SOURCE, orderId: 9999,
        );

        $operator = $this->makePlatformAdmin(['current_store' => null]);
        $this->actingAs($operator);
        $this->assertSame(1, (int) getCurrentStore(),
            'premise: the operator really resolves to the literal 1, so the absence below is the '
            . 'predicate and not a helper that answered null.');

        $body = $this->screenFor($operator, $customerId);

        $this->assertFigureUnderLabel('Current points balance', '311.00', $body,
            'the customer\'s own store\'s balance is not the figure shown under the balance label.');
        $this->assertStringNotContainsString('<bdi>55.00</bdi>', $body,
            'store 1\'s balance was printed on a store-' . $storeId . ' customer\'s page.');
        $this->assertStringNotContainsString('<bdi>366.00</bdi>', $body,
            'both stores\' movements were summed into one balance, which is a figure that belongs '
            . 'to nobody.');
    }

    /**
     * THE WAY OUT OF THE SCREEN IS OFFERED ONLY TO SOMEBODY WHO MAY TAKE IT.
     *
     * `marketing.loyalty.index` is gated by `MarketingScreenAccess::refusal()` on `Manage Loyalty`,
     * so a link shown without it sends a merchant to a redirect and a "Permission denied." flash —
     * the product telling them to go somewhere it will refuse them.
     */
    public function test_the_loyalty_settings_link_follows_the_permission_that_guards_it(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $this->assertStringNotContainsString('marketing/loyalty', $this->screenFor($merchant, $customerId),
            'a merchant who may not manage the programme was offered a link into it.');

        $this->grantPermission($merchant, 'Manage Loyalty');

        $this->assertStringContainsString('marketing/loyalty',
            $this->screenFor($merchant->fresh(), $customerId),
            'a merchant who MAY manage the programme is left with no way to reach it from the '
            . 'screen that raised the question.');
    }

    /*
    |--------------------------------------------------------------------------
    | 5 — both languages, both directions
    |--------------------------------------------------------------------------
    */

    /**
     * THE NEW SENTENCES RENDER IN ARABIC. A missing catalogue entry returns the ENGLISH string with
     * no error and no log line, so only an assertion on Arabic words catches it.
     */
    public function test_the_new_sentences_render_in_arabic(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        $body = $this->screenFor($merchant, $customerId, ['LANGUAGE' => 'ar']);

        $this->assertStringContainsString('قيمة', $body,
            'the worth label did not translate.');
        $this->assertStringContainsString('تعديل بسبب استبدال', $body,
            'the exchange cause did not translate.');
        $this->assertStringNotContainsString('What the balance is worth', $body,
            'the Arabic page is rendering the English string, which is what a missing catalogue '
            . 'entry looks like: HTTP 200, right direction, English words.');
    }

    /**
     * RIGHT-TO-LEFT, AND THE MONEY FIGURE BIDI-ISOLATED.
     *
     * Direction is the per-store `SITE_RTL` flag and NOT the locale — `DocumentDirection` states
     * the asymmetry — so this sets the flag rather than the language.
     */
    public function test_the_money_figure_is_bidi_isolated_in_a_right_to_left_store(): void
    {
        [$merchant, $storeId, $customerId] = $this->aStoreWhoseShopperHoldsPointsFromRealMovements();

        DB::table('settings')->updateOrInsert(
            ['name' => 'SITE_RTL', 'store_id' => $storeId],
            ['value' => 'on', 'created_by' => $merchant->id, 'updated_at' => now(), 'created_at' => now()]
        );
        \Illuminate\Support\Facades\Cache::flush();

        $body = $this->screenFor($merchant->fresh(), $customerId);

        $this->assertStringContainsString('dir="rtl"', $body,
            'premise: the page really is laid out right to left, so the isolation below is '
            . 'measured where it matters.');

        $this->assertMatchesRegularExpression(
            '/<bdi>[^<]*1\.20[^<]*<\/bdi>/u',
            $body,
            'the money figure is not inside a <bdi>. In an RTL paragraph an unisolated currency '
            . 'run renders with the symbol at the wrong end.'
        );
    }
}
