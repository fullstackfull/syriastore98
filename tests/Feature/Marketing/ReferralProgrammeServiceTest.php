<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Support\Referrals\ReferralProgramme;
use App\Support\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `MKT-005` — THE REFERRAL JOURNEY'S SERVICE: ISSUING A CODE, RESOLVING ONE, AND TOTALLING WHAT
 * HAPPENED.
 * =================================================================================================
 *
 * {@see ReferralRewards} is the money and is already pinned by six files. This is the journey around
 * it, which did not exist: a shopper had no way to see their own link, attribution at registration
 * was taken from request input with no store predicate, and a merchant had no view of the programme
 * at all.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY CASE HERE IS A TENANCY CASE, AND THE REASON IS COUNTER-INTUITIVE ENOUGH TO STATE
 * -------------------------------------------------------------------------------------------------
 *
 * `Customer` IS in `config/tenancy.php`'s `scoped_models`, which is exactly why the cross-tenant
 * reads this service replaces looked safe to everyone who read them. But
 * `StoreScope::resolveTenant()` reads the DEFAULT guard -- `web` -- and a storefront request has
 * nobody in it, so the scope resolves no tenant and `null_tenant => 'open'` adds **no predicate at
 * all**. A six-digit code matched across every tenant on the platform.
 *
 * SO THE CROSS-TENANT CASES HERE RUN WITH NO `web` SESSION, which is the storefront's real
 * condition. A case driven under an authenticated merchant would be narrowed by the scope and would
 * pass against the unfixed code -- failure mode 1 in the project skill's list, and the one that
 * makes a tenancy test worthless. `test_premise_the_global_scope_adds_no_predicate_here` asserts
 * that premise directly, so if the scope's behaviour ever changes this file says so rather than
 * quietly measuring something else.
 *
 * AND THE ASSERTIONS READ THROUGH `withoutGlobalScopes()` for the same reason in reverse: a plain
 * `Customer::find()` answers against whichever tenant happens to be resolved, so an "it is not
 * there" assertion passes whether or not the fix works. CLAUDE.md records a real false reading of
 * exactly that shape.
 */
final class ReferralProgrammeServiceTest extends TestCase
{
    use RefreshDatabase;

    private const STORE = 7731;

    private const OTHER_STORE = 7732;

    private int $nextOrderId = 7700;

