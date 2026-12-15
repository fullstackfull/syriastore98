<?php

namespace Tests\Feature\Merchant;

use App\DataTables\CustomerDataTable;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderBillingDetail;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Customers\CustomerListFilter;
use App\Support\Money\CurrencySymbol;
use App\Support\Money\OrderCurrencyStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-04`/`P05-08` — THE AVERAGE ORDER VALUE IS DEFINED, AND BOTH SURFACES ATTRIBUTE ITS ORDERS
 * THE SAME WAY.
 * =================================================================================================
 *
 * THREE DECISIONS, taken under this lane's authority, each of which `PHASE-05-METRIC-DEFINITIONS.md`
 * §15.4 previously recorded as an OPEN question or a KNOWN LIMIT rather than an answer. §15.4 said
 * of its four limits that *"none of which is changed here"*; all four are changed here, and §15.4
 * now states the answers instead of the questions.
 *
 *   D-L-AOV-1  ATTRIBUTION IS ONE RULE: `Customer::ownStoreOrders()`, on the web AND on the admin
 *              API. The API's two sites summed and counted on `customer_id` + `store_id` with no
 *              fallback, so a customer whose orders carry no `customer_id` -- the ordinary state of
 *              someone who checked out as a guest -- read a real figure on the web panel and `0`
 *              on the phone, FOR THE SAME PERSON, with the API's own `ledger` block beside it
 *              reporting money for orders its `orders` key said did not exist. The rule that serves
 *              the merchant is the one that finds the orders: a registered shopper's earlier guest
 *              orders are genuinely theirs, and the e-mail fallback is already guarded against the
 *              blank-address trap (`Customer::ownStoreOrders()`, GAP-156).
 *
 *   D-L-AOV-2  AN UNDEFINED AVERAGE IS `null` AND RENDERS "Not available", NEVER `0`. A customer
 *              with no orders has no average; printing `0.00` in a column a merchant SORTS and
 *              SEGMENTS on states that their average order is worthless. §15's ledger figures
 *              already send `null` for exactly this reason and the grid already prints
 *              "Not available" for them, so this makes one screen self-consistent rather than
 *              introducing a convention. The API keeps `aov` a formatted string -- a `null` where
 *              the shipped Flutter app expects a string is a parse failure, not a better figure --
 *              and carries `aov_available` plus `aov_note` beside it so the app can print the same
 *              words the web does.
 *
 *   D-L-AOV-3  THE MONEY IS DENOMINATED, BY THE RULE THIS PROJECT HAS NOW SETTLED FOUR TIMES
 *              (`P5-R7-C`, `ANA-TOP`, `P5-R7-A`, `P05-05`): count the store's own currency, fold in
 *              orders that recorded none and say so, list what was earned in other currencies and
 *              never add or convert it. `A COUNT IS NOT DENOMINATED`, so the order count keeps
 *              every order; the AVERAGE divides by the count of the orders whose money is in the
 *              numerator, so the quotient's two halves share one predicate.
 *
 * WHAT THIS FILE ASSERTS. Every figure below is hand-computed from a stated fixture, both surfaces
 * are driven for every case, and each case names the wrong answer the old code gave -- because an
 * assertion that only states the right answer cannot tell a reader whether it is testing the fix or
 * the fixture.
 */
class CustomerAverageOrderValueTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->merchant = $merchant;
        $this->store = $store;

        $this->grantPermission($this->merchant, 'Manage Customer');
        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->merchant = User::find($this->merchant->id);

        Cache::forget('admin_details');

        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);
    }

    // =============================================================================================
    //  PREMISE
    // =============================================================================================

    public function test_premise_the_store_is_configured_in_one_currency(): void
    {
        $this->assertSame('USD', CurrencySymbol::code(
            (string) OrderCurrencyStamp::configuredCodeFor((int) $this->store->id)
        ), 'PREMISE: every denomination assertion below is about a store configured in USD');
    }

    // =============================================================================================
    //  D-L-AOV-2 — an undefined average is not zero
    // =============================================================================================

    public function test_a_customer_with_no_orders_has_no_average_rather_than_an_average_of_zero(): void
    {
        $customer = $this->customerIn('nobody@example.test');

        $this->assertSame(0, $customer->Ordercount(), 'premise: this customer has no orders');
        $this->assertNull($customer->aov(),
            'a customer with no orders was given an average of 0.00. There is no average of no '
            . 'orders, and `0.00` in a column a merchant sorts on says their orders are worthless');
    }

    public function test_the_grid_prints_not_available_rather_than_zero_for_a_customer_with_no_orders(): void
    {
        $this->customerIn('nobody@example.test');

        $this->assertSame(__('Not available'), $this->gridAov('nobody@example.test'),
            "the AOV cell still prints `0` for a customer with no orders, while the two ledger "
            . 'columns on the same row print "Not available" for the same absence');
    }

    public function test_a_customer_whose_orders_really_sum_to_zero_is_not_the_same_as_one_with_none(): void
    {
        $zero = $this->customerIn('zero@example.test');
        $this->orderFor($zero, 'USD', 0.00);

        $this->assertSame(1, $zero->fresh()->Ordercount(), 'premise: one order, worth 0.00');
        $this->assertSame(0.0, $zero->fresh()->aov(),
            "a customer with one 0.00 order answered the same as one with no orders at all. The "
            . 'old guard was `if (total_spend() && Ordercount())` -- truthiness, so a real 0.00 '
            . 'average was indistinguishable from an absent one');
    }

    // =============================================================================================
    //  D-L-AOV-3 — denomination, and the count that is deliberately not denominated
    // =============================================================================================

    public function test_the_average_counts_only_the_store_currency(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'EUR', 500.00);

        $customer = $customer->fresh();

        $this->assertEquals(100.00, (float) $customer->total_spend(),
            'the order value added 500 EUR to 100 USD and answered 600 -- a figure in no currency');
        $this->assertSame(100.0, $customer->aov(),
            'the average divided a cross-currency sum (600) by every order (2) and answered 300.00, '
            . 'which is neither the USD average nor the EUR one');
    }

    public function test_the_order_count_keeps_every_order_whatever_its_currency(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'EUR', 500.00);

        $this->assertSame(2, $customer->fresh()->Ordercount(),
            'A COUNT IS NOT DENOMINATED. Narrowing the count would hide an order the merchant '
            . 'really received, and the merchant would have no way to see that it existed');
    }

    public function test_an_order_that_recorded_no_currency_is_counted_in_the_store_currency_and_disclosed(): void
    {
        $customer = $this->customerIn('blank@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->blankTheCurrencyOf($this->orderFor($customer, 'USD', 40.00));

        $customer = $customer->fresh();

        $this->assertEquals(140.00, (float) $customer->total_spend(),
            'money on an order that recorded no currency was dropped. `D-N34` leaves those rows '
            . 'untouched and the settled rule counts them in the store currency and says so');
        $this->assertSame(70.0, $customer->aov(), '140.00 over the two orders it came from');

        $this->assertStringContainsString('40.00', $customer->orderValue()->note(),
            'the amount folded in from orders with no currency is not named, so a merchant '
            . 'reconciling the figure cannot see it');
    }

    public function test_the_figure_names_what_it_leaves_out_in_both_languages(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'EUR', 500.00);

        $note = $customer->fresh()->orderValue()->note();

        $this->assertStringContainsString('500.00', $note,
            'the 500 EUR left out of the average is not named anywhere, so the figure is silently '
            . 'smaller than the merchant\'s own trade');
        $this->assertStringContainsString('EUR', $note);
        $this->assertStringContainsString('USD', $note,
            'the note does not say which currency the figure IS in');

        foreach (['en', 'ar'] as $locale) {
            $key = 'Also earned in another currency, which is not added in and not converted: :amounts.';
            $this->assertArrayHasKey($key, $this->catalogue($locale),
                "the disclosure sentence has no {$locale} translation, so one of the two locales "
                . 'renders the key');
        }
    }

    public function test_a_customer_trading_only_in_another_currency_has_no_average_rather_than_zero(): void
    {
        $customer = $this->customerIn('foreign@example.test');
        $this->orderFor($customer, 'EUR', 500.00);

        $customer = $customer->fresh();

        $this->assertSame(1, $customer->Ordercount(), 'premise: the order is still counted');
        $this->assertNull($customer->aov(),
            'a customer whose only order is in another currency was given an average of 0.00, '
            . 'which states that their 500 EUR order was worth nothing');
    }

    public function test_the_absence_sentence_is_translated_and_says_why(): void
    {
        $customer = $this->customerIn('foreign@example.test');
        $this->orderFor($customer, 'EUR', 500.00);

        $key = 'No average yet: this customer has no order whose value is counted in the currency this figure uses.';

        foreach (['en', 'ar'] as $locale) {
            $this->assertArrayHasKey($key, $this->catalogue($locale),
                "the sentence that explains an absent average has no {$locale} entry, so one "
                . 'locale renders the key itself');
        }

        /* ARABIC MUST DIFFER FROM THE KEY; ENGLISH MUST NOT BE ASSERTED THAT WAY. `en.json` maps
           every key to itself, so `assertNotSame($key, __($key))` is the wrong test for English
           and passes for the wrong reason in Arabic only by luck. */
        $this->assertNotSame($key, $this->catalogue('ar')[$key],
            'the Arabic entry is the English sentence, so an Arabic-reading merchant is shown '
            . 'English where this figure is missing');

        $note = $customer->fresh()->orderValue()->averageNote();

        $this->assertStringContainsString(__($key, [], 'en'), $note,
            'the absent average is not explained at all, so the cell reads "Not available" with '
            . 'no reason and a merchant with a month of foreign trade concludes the screen is '
            . 'broken');
        $this->assertStringContainsString('500.00', $note,
            'and the foreign trade that is the REASON is not named beside it');
    }

    // =============================================================================================
    //  D-L-AOV-1 — one attribution rule, on both surfaces
    // =============================================================================================

    public function test_the_admin_api_finds_a_guest_only_customers_orders_the_way_the_web_does(): void
    {
        $email = 'guest-only@example.test';
        $customer = $this->customerIn($email);
        $this->guestOrderBilledTo($email, 100.00);
        $this->guestOrderBilledTo($email, 200.00);

        $customer = $customer->fresh();

        $this->assertSame(2, $customer->Ordercount(), 'premise: the web rule finds both orders');
        $this->assertSame(150.0, $customer->aov(), 'premise: 300.00 over two orders');

        $row = $this->apiListRow($customer->id);

        $this->assertSame(2, $row['orders'],
            'the admin API still counts `customer_id` alone, so this customer reads "0 orders" on '
            . 'the phone and "2 orders" on the web -- the divergence `GAP-156` left open');
        $this->assertSame('300.00', $row['total_spend']);
        $this->assertSame('150.00', $row['aov']);

        $detail = $this->apiCustomerDetail($customer->id);

        $this->assertSame(2, $detail['orders'],
            'the single-customer endpoint has the same divergence, and it is the one that LISTS '
            . "the orders beside the count -- so it showed two orders and said there were none");
    }

    public function test_the_api_says_when_there_is_no_average_instead_of_sending_zero_unlabelled(): void
    {
        $customer = $this->customerIn('nobody@example.test');

        $row = $this->apiListRow($customer->id);

        $this->assertArrayHasKey('aov_available', $row,
            'the API sends `aov: "0.00"` for a customer with no orders and nothing to say it is '
            . 'not an average. The key stays a string -- a null would break the shipped app -- so '
            . 'the fact has to travel beside it');
        $this->assertFalse($row['aov_available']);
        $this->assertNotSame('', trim((string) ($row['aov_note'] ?? '')),
            'nothing tells the app what to print in place of the figure');

        $withOrders = $this->customerIn('buyer@example.test');
        $this->orderFor($withOrders, 'USD', 100.00);

        $this->assertTrue($this->apiListRow($withOrders->id)['aov_available'],
            'a customer WITH a computable average is reported as unavailable, which would hide a '
            . 'real figure -- the control for the assertion above');

        /* BOTH ENDPOINTS, because there are two sites and this product's own history on this very
           screen is that a one-copy fix is not a fix. */
        $detail = $this->apiCustomerDetail($customer->id);

        $this->assertFalse($detail['aov_available'] ?? true,
            'the single-customer endpoint sends an average with nothing to say it is not one');
        $this->assertNotSame('', trim((string) ($detail['aov_note'] ?? '')));
        $this->assertTrue($this->apiCustomerDetail($withOrders->id)['aov_available'],
            'and its control: a real average must not be reported as unavailable');
    }

    public function test_the_api_and_the_web_report_the_same_average_for_the_same_customer(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'USD', 300.00);
        $this->orderFor($customer, 'EUR', 500.00);

        $customer = $customer->fresh();

        $this->assertSame(200.0, $customer->aov(), 'premise: 400.00 over the two USD orders');
        $this->assertSame('200.00', $this->apiListRow($customer->id)['aov'],
            'the two surfaces compute one figure differently, so a merchant comparing their phone '
            . 'with their desk sees two averages for one customer');
        $this->assertSame(3, $this->apiListRow($customer->id)['orders'],
            'the count must not be narrowed on the API either');
    }

    /**
     * `DATA-007` SURVIVES THE REFACTOR, and this case exists because the predicate moved: it used
     * to be written at the two model methods and is now applied inside the resolver AND named at
     * the call site. A move is exactly where a predicate gets dropped, and the census that watches
     * these sites reads SOURCE -- it cannot tell whether the rows are really excluded.
     */
    public function test_a_replacement_order_is_still_not_a_second_order(): void
    {
        $customer = $this->customerIn('replaced@example.test');
        $original = $this->orderFor($customer, 'USD', 60.00);

        $replacement = $this->orderFor($customer, 'USD', 60.00);
        \Illuminate\Support\Facades\DB::table('orders')
            ->where('id', $replacement->id)
            ->update(['replaced_order_id' => $original->id]);

        $customer = $customer->fresh();

        $this->assertSame(1, $customer->Ordercount(),
            'the replacement row is counted as a second order, so this customer reads "2 orders"');
        $this->assertEquals(60.00, (float) $customer->total_spend(),
            "the replacement carries the original's `final_price`, so the lifetime value doubled");
        $this->assertSame(60.0, $customer->aov(),
            'and the average was right for the wrong reason -- 120 over 2 -- which is how the '
            . 'first `DATA-007` pass could narrow one half and leave the other');
    }

    // =============================================================================================
    //  THE FILTER AXIS — the sharper half: it SELECTS people
    // =============================================================================================

    public function test_the_filter_axis_uses_the_same_quotient_the_column_prints(): void
    {
        $this->orderFor($this->customerIn('a@example.test'), 'USD', 100.00);

        $mixed = $this->customerIn('b@example.test');
        $this->orderFor($mixed, 'USD', 100.00);
        $this->orderFor($mixed, 'EUR', 900.00);

        $this->assertSame(['a@example.test', 'b@example.test'], $this->filtered('AOV', 'Equal', '100'),
            "'AOV Equal 100' must return both customers: each has an average of 100.00 in the "
            . "store's own currency. Before denomination the mixed customer's average was 500.00 "
            . '(1000 over 2), so a segment built on this axis held the wrong people');

        $this->assertSame([], $this->filtered('AOV', 'Equal', '500'),
            'the cross-currency average is still selectable, so the axis and the column disagree');
    }

    /**
     * `AOV Equal 0` MUST RETURN THE CUSTOMER WHOSE AVERAGE REALLY IS 0.00, and this case exists
     * because the roster proved the sibling assertion could not see it: a mutation restoring the
     * old `$spend == 0 || $orders == 0` guard on this axis SURVIVED
     * `test_a_customer_whose_orders_really_sum_to_zero_is_not_the_same_as_one_with_none`, which
     * drives `Customer::aov()` and never reaches the filter. The axis is the half that selects
     * people, so it needs its own case.
     */
    public function test_a_real_zero_average_is_selectable_on_the_filter_axis(): void
    {
        $zero = $this->customerIn('zero@example.test');
        $this->orderFor($zero, 'USD', 0.00);

        $this->customerIn('nobody@example.test');
        $this->orderFor($this->customerIn('a@example.test'), 'USD', 100.00);

        $this->assertSame(['zero@example.test'], $this->filtered('AOV', 'Equal', '0'),
            "'AOV Equal 0' must return the customer whose average really is 0.00 and nobody else. "
            . 'The old guard excluded them -- so a merchant could not segment on it at all -- '
            . 'while a customer with NO orders must still be absent, because an absent figure is '
            . 'not a figure of zero');
    }

    public function test_a_customer_with_no_computable_average_is_in_no_aov_segment(): void
    {
        $this->customerIn('nobody@example.test');
        $this->orderFor($this->customerIn('a@example.test'), 'USD', 100.00);

        $this->assertSame(['a@example.test'], $this->filtered('AOV', 'Less Than', '1000'),
            'a customer with no orders was selected into "AOV less than", where an absent figure '
            . 'compares as 0 and sweeps in everyone who has never ordered');
    }

    /**
     * THE GRID FRAGMENT RENDERS THE SAME AVERAGE AS THE TABLE, read out of the real rendered cell.
     *
     * This case also exists because the roster found it missing: a mutation restoring
     * `customer/filter.blade.php`'s own copy of the quotient SURVIVED every assertion in this file,
     * because the only fragment-shaped case drove `CustomerListFilter` -- which the fragment uses
     * for SELECTION and not for the cell it prints. That is the exact failure mode this screen has
     * already had once: `CustomerNumericFilterOperatorsTest`'s header records three faults that
     * each existed twice, and *"a reader who fixes one copy has not fixed the screen"*.
     */
    public function test_the_grid_fragment_prints_the_same_average_as_the_table(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'EUR', 900.00);

        $this->assertSame(100.0, $customer->fresh()->aov(), 'premise: 100.00 over one USD order');

        $cell = $this->fragmentAverageCell('AOV', 'More Than', '1');

        $this->assertStringContainsString('100.00', $cell,
            'the fragment prints its own quotient. With the pre-fix expression a customer with '
            . '100 USD and 900 EUR reads 50.00 there -- denominated money over every order -- '
            . 'while the table beside it reads 100.00');
        $this->assertStringNotContainsString('50.00', $cell);
    }

    // =============================================================================================
    //  THE SCREEN SAYS IT — the count and the money cover different sets, so the table says so
    // =============================================================================================

    public function test_the_customer_list_states_the_denomination_of_its_money_columns(): void
    {
        $customer = $this->customerIn('mixed@example.test');
        $this->orderFor($customer, 'USD', 100.00);
        $this->orderFor($customer, 'EUR', 500.00);

        foreach (['en' => 'USD', 'ar' => 'USD'] as $locale => $code) {
            $response = $this->actingAs($this->merchant)
                ->withSession(['LANGUAGE' => $locale])
                ->get('/customer');

            /* THE STATUS IS ASSERTED FIRST, and it is not ceremony: this slice's own first draft
               used the one-line `@php(...)` form here and made this page answer 500. Every
               `assertStringContainsString` below would have been satisfied by Ignition's error
               page, which renders this test file's source -- so the strings were "present" and the
               page was broken. Measured, not hypothetical. */
            $this->assertSame(200, $response->status(),
                'the customer list answered ' . $response->status() . ' rather than rendering');

            $html = $response->getContent();

            $this->assertStringContainsString('ss-help', $html,
                'the customer list carries four money columns and one count that covers a '
                . 'different set of orders, and says nothing about either');
            $this->assertStringContainsString(
                __('Amounts are counted in :code.', ['code' => $code], $locale),
                $html,
                "the {$locale} list does not say which currency its money columns are in"
            );
            $this->assertStringContainsString(
                __('An order placed in another currency is still counted in Orders, but its value is not added to the money columns.', [], $locale),
                $html,
                "the {$locale} list does not say that the count and the money cover different "
                . 'sets, so "2 orders / 100.00" reads as an arithmetic error'
            );
        }
    }

    /**
     * RENAMED AND STRENGTHENED BY `D-L-CUR-1` (2026-12-06), AND THE OLD NAME IS THE REASON.
     *
     * It was `test_a_store_that_configured_no_currency_is_told_nothing_about_its_currency`, and
     * *"is told nothing"* became FALSE the day the unset-currency sentence arrived -- while the
     * assertion below stayed true, because that assertion is about the RESERVED PHRASE and not
     * about silence. A test name asserting the opposite of the product, with a green body, is
     * worse than a red test.
     *
     * The positive control is the half it never had: without it the NOT-contains assertion is
     * satisfied by a screen that says nothing at all, which was the defect `D-L-CUR-1` repaired.
     */
    public function test_a_store_that_configured_no_currency_is_not_told_it_chose_one(): void
    {
        \Illuminate\Support\Facades\DB::table('settings')
            ->where('store_id', $this->store->id)
            ->where('name', 'defult_currancy')
            ->delete();

        $response = $this->actingAs($this->merchant)->get('/customer');

        $this->assertSame(200, $response->status(),
            'the customer list answered ' . $response->status() . ' rather than rendering, so a '
            . 'NOT-contains assertion below would pass on an error page');

        $html = $response->getContent();

        $this->assertStringNotContainsString(__('Amounts are counted in :code.', ['code' => 'USD']), $html,
            'a store that has configured no currency is told its money is counted in USD -- the '
            . "writers' fallback stated as the merchant's own decision. This is the control for "
            . 'the case above: without it that assertion would pass on an unconditional sentence');

        /* AND IT IS NOT SILENCE EITHER (`D-L-CUR-1`). The money columns ARE denominated, so the
           merchant is told in which code and told that the code was recorded rather than chosen.
           `UnsetStoreCurrencyDisclosureTest` owns the sentence; this is the control that keeps the
           assertion above from being satisfied by a screen that says nothing. */
        $this->assertStringContainsString(
            \App\Support\Reports\ReportFigureNote::storeCurrencyNotSet('USD'),
            $html,
            'the money columns are denominated and the screen says nothing about it, which is the '
            . 'silence D-L-CUR-1 replaced'
        );
    }

    // =============================================================================================
    //  FAILS CLOSED — and the distinction between "nothing matched" and "nothing was asked for"
    // =============================================================================================

    /**
     * A STORELESS CUSTOMER READS NO STORE'S ORDERS, AND THE FIGURES SAY SO DIFFERENTLY.
     *
     * The hazard this case is written for is a SQL one: an empty tenant predicate is a silent
     * success. `where('store_id', 0)` matches nothing, so a handler that lost its guard answers
     * "no orders" -- which is the right answer for the wrong reason, and reads identically to the
     * truth. The three figures here are deliberately NOT all zero: the count is 0 (nothing
     * matched) while the average is `null` (nothing was asked for), so the two states are
     * distinguishable on the screen rather than collapsed into one `0.00`.
     *
     * WHAT WOULD BE THE REAL DEFECT is the opposite: a storeless customer reading EVERY store's
     * orders. `ownStoreOrders()` refuses with `whereRaw('1 = 0')` rather than running with no
     * predicate, and the mutation roster drives that direction -- a mutation that merely DELETES
     * the early return survives, measured, because the predicate behind it matches nothing anyway.
     */
    public function test_a_customer_with_no_store_reads_no_stores_orders(): void
    {
        /* A real order in a real store, so an unguarded read has something to find. */
        $this->orderFor($this->customerIn('somebody@example.test'), 'USD', 900.00);

        $storeless = $this->customerIn('storeless@example.test');
        \Illuminate\Support\Facades\DB::table('customers')
            ->where('id', $storeless->id)
            ->update(['store_id' => 0]);

        $storeless = Customer::withoutGlobalScopes()->findOrFail($storeless->id);

        $this->assertSame(0, $storeless->Ordercount(),
            "a customer with no store was given another store's orders");
        $this->assertEquals(0.0, (float) $storeless->total_spend(),
            "and another store's revenue");
        $this->assertNull($storeless->aov(),
            'the average reads 0.00, which says this customer orders worthless things. "No orders '
            . 'matched" and "no average exists" are different facts and must not collapse');
    }

    // =============================================================================================
    //  FIXTURE
    // =============================================================================================

    private function customerIn(string $email): Customer
    {
        return Customer::forceCreate([
            'first_name' => explode('@', $email)[0],
            'last_name' => 'Tester',
            'email' => $email,
            'password' => bcrypt('x'),
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
            'status' => 1,
        ]);
    }

    /**
     * `currency_code` IS PASSED EXPLICITLY. `Order::booted()`'s `creating` hook stamps the store's
     * own code whenever the attribute is `empty()`, so an omitted one comes back as USD and the
     * foreign arm of every fixture here would silently not exist.
     */
    private function orderFor(Customer $customer, string $currency, float $price): Order
    {
        return Order::create([
            'product_order_id' => 'AOV-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => '2026-03-10 10:00:00',
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'product_json' => '[]',
            'final_price' => $price,
            'currency_code' => $currency,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);
    }

    /**
     * A ROW THAT RECORDED NO CURRENCY, WHICH CANNOT BE CREATED THROUGH THE MODEL.
     *
     * `Order::booted()`'s `creating` hook stamps `OrderCurrencyStamp::codeFor()` whenever the
     * attribute is `empty()`, and `''` is empty -- so passing a blank code produces a USD row and
     * the whole arm of the fixture would silently not exist. The population this arm is about is
     * real and pre-dates the hook (`ReportCurrencyNarrowing` records it; `D-N34` leaves those rows
     * untouched), so it has to be written past the hook.
     *
     * A RAW UPDATE IS SAFE FOR THESE FIGURES AND WOULD NOT BE FOR MOST. CLAUDE.md records that a
     * `DB::table()->update()` leaves `Cachable` Eloquent reads serving the pre-write row for the
     * rest of the test. `CustomerOrderValue` reads through `toBase()`, so its figures are live --
     * which is itself asserted here by the amounts below being right.
     */
    private function blankTheCurrencyOf(Order $order): Order
    {
        \Illuminate\Support\Facades\DB::table('orders')
            ->where('id', $order->id)
            ->update(['currency_code' => '']);

        return $order;
    }

    /** A guest order (`customer_id = 0`) in this store whose billing record carries $email. */
    private function guestOrderBilledTo(string $email, float $price): Order
    {
        $order = Order::create([
            'product_order_id' => 'AOVG-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => '2026-03-11 10:00:00',
            'customer_id' => 0,
            'is_guest' => 1,
            'product_json' => '[]',
            'final_price' => $price,
            'currency_code' => 'USD',
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);

        OrderBillingDetail::forceCreate([
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'first_name' => 'Guest',
            'last_name' => 'Shopper',
            'email' => $email,
            'telephone' => '0100000000',
        ]);

        return $order;
    }

    // =============================================================================================
    //  THE SURFACES
    // =============================================================================================

    /** The rendered AOV cell for one customer, out of the real DataTable closure. */
    private function gridAov(string $email): string
    {
        $this->actingAs($this->merchant);

        $request = Request::create('/customer', 'GET');
        $this->app->instance('request', $request);

        $rows = (new CustomerDataTable())->query(new Customer(), $request)->get();
        $table = (new CustomerDataTable())->dataTable(
            (new CustomerDataTable())->query(new Customer(), $request)
        );

        $json = json_decode($table->toJson()->getContent(), true);

        foreach ($json['data'] ?? [] as $row) {
            if (str_contains((string) ($row['email'] ?? ''), $email)) {
                return (string) $row['aov'];
            }
        }

        $this->fail('the grid returned no row for ' . $email . ' out of ' . $rows->count() . ' customers');
    }

    /** @return array<string, mixed> */
    private function apiListRow(int $customerId): array
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('app')->plainTextToken)
            ->getJson('/api/admin/customerlist?store_id=' . $this->store->id);

        $this->assertSame(200, $response->status(), 'premise: the admin customer list answered '
            . $response->status() . ' rather than a list');

        foreach ($response->json('data.customers') ?? [] as $row) {
            if ((int) ($row['id'] ?? 0) === $customerId) {
                return $row;
            }
        }

        $this->fail('the admin customer list carried no row for customer ' . $customerId);
    }

    /** @return array<string, mixed> */
    private function apiCustomerDetail(int $customerId): array
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $this->merchant->createToken('app')->plainTextToken)
            ->getJson('/api/admin/customer/orders?store_id=' . $this->store->id . '&id=' . $customerId);

        $this->assertSame(200, $response->status(), 'premise: the single-customer endpoint answered '
            . $response->status());

        return $response->json('data.customer');
    }

    /**
     * The e-mail addresses the FILTER axis selects, sorted, through `CustomerListFilter` -- the one
     * resolver both the list and the grid fragment use.
     *
     * @return list<string>
     */
    private function filtered(string $field, string $operator, string $value): array
    {
        $this->actingAs($this->merchant);

        $emails = CustomerListFilter::apply(
            Customer::where('store_id', $this->store->id),
            $field,
            $operator,
            $value
        )->pluck('email')->all();

        sort($emails);

        return $emails;
    }

    /**
     * The TEXT OF THE AVERAGE CELL out of the real rendered fragment, and only that cell.
     *
     * SCOPED TO THE CELL, which `CLAUDE.md` §3 requires for exactly this shape: a page-wide
     * `assertStringContainsString('100.00', ...)` would be satisfied by the Order Value column two
     * cells to the left, so the assertion would pass whatever the average said.
     */
    private function fragmentAverageCell(string $field, string $operator, string $value): string
    {
        $response = $this->actingAs($this->merchant)->get('/customer-filter-data?' . http_build_query([
            'customer_field' => $field,
            'selected_name' => $operator,
            'text_field' => $value,
        ]));

        $this->assertSame(200, $response->status(),
            'premise: the filter fragment answered ' . $response->status() . ' rather than rendering');

        $html = (string) $response->json();
        $label = __('Average Order Value');

        $this->assertStringContainsString($label, $html,
            'the fragment carries no average column at all, so the assertion below would be '
            . 'vacuous');

        $cells = [];
        foreach (explode('<td', $html) as $cell) {
            if (str_contains($cell, $label)) {
                $cells[] = strip_tags(str_replace($label, '', $cell));
            }
        }

        $this->assertCount(1, $cells, 'expected exactly one average cell in the fragment');

        return trim($cells[0]);
    }

    /** @return array<string, string> */
    private function catalogue(string $locale): array
    {
        return json_decode((string) file_get_contents(base_path('resources/lang/' . $locale . '.json')), true) ?: [];
    }
}
