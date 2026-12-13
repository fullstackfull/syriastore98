<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\HomeController;
use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderEntitlementReversal;
use App\Support\Metrics\MerchantAnalyticsFigures;
use App\Support\Metrics\PlatformAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `D-N35` — THE FIVE FIGURES NOTHING RENDERED, NOW RENDERED, END TO END.
 * =================================================================================================
 *
 * `P05-02`(2), `P05-03`(d) and `P05-04` each carried the same residual in the same words: five of
 * the ten metrics `PHASE-05-METRIC-DEFINITIONS.md` defines were *"computed by a class nothing
 * instantiates"* — §3 {@see \App\Support\Metrics\UnpaidOrders}, §4
 * {@see \App\Support\Metrics\CancelledOrders}, §5 {@see \App\Support\Metrics\CompletedRefunds}, §6
 * {@see \App\Support\Metrics\NetFinancialReceipts} and §10
 * {@see \App\Support\Metrics\ShippingAndTax}. Every one had a passing verification test.
 *
 * WHICH IS EXACTLY WHY THIS FILE EXISTS AND WHY IT DRIVES SCREENS RATHER THAN CLASSES. `P05-03`(d)
 * named the defect in one sentence — *"their definitions have been verified against a class and
 * never against the product"* — and the existing suite is the evidence for it: `MetricLayerTest`
 * and `CancellationAndRefundDoorsReachTheMetricTest` between them drive all five producers through
 * their real doors and assert their arithmetic, and all of that passed for as long as the figures
 * reached nobody. A metric's arithmetic and a metric's REACHABILITY are two different questions,
 * and only the first had an instrument. So nothing here re-measures a sum: every case asks whether
 * a reader can actually see the figure, in the language they read, with its qualifier attached.
 *
 * THE FOUR SURFACES, each a separate way for the same figure to disappear:
 *   1. `MerchantAnalyticsFigures::forStore()`   — the merchant's key is missing, so the Blade
 *                                                 prints nothing and no error.
 *   2. `/analytics`                             — the key is there and no Blade reads it.
 *   3. `PlatformAnalyticsFigures::forPlatform()` + `/platform/analytics` — the operator half, which
 *                                                 `P05-14`'s own Gap records being omitted FOUR
 *                                                 times; `MerchantAndPlatformFigureParityTest`
 *                                                 declares the five pairs and this renders them.
 *   4. both downloads                           — a figure on a screen and not in the file.
 *
 * ARABIC IS ASSERTED AS ARABIC, not as `__()`. A case that compares the page against `__('Net money
 * received')` passes while the key is undeclared, because `__()` returns its own key: the English
 * heading would be on the Arabic page and the assertion would be satisfied by it. The strings below
 * are the literal `ar.json` values, so an undeclared or deleted key fails here as well as in
 * `AnalyticsMessagesAreDeclaredTest` — two instruments, because the census can only see a key that
 * is absent from the FILE and this can see a surface that stopped printing it.
 *
 * WHAT THIS FILE DELIBERATELY DOES NOT ASSERT: any inclusion rule. `D-N36` (the §9/§10 inclusion
 * rules) is still the owner's, and §10's open question — whether "collected" should exclude rows
 * whose payment never arrived — is DISCLOSED in the panel rather than answered. A case asserting
 * one answer would quietly settle an owner decision from a test file.
 */