    /** Eloquent, because `Customer` is `Cachable` and a raw insert leaves later reads stale. */
    private function customer(int $storeId, int $code = 0, int $usedCode = 0, float $balance = 0.0): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'email' => 'ref-' . uniqid('', true) . '@example.test',
            'password' => 'x',
            'store_id' => $storeId,
            'created_by' => 1,
            'status' => 1,
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => $balance,
        ]);
    }

    private function rule(int $storeId, float $percentage, int $enabled = 1, float $minimumPayout = 0.0): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => $minimumPayout,
            'is_enable' => $enabled,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One ledger row, exactly as `ReferralRewards::grant()` writes it. */
    private function reward(int $storeId, int $code, float $finalPrice, float $rate): int
    {
        $id = ++$this->nextOrderId;

        DB::table('affiliate_transactions')->insert([
            'company_id' => 1,
            'order_id' => $id,
            'product_order_id' => $id,
            'final_price' => $finalPrice,
            'commission' => $rate,
            'affiliate_code' => $code,
            'store_id' => $storeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function freshCode(int $storeId): int
    {
        return (int) Customer::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->orderByDesc('id')
            ->value('affiliate_code');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises — every case below passes vacuously if any of these is false
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_substrate_and_the_columns_are_present(): void
    {
        foreach (['affiliate_settings', 'affiliate_transactions'] as $table) {
            $this->assertTrue(Schema::hasTable($table),
                "[{$table}] is absent, so ReferralRewards::available() is false and every figure "
                . 'below is 0.0 whatever the logic does');
        }

        foreach (['affiliate_code', 'used_affiliate_code', 'commission_amount'] as $column) {
            $this->assertTrue(Schema::hasColumn('customers', $column),
                "customers.{$column} is absent");
        }

        $this->assertTrue(ReferralRewards::available());
    }

    public function test_premise_the_global_scope_adds_no_predicate_here(): void
    {
        /*
         * THE WHOLE FILE'S CROSS-TENANT CASES REST ON THIS. With no `web` session the scope resolves
         * no tenant, and `null_tenant => 'open'` means it adds nothing -- so a bare
         * `Customer::where('affiliate_code', ...)` really does reach every tenant, and the fixed
         * code's explicit predicate is doing the isolating rather than the scope.
         */
        $this->assertNull(auth('web')->user(), 'a web session would narrow these reads by accident');

        $this->customer(self::STORE, 100111);
        $this->customer(self::OTHER_STORE, 100222);

        $this->assertSame(2, Customer::where('affiliate_code', '>', 0)->count(),
            'the StoreScope is adding a predicate, so the cross-tenant cases below would pass '
            . 'against the unfixed code and prove nothing');
    }

    public function test_premise_the_registration_route_exists_and_takes_the_code_in_its_path(): void
    {
        $this->assertTrue(Route::has('customer.register'));

        $route = Route::getRoutes()->getByName('customer.register');

        $this->assertSame(['storeSlug', 'ref_id'], $route->parameterNames(),
            'linkFor() names these two parameters; if the route renames one, Laravel appends the '
            . 'unknown name as a query string and the generated link silently loses the code');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * enabledFor — the substrate AND the rule
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_store_with_no_rule_has_no_programme(): void
    {
        $this->assertFalse(ReferralProgramme::enabledFor(self::STORE),
            'the shipped state rewards nobody, so no shopper may be shown a referral link');
    }

    public function test_a_store_whose_rule_is_switched_off_has_no_programme(): void
    {
        $this->rule(self::STORE, 10.0, enabled: 0);

        $this->assertFalse(ReferralProgramme::enabledFor(self::STORE));
    }

    public function test_a_store_whose_rule_rewards_nothing_has_no_programme(): void
    {
        $this->rule(self::STORE, 0.0);

        $this->assertFalse(ReferralProgramme::enabledFor(self::STORE),
            'a 0% rule is an invitation to work for nothing; the link must not be offered');
    }

    public function test_a_store_with_an_enabled_positive_rule_has_a_programme(): void
    {
        $this->rule(self::STORE, 7.5);

        $this->assertTrue(ReferralProgramme::enabledFor(self::STORE));
        $this->assertFalse(ReferralProgramme::enabledFor(self::OTHER_STORE),
            'one store enabling its programme must not enable another store\'s');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Issuing a code
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_shopper_with_no_code_is_issued_one_on_demand(): void
    {
        $this->rule(self::STORE, 10.0);
        $shopper = $this->customer(self::STORE);

        $code = ReferralProgramme::codeFor(self::STORE, (int) $shopper->id);

        $this->assertNotNull($code, 'a shopper of a store with a live programme must get a code');
        $this->assertGreaterThanOrEqual(100000, $code);
        $this->assertLessThanOrEqual(999999, $code);

        $this->assertSame($code, $this->freshCode(self::STORE),
            'the code must be persisted, and through Eloquent -- a raw write would leave this read '
            . 'serving the pre-write row');
    }

    public function test_issuing_is_idempotent_and_never_replaces_a_code_a_shopper_has_shared(): void
    {
        $this->rule(self::STORE, 10.0);
        $shopper = $this->customer(self::STORE, 123456);

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(123456, ReferralProgramme::codeFor(self::STORE, (int) $shopper->id),
                'a link shared a year ago must still work; re-issuing would break every copy of it');
        }
    }

    public function test_no_code_is_issued_where_the_programme_cannot_pay(): void
    {
        $shopper = $this->customer(self::STORE);

        $this->assertNull(ReferralProgramme::codeFor(self::STORE, (int) $shopper->id));

        $this->assertSame(0, (int) $shopper->fresh()->affiliate_code,
            'nothing may be written for a programme that rewards nobody');
    }

    public function test_the_uniqueness_check_states_the_store(): void
    {
        /*
         * POLICY DECISION 2, AND THE HONEST INSTRUMENT FOR IT IS THE QUERY AND NOT AN OUTCOME.
         *
         * The existing issuer asked `Customer::where('affiliate_code', $code)->exists()` with no
         * store predicate, so under a resolved tenant it was a per-store check and under none a
         * global one -- whichever the request happened to make it.
         *
         * WHY NOT MEASURE THE OUTCOME. The first draft of this case seeded one taken code and
         * asserted the issued one differed, with a comment claiming the space had been exhausted.
         * It had not: a six-digit space cannot be exhausted in a test, so that assertion passes with
         * probability 0.999999 against code with NO uniqueness check at all and against code
         * checking the whole platform. It measured nothing and read as though it measured the
         * policy -- failure mode 2 in the project skill's list, written by the person who had just
         * quoted it.
         *
         * SO THE PREDICATE ITSELF IS READ, off the query log, which discriminates exactly: a check
         * naming no store cannot produce a statement naming one.
         */
        $this->rule(self::STORE, 10.0);

        $shopper = $this->customer(self::STORE);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $code = ReferralProgramme::codeFor(self::STORE, (int) $shopper->id);

        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($code);

        $existence = array_values(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'affiliate_code')
            && str_contains(strtolower($q['query']), 'exists')));

        $this->assertNotSame([], $existence,
            'no existence check was issued at all, so a code could be issued twice in one store');

        foreach ($existence as $query) {
            $this->assertStringContainsString('store_id', $query['query'],
                'the uniqueness check must state the store: ' . $query['query']);

            $this->assertContains(self::STORE, array_map('intval', $query['bindings']),
                'and the store it states must be the one asked for, not whichever tenant resolved');
        }
    }

    public function test_a_code_held_by_another_stores_shopper_is_not_treated_as_taken(): void
    {
        /*
         * THE OTHER HALF OF POLICY DECISION 2, and this one IS measurable as an outcome, because the
         * issuer is handed a shopper who already holds the code: nothing is random.
         */
        $this->rule(self::STORE, 10.0);
        $this->customer(self::OTHER_STORE, 100001);

        $mine = $this->customer(self::STORE, 100001);

        $this->assertSame(100001, ReferralProgramme::codeFor(self::STORE, (int) $mine->id),
            'a code this store\'s own shopper already holds is theirs, whatever another store holds');

        $this->assertSame(2, Customer::withoutGlobalScopes()->where('affiliate_code', 100001)->count(),
            'the same number in two stores is legitimate: every read of a code states its store');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Resolving an inbound code — the attacker-controlled value
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_code_belonging_to_another_stores_shopper_names_nobody_here(): void
    {
        $theirs = $this->customer(self::OTHER_STORE, 100333);

        $this->assertNull(ReferralProgramme::resolveReferrer(self::STORE, 100333),
            'THE DEFECT: another merchant\'s shopper was resolved as this shopper\'s referrer, '
            . 'permanently, where the grant-time predicate can never pay it');

        $this->assertSame(ReferralProgramme::NO_CODE,
            ReferralProgramme::attributionFor(self::STORE, '100333'),
            'and an unresolvable code must be DROPPED rather than stored as typed: an attribution '
            . 'that can never pay shows in no report while two people believe a referral happened');

        // The control: the same code in the right store does resolve, so the refusal above is the
        // predicate and not a broken read.
        $this->assertSame(100333, (int) ReferralProgramme::resolveReferrer(self::OTHER_STORE, 100333)?->affiliate_code);
        $this->assertSame((int) $theirs->id, (int) ReferralProgramme::resolveReferrer(self::OTHER_STORE, 100333)?->id);
    }

    public function test_a_code_that_names_nobody_is_dropped(): void
    {
        $this->assertSame(0, ReferralProgramme::attributionFor(self::STORE, 999999));
        $this->assertNull(ReferralProgramme::resolveReferrer(self::STORE, 999999));
    }

    public function test_a_shopper_cannot_refer_themselves(): void
    {
        $shopper = $this->customer(self::STORE, 100444);

        $this->assertNull(
            ReferralProgramme::resolveReferrer(self::STORE, 100444, (int) $shopper->id),
            'policy decision 4: refused at attribution time as well as at grant time, so the record '
            . 'never claims a referral that will never pay'
        );

        // The control: somebody ELSE presenting the same code resolves normally.
        $this->assertNotNull(ReferralProgramme::resolveReferrer(self::STORE, 100444, 999999));
    }

    /** @dataProvider junkCodes */
    public function test_request_shaped_junk_is_refused(mixed $raw): void
    {
        $this->customer(self::STORE, 100555);

        $this->assertSame(0, ReferralProgramme::attributionFor(self::STORE, $raw),
            'FILTER_VALIDATE_INT and a range check, not is_numeric -- which accepts 1e3 and " 12"');
    }

    public static function junkCodes(): array
    {
        return [
            'an empty string' => [''],
            'a word' => ['abc'],
            'scientific notation for a real code' => ['1.00555e5'],
            'a hex literal' => ['0x1886B'],
            'below the range' => ['99999'],
            'above the range' => ['1000000'],
            'negative' => ['-100555'],
            'a float' => ['100555.5'],
            'an array' => [['100555']],
            'null' => [null],
            'a boolean' => [true],
            'sql' => ["100555 OR 1=1"],
        ];
    }

    public function test_a_code_with_surrounding_whitespace_is_accepted(): void
    {
        /*
         * THE OTHER DIRECTION, and it matters because a link pasted into a chat application arrives
         * with whitespace often enough that refusing it would lose real referrals. `trim()` then
         * `FILTER_VALIDATE_INT` is strict about the CONTENT and forgiving about the edges.
         */
        $this->customer(self::STORE, 100666);

        $this->assertSame(100666, ReferralProgramme::attributionFor(self::STORE, " 100666\n"));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The link
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_link_carries_the_store_and_the_code_in_its_path(): void
    {
        $link = ReferralProgramme::linkFor('a-shop', 100777);

        $this->assertStringEndsWith('/a-shop/register/100777', $link,
            'THE FIRST DRAFT NAMED PARAMETERS THE ROUTE DOES NOT HAVE (`slug`, `ref`), so Laravel '
            . 'appended both as a query string to a URL with no store segment: /register?slug=... '
            . 'Every referral link would have been dead while linkFor() returned a plausible string');

        $this->assertStringNotContainsString('?', $link);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What a shopper's panel totals
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_shoppers_results_count_only_their_own_referrals_in_their_own_store(): void
    {
        $this->rule(self::STORE, 10.0);
        $this->rule(self::OTHER_STORE, 10.0);

        /*
         * THE REFERRER'S OWN ROW CARRIES THEIR OWN CODE, which is a LEGACY STATE and not a
         * contrivance: `attributionFor()` refuses self-referral, but the write it replaced was
         * `$customer->used_affiliate_code = $request->ref_code ?? ''` with no self check at all, so
         * a shopper who followed their own link before this slice has exactly this row. Without it
         * the self-exclusion in `resultsFor()` is unmeasured -- the first version of this case
         * omitted it and the mutation that deletes that exclusion SURVIVED.
         */
        $referrer = $this->customer(self::STORE, 100888, usedCode: 100888, balance: 12.34);

        // Two friends of theirs, one friend of nobody, and one friend of a same-coded shopper in
        // ANOTHER store -- which is the reading the unscoped query would have counted.
        $this->customer(self::STORE, usedCode: 100888);
        $this->customer(self::STORE, usedCode: 100888);
        $this->customer(self::STORE);
        $this->customer(self::OTHER_STORE, usedCode: 100888);

        $this->reward(self::STORE, 100888, 100.0, 10.0);
        $this->reward(self::STORE, 100888, 19.99, 7.5);
        $this->reward(self::OTHER_STORE, 100888, 1000.0, 10.0);
        $this->reward(self::STORE, 100999, 500.0, 10.0);

        $results = ReferralProgramme::resultsFor(self::STORE, (int) $referrer->id);

        $this->assertSame(2, $results['signed_up'],
            'only friends in this store, and never themselves -- the referrer\'s own row carries '
            . 'their own code here, which is the legacy state the old self-check-free write left');
        $this->assertSame(2, $results['rewarded'], 'only rewards of this store on this code');

        // 10% of 100.00 = 10.00; 7.5% of 19.99 = 1.49985 -> 1.50. Totalled through commissionOn().
        $this->assertSame(11.5, $results['earned']);

        $this->assertSame(12.34, $results['balance'],
            'the balance is the withdrawable figure and is shown separately, so a shopper whose '
            . 'payout was approved does not read the programme as having stopped working');
    }

    public function test_a_shopper_with_no_code_has_no_results(): void
    {
        $this->rule(self::STORE, 10.0);
        $shopper = $this->customer(self::STORE);

        $this->assertSame(
            ['signed_up' => 0, 'rewarded' => 0, 'earned' => 0.0, 'balance' => 0.0],
            ReferralProgramme::resultsFor(self::STORE, (int) $shopper->id)
        );
    }

    public function test_a_shopper_of_another_store_cannot_be_read_through_this_store(): void
    {
        $this->rule(self::STORE, 10.0);
        $this->rule(self::OTHER_STORE, 10.0);

        $theirs = $this->customer(self::OTHER_STORE, 100111, balance: 500.0);

        $results = ReferralProgramme::resultsFor(self::STORE, (int) $theirs->id);

        $this->assertSame(0.0, $results['balance'],
            'the customer id is a method argument and the store is stated beside it; a shopper of '
            . 'another store resolves to nobody here');
        $this->assertSame(0, $results['signed_up']);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What a merchant's screen totals
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_merchant_summary_reports_the_rule_and_nothing_else_when_nothing_has_happened(): void
    {
        $this->rule(self::STORE, 7.5, minimumPayout: 50.0);

        $summary = ReferralProgramme::summaryFor(self::STORE);

        $this->assertTrue($summary['enabled']);
        $this->assertSame(7.5, $summary['percentage']);
        $this->assertSame(50.0, $summary['minimum_payout']);
        $this->assertSame(0, $summary['referrers']);
        $this->assertSame(0, $summary['referred']);
        $this->assertSame(0, $summary['rewards']);
        $this->assertSame(0.0, $summary['granted']);
        $this->assertSame(0, $summary['reversals']);
        $this->assertFalse($summary['granted_is_partial']);
        $this->assertTrue($summary['substrate']);
    }

    public function test_the_merchant_summary_is_off_and_says_so_when_there_is_no_rule(): void
    {
        $summary = ReferralProgramme::summaryFor(self::STORE);

        $this->assertFalse($summary['enabled'],
            'a merchant reading zeros must be able to tell "nobody has referred anybody" from '
            . '"this is switched off"');
        $this->assertNull($summary['percentage']);
        $this->assertTrue($summary['substrate'], 'the feature is installed; the rule is not set');
    }

    public function test_the_merchant_summary_counts_and_totals_only_its_own_store(): void
    {
        $this->rule(self::STORE, 10.0);
        $this->rule(self::OTHER_STORE, 10.0);

        $this->customer(self::STORE, 101001);
        $this->customer(self::STORE, 101002, usedCode: 101001);
        $this->customer(self::STORE, usedCode: 101001);
        $this->customer(self::OTHER_STORE, 101003, usedCode: 101001);

        $this->reward(self::STORE, 101001, 100.0, 10.0);
        $this->reward(self::STORE, 101001, 19.99, 7.5);
        $this->reward(self::OTHER_STORE, 101003, 9999.0, 10.0);

        $summary = ReferralProgramme::summaryFor(self::STORE);

        $this->assertSame(2, $summary['referrers'], 'customers of THIS store holding a link');
        $this->assertSame(2, $summary['referred'], 'customers of THIS store who arrived through one');
        $this->assertSame(2, $summary['rewards']);
        $this->assertSame(11.5, $summary['granted'],
            'recomputed from the ledger\'s own two columns through commissionOn(), because the '
            . 'table carries no amount column at all');

        // And the other store's own reading is its own.
        $this->assertSame(1, ReferralProgramme::summaryFor(self::OTHER_STORE)['rewards']);
    }

    public function test_a_reversal_is_counted_for_the_right_store_only(): void
    {
        $this->rule(self::STORE, 10.0);

        DB::table('audit_logs')->insert([
            ['action' => ReferralRewards::REVERSED, 'store_id' => self::STORE, 'created_at' => now(), 'updated_at' => now()],
            ['action' => ReferralRewards::REVERSED, 'store_id' => self::STORE, 'created_at' => now(), 'updated_at' => now()],
            ['action' => ReferralRewards::REVERSED, 'store_id' => self::OTHER_STORE, 'created_at' => now(), 'updated_at' => now()],
            ['action' => ReferralRewards::GRANTED, 'store_id' => self::STORE, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->assertSame(2, ReferralProgramme::reversalCountFor(self::STORE));
        $this->assertSame(1, ReferralProgramme::reversalCountFor(self::OTHER_STORE));
        $this->assertSame(2, ReferralProgramme::summaryFor(self::STORE)['reversals']);
    }

    public function test_the_recent_rewards_list_is_newest_first_and_never_leaves_the_store(): void
    {
        $this->rule(self::STORE, 10.0);

        $first = $this->reward(self::STORE, 101111, 10.0, 10.0);
        $second = $this->reward(self::STORE, 101111, 20.0, 10.0);
        $this->reward(self::OTHER_STORE, 101111, 30.0, 10.0);

        $rows = ReferralProgramme::recentRewards(self::STORE, 20);

        $this->assertCount(2, $rows);
        $this->assertSame($second, (int) $rows[0]->order_id, 'newest first');
        $this->assertSame($first, (int) $rows[1]->order_id);

        foreach ($rows as $row) {
            $this->assertSame(self::STORE, (int) $row->store_id);
        }
    }

    public function test_the_recent_rewards_limit_is_bounded_in_both_directions(): void
    {
        $this->rule(self::STORE, 10.0);

        for ($i = 0; $i < 3; $i++) {
            $this->reward(self::STORE, 101222, 10.0, 10.0);
        }

        $this->assertCount(1, ReferralProgramme::recentRewards(self::STORE, 0),
            'a zero or negative limit must not become an unbounded read');
        $this->assertCount(3, ReferralProgramme::recentRewards(self::STORE, 100000),
            'and an absurd limit is clamped rather than honoured');
    }

    public function test_an_absent_store_answers_nothing_rather_than_the_whole_platform(): void
    {
        $this->rule(self::STORE, 10.0);
        $this->customer(self::STORE, 101333);
        $this->reward(self::STORE, 101333, 100.0, 10.0);

        foreach ([0, -1] as $storeId) {
            $this->assertFalse(ReferralProgramme::enabledFor($storeId));
            $this->assertNull(ReferralProgramme::codeFor($storeId, 1));
            $this->assertSame(0, ReferralProgramme::attributionFor($storeId, 101333));
            $this->assertSame([], ReferralProgramme::recentRewards($storeId));
            $this->assertSame(0, ReferralProgramme::reversalCountFor($storeId));
            $this->assertSame(0, ReferralProgramme::summaryFor($storeId)['rewards'],
                'a missing tenant must answer nothing; `null_tenant => open` means the scope will '
                . 'not do it for us');
        }
    }
}
