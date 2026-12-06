<?php

namespace Tests\Feature\Reports;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Customers\CustomerOrderValue;
use App\Support\Money\OrderCurrencyStamp;
use App\Support\Reports\DimensionPeriodRevenue;
use App\Support\Reports\ReportCurrencyNarrowing;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `D-L-CUR-1` / `ANA-007` — A STORE WHOSE CURRENCY IS NOT SET IS TOLD SO, INSTEAD OF BEING TOLD
 * NOTHING.
 * =================================================================================================
 *
 * WHAT WAS WRONG, AND IT IS A DISCLOSURE DEFECT RATHER THAN AN ARITHMETIC ONE. Both of this
 * project's money-disclosure classes withhold the denomination sentence when the store has
 * configured no currency, and they are RIGHT to withhold *that* sentence: *"Amounts are counted in
 * USD."* is a claim about what the merchant CHOSE, and naming an inferred code as a choice is worse
 * than saying nothing. `ProductReportCurrencyTest::test_an_unconfigured_store_is_not_told_a_default_code_is_its_currency`
 * has pinned that since `P5-R7-A`, and this slice does not touch it.
 *
 * **But withholding one sentence is not the same as saying nothing at all, and that is what the
 * code did.** For such a store:
 *
 *   - `ReportCurrencyNarrowing` denominates every figure in `OrderCurrencyStamp::DEFAULT_CODE`
 *     (`USD`) — honestly so, because that is the code the five order writers really stamped;
 *   - `DimensionPeriodRevenue` denominates in the BUSIEST RECORDED CODE in the store's own data,
 *     which for a store trading mostly in EUR is `EUR`;
 *
 * and in both cases the merchant is shown a labelled money total with **no statement of what it is
 * denominated in and no hint that the label is inferred**. Silence renders identically to "there is
 * nothing to disclose here", and those mean opposite things — the same confusion `D-L-AOV-2`
 * resolved for an absent average, arriving one layer down on the currency itself.
 *
 * **AND `P05-04` MADE IT MORE VISIBLE, WHICH IS WHY IT IS THIS LANE'S TO FIX.** Before
 * `D-L-AOV-3` the customer list's money columns carried no denomination statement at all, so an
 * absent one was unremarkable. The customer list now states its denomination under the table for a
 * configured store and stays silent for an unconfigured one — an improvement that made the silent
 * case stand out as a blank where a sentence belongs.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DECISION, AND WHAT IT DELIBERATELY DOES NOT DO
 * -------------------------------------------------------------------------------------------------
 *
 * `D-L-CUR-1`. A store whose reporting currency is not set reads one sentence saying so, naming the
 * code its own orders recorded, denying that the code was chosen, stating that nothing is
 * converted, and saying where the setting lives. Three things it is NOT:
 *
 *   **IT IS NOT A NEW SETTING, AND THAT WAS MEASURED BEFORE ANY CODE WAS WRITTEN.**
 *   `ReportCurrencyNarrowing::forStore()` and `DimensionPeriodRevenue::primaryCurrencyFor()` BOTH
 *   already read the merchant's existing `defult_currancy` / `currency` rows, through
 *   `OrderCurrencyStamp::configuredCodeFor()`, and `setting/currency_setting.blade.php` is a real
 *   working merchant form for them. Adding a second "reporting currency" beside a currency setting
 *   that already works would be the parallel-engine mistake, in miniature. So **no setting, no
 *   form, no route and no `SettingController` line** are added by this slice: the readers were
 *   already right about WHERE to look and wrong only about what to say when they found nothing.
 *   `test_the_premise_both_disclosure_classes_already_read_the_merchants_own_setting` asserts that
 *   premise, so a future reader cannot mistake this for a feature that needed one.
 *
 *   **IT CHANGES NO FIGURE'S VALUE.** `accepts()` is untouched and both classes resolve the same
 *   `primary` as before, so every total, average and series is identical — only the prose beside
 *   them changes. `test_no_figure_moves_when_the_disclosure_arrives` holds that with hand-computed
 *   amounts, because a disclosure fix that quietly re-denominated a merchant's totals would be a
 *   far worse defect than the one it repaired.
 *
 *   **IT DOES NOT REUSE THE RESERVED PHRASE.** The new sentence must not contain *"Amounts are
 *   counted in"*, which belongs to the configured case alone. That is asserted here in both
 *   directions, and the pre-existing ratchet in `ProductReportCurrencyTest` keeps passing
 *   unchanged — it is now a distinction between two sentences rather than between a sentence and
 *   silence, and this file supplies the positive control it never had.
 *
 * -------------------------------------------------------------------------------------------------
 * TWO SHAPES THIS FILE IS CAREFUL ABOUT
 * -------------------------------------------------------------------------------------------------
 *
 * **`0` IS NOT BLANK.** "No store resolved" and "a store that has set no currency" both arrive at
 * the reader as *not configured*, and they need opposite answers: the first must stay silent,
 * because telling a principal with no store that *their store currency* is unset is a statement
 * about a store that does not exist. `forStore()` refuses a non-positive id already, so the
 * distinction is carried explicitly rather than inferred from the code being `USD` — and
 * `test_a_principal_with_no_store_is_told_nothing_about_a_currency` is the case that would
 * otherwise be a silent success, which is this lane's standing instruction about empty tenant
 * predicates applied to a disclosure.
 *
 * **THE SENTENCE IS PLAIN TEXT, AND THE LINK IS NOT IN IT.** These notes reach CSV export cells
 * through `AnalyticsExportRows` and `ReportFigureNote`, so an `<a href>` inside one would put
 * markup in a spreadsheet. The sentence therefore NAMES the settings screen in words, and the
 * customer list — a screen, not an export — carries the real link beside it, shown only when the
 * currency is unset. Both halves are asserted.
 */
final class UnsetStoreCurrencyDisclosureTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF: with it on the debug bar adds elements a "says nothing" assertion can
           trip over, and CLAUDE.md records the count as unstable across surfaces. */
        config(['app.debug' => false]);
    }

    // ---------------------------------------------------------------------------------- premises

    public function test_the_premise_both_disclosure_classes_already_read_the_merchants_own_setting(): void
    {
        /*
         * THE MEASUREMENT THAT DECIDED THE SHAPE OF THIS SLICE, kept as an assertion so it cannot
         * decay into a belief. If either class stopped reading `defult_currancy`, the right fix
         * would become a different one and this file's whole premise would be wrong.
         */
        [$merchant, $store] = $this->makeTenant();

        $this->assertNull(OrderCurrencyStamp::configuredCodeFor($store->id),
            'premise failed: a store with no currency row already resolves a configured code');
        $this->assertFalse(ReportCurrencyNarrowing::forStore($store->id)->isConfigured(),
            'premise failed: the narrowing class thinks an unconfigured store is configured');

        $this->setStoreCurrency($store, 'SYP');

        $this->assertSame('SYP', OrderCurrencyStamp::configuredCodeFor($store->id),
            'premise failed: the merchants own `defult_currancy` row is not what the readers read');
        $this->assertTrue(ReportCurrencyNarrowing::forStore($store->id)->isConfigured(),
            'premise failed: the narrowing class does not see the merchants own setting');
        $this->assertSame('SYP', ReportCurrencyNarrowing::forStore($store->id)->code(),
            'premise failed: the figures are not denominated in the code the merchant set');
    }

    // ------------------------------------------------------------------- the sentence itself

    public function test_a_store_whose_currency_is_not_set_is_told_so_rather_than_told_nothing(): void
    {
        [$merchant, $store] = $this->makeTenant();
        /* Deliberately NO setStoreCurrency() call: this is the population the defect is about. */

        $note = ReportCurrencyNarrowing::forStore($store->id)->note();

        $this->assertNotSame('', $note,
            'a store that has set no currency is still told nothing about what its money is in');
        $this->assertStringContainsString(
            ReportFigureNote::storeCurrencyNotSet(OrderCurrencyStamp::DEFAULT_CODE),
            $note,
            'the note does not carry the shared unset-currency sentence'
        );
    }

    public function test_the_sentence_never_claims_the_merchant_chose_the_code(): void
    {
        /*
         * THE RESERVED PHRASE, ASSERTED IN BOTH DIRECTIONS AT ONE PLACE. `ProductReportCurrencyTest`
         * holds the negative half for one screen; this holds it at the source, and adds the
         * positive half that keeps the negative from being satisfied by silence.
         */
        [$merchant, $store] = $this->makeTenant();

        $sentence = ReportFigureNote::storeCurrencyNotSet('USD');

        $this->assertStringNotContainsString('Amounts are counted in', $sentence,
            'the unset sentence reuses the phrase reserved for a currency the merchant CHOSE');
        $this->assertStringNotContainsString(
            __('Amounts are counted in :code.', ['code' => 'USD']),
            ReportCurrencyNarrowing::forStore($store->id)->note(),
            'an unconfigured store is told its amounts are counted in a currency it never chose'
        );
        $this->assertStringContainsString('USD', $sentence,
            'the sentence does not name the code the figures really are in, so it explains nothing');
    }

    public function test_a_store_that_has_set_its_currency_gets_the_chosen_sentence_and_not_the_unset_one(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->setStoreCurrency($store, 'SYP');

        $note = ReportCurrencyNarrowing::forStore($store->id)->note();

        $this->assertStringContainsString(__('Amounts are counted in :code.', ['code' => 'SYP']), $note,
            'a store that HAS set its currency lost the sentence that says so');
        $this->assertStringNotContainsString(ReportFigureNote::storeCurrencyNotSet('SYP'), $note,
            'a store that has set its currency is told that it has not');
    }

    public function test_a_principal_with_no_store_is_told_nothing_about_a_currency(): void
    {
        /*
         * `0` AGAINST BLANK. Both reach the reader as "not configured" and need opposite answers:
         * a statement about "your store currency" is a statement about a store, and there is none.
         * `CustomerOrderValue::forOrders()` really does pass `0` — a customer whose `store_id` is
         * null — so this is a live path and not a hypothetical.
         */
        $this->assertSame('', ReportCurrencyNarrowing::forStore(0)->note(),
            'a principal with no store was told that its store currency is not set');
        $this->assertSame('', ReportCurrencyNarrowing::forStore(-5)->note(),
            'a negative store id produced a statement about a store');
        $this->assertSame('', CustomerOrderValue::storeDenominationNote(0),
            'the customer list told a storeless principal about a store currency');
    }

    public function test_the_sentence_says_where_the_setting_is_and_is_translated(): void
    {
        /*
         * `assertNotSame($key, __($key))` IS THE WRONG PREMISE FOR ENGLISH — `en.json` maps keys
         * to themselves, so that assertion fails on a correctly translated string. The honest pair
         * is: the Arabic file HOLDS the key, and the Arabic rendering DIFFERS from it.
         */
        $key = 'Your store currency is not set, so these amounts are counted in :code because that is what your orders recorded, not because it was chosen. Nothing is converted. You can set your store currency in Settings.';

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertArrayHasKey($key, $arabic,
            'the Arabic file carries no translation for the unset-currency sentence');
        $this->assertNotSame($key, $arabic[$key],
            'the Arabic entry is the English sentence, so nothing was translated');

        foreach (['en', 'ar'] as $locale) {
            $sentence = __($key, ['code' => 'USD'], $locale);

            $this->assertStringContainsString('USD', $sentence,
                "the {$locale} sentence does not name the code the figures are in");
            $this->assertStringNotContainsString(':code', $sentence,
                "the {$locale} sentence left its placeholder unreplaced");
        }

        /* AND IT SAYS WHERE TO GO. Named in words rather than linked, because this sentence reaches
           CSV export cells; the screen carries the anchor. */
        $this->assertStringContainsString(__('Settings'), __($key, ['code' => 'USD']),
            'the sentence does not say where the store currency is set, so it reports a problem '
            . 'the merchant cannot act on');
    }

    // ---------------------------------------------------------- the surfaces a merchant reads

    public function test_the_customer_list_tells_the_merchant_and_links_to_the_setting(): void
    {
        [$merchant, $store] = $this->merchantWhoCanReadCustomers();
        $this->customerIn($store, 'unset@example.test');

        $response = $this->actingAs($merchant)->get('/customer');

        $this->assertSame(200, $response->status(),
            'the customer list answered ' . $response->status() . ' rather than rendering, so every '
            . 'string assertion below would read off an error page');

        $html = $response->getContent();

        $this->assertStringContainsString(ReportFigureNote::storeCurrencyNotSet(OrderCurrencyStamp::DEFAULT_CODE), $html,
            'the customer list money columns are denominated and say nothing about it');
        $this->assertStringContainsString(route('setting.index'), $html,
            'the merchant is told the currency is unset and given no way to reach the setting');
    }

    public function test_the_customer_list_does_not_offer_the_link_when_the_currency_is_set(): void
    {
        [$merchant, $store] = $this->merchantWhoCanReadCustomers();
        $this->setStoreCurrency($store, 'SYP');
        $this->customerIn($store, 'set@example.test');

        $response = $this->actingAs($merchant)->get('/customer');
        $this->assertSame(200, $response->status(), 'the customer list did not render');

        $html = $response->getContent();

        $this->assertStringNotContainsString(ReportFigureNote::storeCurrencyNotSet('SYP'), $html,
            'a store that has set its currency is told on the customer list that it has not');
        $this->assertStringContainsString(__('Amounts are counted in :code.', ['code' => 'SYP']), $html,
            'the configured sentence is gone from the customer list');

        /*
         * AND THE LINK ITSELF IS GONE, which this case's NAME promised and its body did not check
         * until the gap was found by reading the mutation roster against it: a mutation deleting the
         * `@unless` would have survived here, because the sentence assertion above is satisfied
         * either way.
         *
         * KEYED ON THE LINK'S OWN WORDS AND NOT ON `route('setting.index')`. The merchant layout's
         * sidebar carries that same URL on every page, so an absence assertion against the route
         * can never fail and would be a control in name only -- the same shape of error as a census
         * keyed on one spelling of a safe thing.
         */
        $this->assertStringNotContainsString(__('Set your store currency'), $html,
            'a store that HAS set its currency is still offered the link to go and set it, which '
            . 'invites the merchant to fix something that is not broken');
    }

    public function test_the_product_report_discloses_the_code_it_inferred_from_the_data(): void
    {
        /*
         * THE SIBLING CLASS, AND THE WORSE HALF OF THE DEFECT. `DimensionPeriodRevenue` does not
         * fall back to `USD` — it denominates in the BUSIEST RECORDED code, so this store's
         * figures are labelled `EUR` because of its own trade and not because anybody chose it.
         * Fixing only `ReportCurrencyNarrowing` would have left the two surfaces saying different
         * things about the same store, which is the drift this project treats as the defect.
         *
         * PLAIN OBJECTS, which is the shape `DimensionPeriodRevenueTest` establishes: the
         * accumulator reads only `product_json` and `currency_code`, so driving it with the narrow
         * shape keeps it from quietly depending on a model it was never given.
         */
        [$merchant, $store] = $this->makeTenant();
        $product = $this->productIn($store, 'Lamps');
        $categoryId = (int) $product->category_id;

        $revenue = DimensionPeriodRevenue::forOrders(
            (int) $store->id,
            DimensionPeriodRevenue::CATEGORY,
            [
                $this->orderRow('EUR', [[$product->id, 90.0]]),
                $this->orderRow('USD', [[$product->id, 25.0]]),
            ],
            3,
            fn () => 0
        );

        $caveat = $revenue->caveat($categoryId);

        $this->assertStringNotContainsString('Amounts are counted in', $caveat,
            'the product report told an unconfigured store it had chosen a currency');
        $this->assertStringContainsString(ReportFigureNote::storeCurrencyNotSet('EUR'), $caveat,
            'the product report denominated in a code it inferred from the data and did not say so');

        /* AND THE CONFIGURED STORE IS UNAFFECTED, so the branch is the one being asserted. */
        $this->setStoreCurrency($store, 'SYP');

        $configured = DimensionPeriodRevenue::forOrders(
            (int) $store->id,
            DimensionPeriodRevenue::CATEGORY,
            [$this->orderRow('SYP', [[$product->id, 90.0]])],
            3,
            fn () => 0
        );

        $this->assertStringContainsString(
            __('Amounts are counted in :code.', ['code' => 'SYP']),
            $configured->caveat($categoryId),
            'the configured sentence left the product report'
        );
        $this->assertStringNotContainsString(
            ReportFigureNote::storeCurrencyNotSet('SYP'),
            $configured->caveat($categoryId),
            'a store that has set its currency is told on the product report that it has not'
        );
    }

    // ------------------------------------------------------- the figures themselves do not move

    public function test_no_figure_moves_when_the_disclosure_arrives(): void
    {
        /*
         * THE COORDINATOR'S CONDITION, ASSERTED RATHER THAN ASSUMED. A disclosure repair that
         * quietly re-denominated a merchant's totals would be a worse defect than the silence it
         * replaced, so the amounts are hand-computed here and compared against the resolver.
         *
         * For an unconfigured store the code is `USD` and every order's stamp is `USD`, so NOTHING
         * is excluded and the total is the plain sum: 40.00 + 60.00 = 100.00 over two orders, an
         * average of 50.00. Those are the same three numbers the pre-slice code produced, which is
         * the point.
         */
        [$merchant, $store] = $this->makeTenant();
        $customer = $this->customerIn($store, 'figures@example.test');

        $this->orderForCustomer($store, $customer, 40.0, 'USD');
        $this->orderForCustomer($store, $customer, 60.0, 'USD');

        /* `Customer::orderValue()` AND NOT `forOrders()` WITH A HAND-BUILT SET: `ownStoreOrders()`
           is private, and more to the point the public seam is what the grid and both API endpoints
           really call, so this case drives the path a merchant's screen takes. */
        $value = $customer->fresh()->orderValue();

        $this->assertSame(2, $value->orders(), 'the order count moved');
        $this->assertSame(2, $value->valuedOrders(), 'an order was excluded from a single-currency store');
        $this->assertSame(100.0, $value->spend(), 'the order value moved');
        $this->assertSame(50.0, $value->averageOrderValue(), 'the average moved');
        $this->assertSame('USD', $value->code(), 'the denomination moved');

        /* And the disclosure really is present for that same store, so this case cannot pass by
           the figures being untouched because nothing changed at all. */
        $this->assertStringContainsString(
            ReportFigureNote::storeCurrencyNotSet('USD'),
            $value->note(),
            'the figures are unchanged because the disclosure never arrived'
        );
    }

    /**
     * THE DOWNLOADED FILE SAYS IT TOO, AND THIS IS THE HALF AN EXISTING RATCHET FOUND FOR ME.
     *
     * `ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file`
     * went RED on the first version of this slice: the three report screens had gained a sentence
     * their exports' shared `figureNote` did not carry. Phase 05's rule is that an export which
     * drops a caveat is a defect, so that red was a real finding about THIS change rather than a
     * fixture artefact, and `ReportFigureNote::withDenomination()` is the repair.
     *
     * WHAT IS BEING MEASURED HERE AND NOT THERE: that the sentence is rebuilt from the SCREEN'S OWN
     * two session values rather than re-derived. Re-deriving would be the worse bug --
     * `DimensionPeriodRevenue` infers the busiest recorded code while `ReportCurrencyNarrowing`
     * falls back to `DEFAULT_CODE`, so a fresh computation inside the export could legitimately
     * name a DIFFERENT code than the screen the merchant is looking at, and two codes for one set
     * of figures is worse than silence. Driving the helper directly with a payload is what pins
     * that: a code of `EUR` in, a sentence about `EUR` out, whatever any store would have resolved.
     *
     * AND THE EMPTY-SESSION CASE IS ASSERTED BESIDE IT, because that file drives all five exports
     * with no session on purpose and asserts `figureNote` is the single source's string EXACTLY. An
     * absent payload must therefore leave the note untouched -- not merely "probably", since a
     * helper that appended a default-coded sentence there would have taken that identity case red
     * and the two requirements would be in conflict.
     */
    public function test_the_export_carries_the_sentence_from_the_screens_own_payload(): void
    {
        $note = ReportFigureNote::orderValueHint();

        $unset = ReportFigureNote::withDenomination($note, [
            'figureCurrency' => 'EUR',
            'figureCurrencyIsConfigured' => false,
        ]);

        $this->assertStringContainsString($note, $unset,
            'the export note lost the definition and caveat it already carried');
        $this->assertStringContainsString(ReportFigureNote::storeCurrencyNotSet('EUR'), $unset,
            'the exported file does not say what the screen said about an unset currency');
        $this->assertStringNotContainsString('Amounts are counted in', $unset,
            'the exported file tells an unconfigured store it chose EUR');

        $chosen = ReportFigureNote::withDenomination($note, [
            'figureCurrency' => 'SYP',
            'figureCurrencyIsConfigured' => true,
        ]);

        $this->assertStringContainsString(__('Amounts are counted in :code.', ['code' => 'SYP']), $chosen,
            'the exported file drops the denomination a configured store chose -- which was true '
            . 'before this slice as well, and is the same defect in the other branch');
        $this->assertStringNotContainsString(ReportFigureNote::storeCurrencyNotSet('SYP'), $chosen,
            'a configured store is told in its own spreadsheet that it has set no currency');

        /* NO SESSION: the note is returned byte-for-byte, which is what keeps that file's identity
           assertion green and what stops the export inventing a code it was never told. */
        $this->assertSame($note, ReportFigureNote::withDenomination($note, []),
            'an export driven with no session appended a denomination it cannot know');
        $this->assertSame($note, ReportFigureNote::withDenomination($note, ['figureCurrency' => '']),
            'an empty code produced a sentence naming no currency');
    }

    /**
     * THE THREE BRANCHES OF THE ONE DECISION, DRIVEN DIRECTLY.
     *
     * `ReportFigureNote::denominationSentence()` replaced the same `if/elseif` standing in THREE
     * places -- `ReportCurrencyNarrowing::note()` and both of `DimensionPeriodRevenue`'s caveat
     * builders -- with the configured sentence's key written out in two of them. Two guards that
     * agree by hand are not twice as safe: nothing failed if one of them changed. The cases above
     * drive it through each class; this one drives the decision itself, so the third answer (no
     * store resolved, therefore no claim about a store) is asserted rather than inferred from a
     * `forStore(0)` round trip.
     */
    public function test_one_decision_covers_all_three_denomination_answers(): void
    {
        $this->assertSame(
            __('Amounts are counted in :code.', ['code' => 'SYP']),
            ReportFigureNote::denominationSentence('SYP', true, true),
            'a store that chose its currency is no longer told so'
        );

        $this->assertSame(
            ReportFigureNote::storeCurrencyNotSet('USD'),
            ReportFigureNote::denominationSentence('USD', false, true),
            'a store that chose nothing is back to being told nothing'
        );

        $this->assertSame('', ReportFigureNote::denominationSentence('USD', false, false),
            'a principal with no store is told its non-existent store needs configuring');
        $this->assertSame('', ReportFigureNote::denominationSentence('', true, true),
            'a sentence was composed for a store whose code is not known at all');
    }

    // ------------------------------------------------------------------------------- fixtures

    /**
     * A MERCHANT THE CUSTOMER LIST'S OWN GATE ADMITS. A bare `makeTenant()` merchant holds no
     * permission row, so `/customer` answers **302** and every `assertStringContainsString` below
     * would read off a redirect body -- which is why both page cases assert the status first.
     * `Cache::forget('admin_details')` is CLAUDE.md's note: several handlers read the platform
     * admin through a one-hour cache and would otherwise see the pre-fixture `User`.
     *
     * @return array{0: User, 1: Store}
     */
    private function merchantWhoCanReadCustomers(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Customer');
        $merchant->current_store = $store->id;
        $merchant->save();

        \Illuminate\Support\Facades\Cache::forget('admin_details');

        return [User::find($merchant->id), $store];
    }

    private function setStoreCurrency(Store $store, string $code): void
    {
        /* Raw, like every other currency fixture in this directory: `Setting` is `Cachable` and
           `Setting::booted()` runs four guards that a fixture does not need. Reads go through
           `configuredCodeFor()`, which is a raw `DB::table('settings')` query. */
        DB::table('settings')->insert([
            'store_id' => $store->id,
            'name' => 'defult_currancy',
            'value' => $code,
            'created_by' => $store->created_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new Setting)->flushCache();
    }

    private function customerIn(Store $store, string $email): Customer
    {
        return Customer::create([
            'name' => 'Buyer ' . $this->uniqueFixtureRef(),
            'email' => $email,
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'is_active' => 1,
        ]);
    }

    private function productIn(Store $store, string $name): Product
    {
        $categoryId = Category::create([
            'name' => $name . '-' . $store->id,
            'slug' => Str::slug($name) . '-' . $store->id,
            'parent_id' => 0, 'trending' => 0, 'status' => 1, 'store_id' => $store->id,
        ])->id;

        $brandId = ProductBrand::create([
            'name' => $name . 'Brand-' . $store->id,
            'slug' => Str::slug($name) . '-brand-' . $store->id,
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ])->id;

        /* `forceCreate` and `track_stock`: both measured in `CategoryBrandReportCurrencyTest`. */
        return Product::forceCreate([
            'name' => $name . ' product ' . $store->id,
            'slug' => Str::slug($name) . '-product-' . $store->id,
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'product_stock' => 100, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 10, 'sale_price' => 10, 'stock_status' => 'in_stock',
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** The narrow shape `DimensionPeriodRevenue` really reads. @param list<array{0:int,1:float}> $lines */
    private function orderRow(string $currency, array $lines): object
    {
        $json = [];

        foreach ($lines as [$productId, $amount]) {
            $json[] = [
                'product_id' => $productId,
                'qty' => 1, 'quantity' => 1,
                'price' => $amount, 'final_price' => $amount,
            ];
        }

        return (object) ['product_json' => json_encode($json), 'currency_code' => $currency];
    }


    private function orderForCustomer(Store $store, Customer $customer, float $amount, string $currency): Order
    {
        $order = Order::create([
            'product_order_id' => 'ORD-' . strtoupper($this->uniqueFixtureRef()),
            'order_date' => now()->subDay(),
            'customer_id' => $customer->id,
            'product_json' => json_encode([]),
            'product_price' => $amount,
            'coupon_price' => 0, 'delivery_price' => 0, 'tax_price' => 0,
            'final_price' => $amount,
            'payment_type' => 'cod', 'payment_status' => 'Paid', 'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        return $this->stamp($order, $currency);
    }

    /**
     * `Order::booted()`'s `creating` hook stamps the store's code whenever `currency_code` is
     * `empty()`, so a fixture cannot choose one through the model. Raw, then flush, then assert the
     * premise — `Order` is `Cachable` and a raw write leaves Eloquent reads on the pre-write row.
     */
    private function stamp(Order $order, string $currency): Order
    {
        DB::table('orders')->where('id', $order->id)->update(['currency_code' => $currency]);
        (new Order)->flushCache();

        $this->assertSame($currency, DB::table('orders')->where('id', $order->id)->value('currency_code'),
            'premise failed: the order does not carry the currency this case is about');

        return $order->fresh();
    }
}