final class OrderSettlementFiguresReachTheirSurfacesTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MERCHANT_URI = '/analytics';

    private const OPERATOR_URI = '/platform/analytics';

    /**
     * The five headings, in English and in the Arabic that `ar.json` really declares.
     *
     * Both screens print the same five, which is the whole of `P05-14`: the operator reads the same
     * book as their merchants or the two surfaces mean different things by one word.
     *
     * @var array<string, string>
     */
    private const HEADINGS = [
        'Orders still awaiting payment' => 'طلبات ما زالت تنتظر الدفع',
        'Value of cancelled orders' => 'قيمة الطلبات الملغاة',
        'Refunds paid to customers' => 'المبالغ المستردة المدفوعة للعملاء',
        'Net money received' => 'صافي المال المُحصَّل',
        'Shipping and tax collected' => 'الشحن والضريبة المُحصَّلان',
    ];

    /** The five keys, on both facades. */
    private const KEYS = ['unpaidOrders', 'cancellations', 'refundsPaid', 'netReceipts', 'shippingAndTax'];

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF before any body is read. CLAUDE.md: with it on a harness measures
           `span.phpdebugbar-badge` and reports findings that are not in the product. */
        config(['app.debug' => false]);

        foreach (['store_wallets', 'store_order_financials', 'store_wallet_transactions', 'order_refunds'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->markTestSkipped($table . ' is absent from the test schema, so every assertion '
                    . 'in this file would be vacuous.');
            }
        }
    }

    /** A fixed instant, so "the last 30 days" is the same window in every run. */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 12:00:00');
    }

    /**
     * A merchant whose store has a provisioned wallet and one order in the window.
     *
     * `CancellationAndRefundDoorsReachTheMetricTest`'s fixture, narrowed: `bank_transfer` and
     * `delivered_status = 1` because `hasGatewayRefundDriver()` is a hardcoded false, so an ONLINE
     * payment type can never leave `Accept` and a refund fixture built on one settles nothing.
     *
     * @return array{0: User, 1: Store, 2: Order}
     */
    private function tenantWithOrder(array $overrides = []): array
    {
        [$merchant, $store] = $this->makeTenant();

        $order = $this->makeOrder($store, array_merge([
            'order_date' => $this->now()->subDays(2),
            'delivered_status' => HomeController::ORDER_STATUS_PENDING,
            'payment_status' => 'Paid',
            'payment_type' => 'bank_transfer',
            'final_price' => 100.00,
            'product_price' => 100.00,
        ], $overrides));

        return [User::find($merchant->id), $store, $order];
    }

    /**
     * A COD ORDER REALLY AWAITING COLLECTION, which is not the same row as an unpaid order.
     *
     * §3's first bucket is `store_order_financials.payment_status = 'pending'` AND a COD payment
     * type; the order's own `payment_status` is not read at all. Measured while writing this file:
     * a `cod` order left as the observer writes it lands in GENUINELY_UNPAID, so a fixture that set
     * only `orders.payment_type` would assert the COD row against `0.00` and pass by reading the
     * wrong bucket. The financial row is set explicitly for that reason, with shipping and tax on
     * it too so §10 has something to collect.
     *
     * @return array{0: User, 1: Store, 2: Order}
     */
    private function codAwaitingCollection(): array
    {
        [$merchant, $store, $order] = $this->tenantWithOrder([
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'pending',
            'paid_amount' => 0.0,
            'remaining_amount' => 100.00,
            'shipping_amount' => 12.50,
            'tax_amount' => 7.25,
        ]);

        return [$merchant, $store, $order];
    }

    /** @return array<string, mixed> */
    private function merchantFigures(Store $store): array
    {
        return MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $this->now());
    }

    /** @return array<string, mixed> */
    private function operatorFigures(): array
    {
        return PlatformAnalyticsFigures::forPlatform($this->now());
    }

    /**
     * Every row of a breakdown panel, as `label => amount`, so a case can name one part.
     *
     * THE ISOLATES ARE STRIPPED. `MoneyText::isolate()` wraps every amount in U+2066..U+2069 so a
     * Western-digit number does not reorder inside an Arabic sentence, which means a naive
     * `assertSame('100.00 USD', ...)` fails against a correct figure with an invisible diff --
     * measured here first time out. `FigureCsv::plain()` makes the same removal for the download.
     */
    private function rowsOf(array $block): array
    {
        $rows = [];

        foreach ($block['rows'] ?? [] as $row) {
            $key = (string) ($row['label'] ?? '');

            if (array_key_exists('detail', $row)) {
                $key .= ' / ' . $row['detail'];
            }

            $rows[$key] = trim(str_replace(
                ["\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"],
                '',
                (string) ($row['count'] ?? '')
            ));
        }

        return $rows;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premise — without these every assertion below could pass against an empty page
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * PREMISE: both facades really answer for all five keys.
     *
     * This is the case that would have been red for the whole of `P05-02`, `P05-03` and `P05-04`,
     * and it is first because every rendering case below is satisfiable by a page that prints a
     * heading over nothing.
     */
    public function test_premise_both_facades_answer_for_all_five_figures(): void
    {
        [, $store] = $this->tenantWithOrder();

        $merchant = $this->merchantFigures($store);
        $operator = $this->operatorFigures();

        foreach (self::KEYS as $key) {
            $this->assertArrayHasKey($key, $merchant,
                "MerchantAnalyticsFigures does not answer for `{$key}`, so the merchant Blade reads "
                . 'a missing key and prints nothing at all -- silently, which is how all five spent '
                . 'three requirement rows being "implemented".');

            $this->assertArrayHasKey($key, $operator,
                "PlatformAnalyticsFigures does not answer for `{$key}`. P05-14 is \"the SAME metrics "
                . 'across tenants\" and its Gap records this omission happening four times.');
        }
    }

    /**
     * PREMISE: every one of the five states a period and a qualifier on both surfaces.
     *
     * A figure that dropped its caveat reads as an improvement and is a regression -- the
     * completion standard says so in those words. `<x-ss.figure>` refuses to render a tile without
     * one, so the tiles are covered by the component; the two PANELS have no such component gate,
     * which is why they are checked here rather than assumed.
     */
    public function test_premise_every_figure_states_a_period_and_a_qualifier(): void
    {
        [, $store] = $this->tenantWithOrder();

        foreach ([['the merchant', $this->merchantFigures($store)], ['the operator', $this->operatorFigures()]] as [$who, $figures]) {
            foreach (self::KEYS as $key) {
                $figure = $figures[$key];

                $period = is_array($figure) ? ($figure['period'] ?? '') : $figure->period();
                $hint = is_array($figure) ? ($figure['hint'] ?? '') : $figure->hint();

                $this->assertNotSame('', trim((string) $period),
                    "{$who} figure `{$key}` states no period, so a reader cannot tell what window "
                    . 'the number covers.');

                $this->assertNotSame('', trim((string) $hint),
                    "{$who} figure `{$key}` carries no disclosure. Every one of these five has at "
                    . 'least one unconditional limit -- §5 excludes part refunds, §10 counts orders '
                    . 'nobody paid for -- so an empty hint means a limit was dropped on the way to '
                    . 'the surface.');
            }
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The merchant's screen
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_merchant_screen_prints_all_five_in_english(): void
    {
        [$merchant, $store] = $this->tenantWithOrder();

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        foreach (array_keys(self::HEADINGS) as $heading) {
            $this->assertStringContainsString($heading, $html,
                "the merchant screen does not print '{$heading}', so the figure behind it reaches "
                . 'no reader however correct its arithmetic is');
        }

        $this->assertNotNull($store->id);
    }

    /**
     * AND IN ARABIC, ASSERTED AS ARABIC.
     *
     * `__()` returns its key, so a case comparing the page against `__('Net money received')` is
     * satisfied by the ENGLISH heading on the Arabic page. These are the literal `ar.json` values.
     */
    public function test_the_merchant_screen_prints_all_five_in_arabic(): void
    {
        [$merchant, $store] = $this->tenantWithOrder();
        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        foreach (self::HEADINGS as $english => $arabic) {
            $this->assertStringContainsString($arabic, $html, sprintf(
                'the Arabic merchant screen does not print %s ("%s"). A missing __() key renders '
                . 'the English string and no error, which is the one localisation defect no status '
                . 'assertion can see.',
                $arabic,
                $english
            ));
        }

        $this->assertNotNull($store->id);
    }

    /**
     * THE TWO PANELS PAIR EVERY AMOUNT WITH ITS OWN ROW HEADER.
     *
     * With two plain `<td>`s a screen reader announces "40.00" with nothing tying it to cash a
     * courier is carrying. `tests/Support/bin/mutate.py` exists because reverting exactly this
     * mutation once read as CAUGHT when the test never saw it.
     */
    public function test_the_two_panels_pair_each_amount_with_its_own_row_header(): void
    {
        [$merchant, $store] = $this->codAwaitingCollection();

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        foreach ([__('Cash on delivery still to collect'), __('Shipping charged')] as $label) {
            $this->assertStringContainsString('<th scope="row">' . $label . '</th>', $html, sprintf(
                'the panel row for "%s" does not carry its label as a row header.',
                $label
            ));
        }

        $this->assertNotNull($store->id);
    }

    /**
     * A PART WITH NOTHING UNDER IT STILL GETS A ROW, AND THE ROW SAYS 0.00 RATHER THAN VANISHING.
     *
     * The two panels print one row per PART, always, and the producer argues why in its own words:
     * *"A part that vanished would read as a part this view does not compute, which is a different
     * claim from 'nothing is outstanding under this heading'."* A merchant who sees two rows where
     * the product has three cannot tell whether the third is zero or unmeasured.
     *
     * SO THIS IS NOT THE `Not available` CASE AND DELIBERATELY DOES NOT ASSERT ONE. A store with no
     * order has nothing outstanding, which is a FACT about the store, not an absence of
     * measurement -- `0.00` states it correctly. The absence branch belongs to a panel with no rows
     * at all, which `<x-ss.breakdown>` renders as the words and which
     * `MerchantAnalyticsScreenTest` already drives on the breakdowns that can reach it. Writing
     * `assertSame([], $rows)` here would have asserted the OPPOSITE of the design and passed only
     * while the design was broken: it is kept as this docblock because the first draft did exactly
     * that and the case was red against correct code.
     */
    public function test_a_part_with_nothing_under_it_still_gets_a_row(): void
    {
        [, $store] = $this->makeTenant();

        $figures = $this->merchantFigures($store);

        foreach ([
            'unpaidOrders' => [
                'Cash on delivery still to collect',
                'Bank transfers awaiting settlement',
                'Unpaid',
            ],
            'shippingAndTax' => [
                'Shipping charged',
                'Tax charged',
            ],
        ] as $key => $parts) {
            $rows = $this->rowsOf($figures[$key]);

            foreach ($parts as $part) {
                $this->assertArrayHasKey(__($part), $rows, sprintf(
                    '`%s` dropped the row for "%s" because there is nothing under it, so a reader '
                    . 'cannot tell a zero from a part this product does not compute.',
                    $key,
                    $part
                ));

                $this->assertStringContainsString('0.00', $rows[__($part)], sprintf(
                    '`%s`\'s "%s" row is present but states no amount.',
                    $key,
                    $part
                ));
            }

            $this->assertNotSame('', trim((string) $figures[$key]['hint']), sprintf(
                '`%s` carries no disclosure, so three zeros read as a measured nothing with no '
                . 'statement of what is excluded from them.',
                $key
            ));
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The figures themselves, through their real doors
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * §3 IS SPLIT BY WHY, AND THE PANEL PRINTS NO TOTAL.
     *
     * `UnpaidOrders`' own docblock: *"Collapsing them is how a COD book looks like bad debt."* Cash
     * a courier is carrying is not an order nobody has paid for, and a merchant who reads one as
     * the other writes off money that is on its way to them.
     */
    public function test_money_outstanding_is_split_by_why_and_the_panel_prints_no_total(): void
    {
        [, $store] = $this->codAwaitingCollection();

        $rows = $this->rowsOf($this->merchantFigures($store)['unpaidOrders']);

        $this->assertArrayHasKey(__('Cash on delivery still to collect'), $rows,
            '§3 lost the row that distinguishes cash a courier is carrying from a bad debt.');

        $this->assertStringContainsString('100.00', $rows[__('Cash on delivery still to collect')],
            'the COD order is not in the row it belongs to.');

        $this->assertStringContainsString('0.00', (string) ($rows[__('Unpaid')] ?? ''),
            'a COD order awaiting collection is also being counted as an order nobody has paid '
            . 'for, which is the double count §3 exists to prevent.');

        $this->assertStringNotContainsString('100.00', (string) ($rows[__('Unpaid')] ?? ''),
            'the same money is in two of §3\'s three rows, so a merchant adding what they see '
            . 'double-counts it.');

        $this->assertArrayNotHasKey(__('Total'), $rows,
            '§3 must print no total: the three parts are three different facts and adding them '
            . 'produces a number that answers no question.');
    }

    /** §4 and §5 through their real doors, on the merchant's own tiles. */
    public function test_a_cancellation_and_a_settled_refund_reach_their_tiles(): void
    {
        [, $cancelStore, $cancelOrder] = $this->tenantWithOrder();

        $answer = Order::order_status_change([
            'order_id' => $cancelOrder->id,
            'order_status' => 'cancel',
        ]);

        $this->assertSame('success', $answer['status'] ?? null,
            'the engine refused the cancel, so nothing was measured');

        $cancelled = $this->merchantFigures($cancelStore)['cancellations'];

        $this->assertStringContainsString('100.00', (string) $cancelled->value(),
            '§4 does not reach the tile: a merchant reading "Value of cancelled orders" is shown '
            . 'nothing for an order the engine really cancelled.');

        [, $refundStore, $refundOrder] = $this->tenantWithOrder(['delivered_status' => 1]);

        $this->assertTrue(
            app(OrderEntitlementReversal::class)->reverse($refundOrder, OrderEntitlementReversal::REASON_REFUNDED),
            'the reversal engine refused, so no money moved and nothing was measured'
        );

        $refunded = $this->merchantFigures($refundStore)['refundsPaid'];

        $this->assertStringContainsString('100.00', (string) $refunded->value(),
            '§5 does not reach the tile: money that really left the wallet is shown to nobody.');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Tenancy — the analytics layer's scope is caller-supplied BY DESIGN, which is where the leaks
     * have come from
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * ANOTHER STORE'S MONEY IS IN NONE OF THE FIVE.
     *
     * `Order` is NOT in `config/tenancy.php`'s `scoped_models` and `null_tenant => 'open'` adds no
     * predicate when no tenant resolves, so none of these five is protected by a global scope: each
     * is predicated at the call site or not at all. That is the condition CLAUDE.md names as the
     * source of four separate defects, so it is asserted rather than assumed -- and asserted on all
     * five at once, because they take their scope from three different records.
     */
    public function test_another_stores_money_is_in_none_of_the_five(): void
    {
        [, $mine] = $this->tenantWithOrder([
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'final_price' => 10.00,
            'product_price' => 10.00,
        ]);

        [, $theirs] = $this->tenantWithOrder([
            'payment_type' => 'cod',
            'payment_status' => 'Unpaid',
            'final_price' => 7777.00,
            'product_price' => 7777.00,
        ]);

        $figures = $this->merchantFigures($mine);

        $rendered = json_encode($this->rowsOf($figures['unpaidOrders']), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('7777', (string) $rendered,
            "store {$theirs->id}'s outstanding money is inside store {$mine->id}'s §3 panel");

        foreach (['cancellations', 'refundsPaid', 'netReceipts'] as $key) {
            $this->assertStringNotContainsString('7777', (string) $figures[$key]->value(),
                "another store's money is inside this store's `{$key}` tile");
        }

        $this->assertStringNotContainsString('7777', json_encode($this->rowsOf($figures['shippingAndTax']), JSON_UNESCAPED_UNICODE) ?: '',
            "another store's charges are inside this store's §10 panel");
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The operator's screen, and both downloads
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_operator_screen_prints_all_five_in_both_languages(): void
    {
        $this->tenantWithOrder();

        $operator = $this->makePlatformAdmin();

        foreach (['en' => array_keys(self::HEADINGS), 'ar' => array_values(self::HEADINGS)] as $locale => $headings) {
            /* THE OPERATOR'S OWN `language` COLUMN, NOT `app()->setLocale()`. `SetLocate` runs on
               every panel request and re-reads the locale from `auth()->user()->language`, so a
               locale set in the test body is overwritten before the first Blade renders -- measured
               here: `app()->getLocale()` reads `en` again after the response, the page is English,
               and a case asserting `__($heading)` is then satisfied by the ENGLISH heading because
               `__()` was also evaluated at `en`. That is a bilingual assertion that never tests the
               second language, and it is how the operator screen's existing Arabic case passes. */
            $operator->language = $locale;
            $operator->save();

            $html = $this->actingAs($operator->fresh())->get(self::OPERATOR_URI)->assertStatus(200)->getContent();

            foreach ($headings as $heading) {
                $this->assertStringContainsString($heading, $html,
                    "the {$locale} operator screen does not print '{$heading}'");
            }
        }
    }

    /**
     * BOTH DOWNLOADS CARRY ALL FIVE.
     *
     * A figure on a screen and not in the file is the same omission one surface sideways, and the
     * export is the surface a merchant actually keeps: `FigureCsv` repeats the period and the
     * disclosure on every row precisely so a row cannot be read out of context.
     */
    public function test_both_downloads_carry_the_five_labels(): void
    {
        [$merchant, $store] = $this->codAwaitingCollection();

        $mine = $this->actingAs($merchant->fresh())->get('/analytics/export')->assertStatus(200)->getContent();

        $operator = $this->makePlatformAdmin();
        $theirs = $this->actingAs($operator->fresh())->get('/platform/analytics/export')->assertStatus(200)->getContent();

        foreach (array_keys(self::HEADINGS) as $heading) {
            $this->assertStringContainsString($heading, $mine,
                "the merchant download does not name '{$heading}', so the screen and the file "
                . 'disagree about what this product reports');

            $this->assertStringContainsString($heading, $theirs,
                "the operator download does not name '{$heading}'");
        }

        $this->assertNotNull($store->id);
    }

    /**
     * AND THE ROWS REALLY TRAVEL, not just the labels.
     *
     * A heading in a file with no row under it is the export equivalent of a panel with no table:
     * `FigureCsv::breakdownRows()` writes one row per part, so a reader can tell "nothing is
     * outstanding" from "this product does not say".
     */
    public function test_the_merchant_download_carries_the_outstanding_amount_itself(): void
    {
        [$merchant, $store] = $this->codAwaitingCollection();

        $csv = $this->actingAs($merchant->fresh())->get('/analytics/export')->assertStatus(200)->getContent();

        $this->assertMatchesRegularExpression(
            '/' . preg_quote(__('Cash on delivery still to collect'), '/') . '.*100\.00/u',
            $csv,
            'the download names the row and not its amount, so the file states a heading over '
            . 'nothing'
        );

        $this->assertNotNull($store->id);
        $this->assertNotNull(DB::table('store_order_financials')->count());
    }
}
