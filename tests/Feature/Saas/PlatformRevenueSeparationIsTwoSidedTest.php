<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-192 / SAAS-007 — THE SEPARATION HAS TWO SIDES, AND ONLY ONE OF THEM SAID SO.
 * =================================================================================================
 *
 * The recovered requirement is «فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار» — *separate
 * platform revenue (MRR/ARR) from GMV and merchant sales*. That is the whole authoritative text:
 * one sentence, from `docs/development/master-plan/DECISION-ID-REGISTER.md`'s SAAS table, row 7.
 * Its verb is **separate**, and a separation between two screens is only stated when BOTH of them
 * state it.
 *
 * WHAT WAS MEASURED BEFORE THIS FILE EXISTED. `superadmin/platform_revenue.blade.php` names the
 * other screen twice — "This is NOT what shoppers pay merchants … reported separately on the
 * platform analytics screen", plus a link — and `PlatformRevenueScreenTest::test_the_page_says_
 * that_merchant_sales_are_a_different_figure` asserts it. `platform/analytics.blade.php` said
 * **nothing at all** about the platform's own revenue: an operator landing there read a
 * cross-tenant money figure ("Payments collected across all stores") with nothing telling them it
 * is not what Store Syria earns. One-way labelling is how the two eventually get added, which is
 * the single failure mode this requirement exists to prevent.
 *
 * ================== TWO CLAIMS, AND THEY ARE DIFFERENT CLAIMS ==================
 *
 * 1. EACH SCREEN SAYS WHAT IT IS NOT, AND WHERE THE OTHER KIND OF MONEY IS REPORTED — in English
 *    and in Arabic, because an undeclared `__()` key renders in English on the Arabic page while
 *    every "the sentence is present" assertion still passes against the English arm.
 *
 * 2. NEITHER SCREEN'S FIGURES CONTAIN THE OTHER'S MONEY. A screen can carry every disclaimer and
 *    still add a plan payment into a GMV. `PlatformRevenueScreenTest` drives a shopper's 5,000
 *    payment at the revenue screen; the CONVERSE — a merchant's plan payment to the platform
 *    appearing in the operator's merchant-sales figures — had no test at all, and is asserted here
 *    with an amount chosen to be unmistakable.
 *
 * NO FIGURE IS ASSERTED FROM A DISCLAIMER. The sentences are the requirement's own statement of
 * separation; the amounts are the requirement's substance. Both are driven.
 */
final class PlatformRevenueSeparationIsTwoSidedTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const REVENUE = '/platform/revenue';

    private const ANALYTICS = '/platform/analytics';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /**
     * An operator whose panel language is `$language`.
     *
     * `flushCache()` and `Cache::forget('admin_details')` for CLAUDE.md's reason: `User` is
     * `Cachable` and several handlers memoise the platform admin for an hour, so a fixture created
     * mid-run is otherwise not the row the request reads.
     */
    private function operator(string $language): User
    {
        $operator = $this->makePlatformAdmin(['language' => $language]);
        $this->makeStore($operator, ['default_language' => $language]);
        (new User)->flushCache();
        Cache::forget('admin_details');

        return User::find($operator->id);
    }

    /**
     * The rendered body with whitespace collapsed.
     *
     * NOT `strip_tags()`: CLAUDE.md records it reading the merchant layout's inline `i < n`
     * comparisons as tag openings and discarding 80,007 bytes down to 18,679, which silently
     * inverts an absence assertion.
     */
    private function body(User $principal, string $uri): string
    {
        $response = $this->actingAs($principal)->get($uri);

        $this->assertSame(200, $response->getStatusCode(),
            $uri . ' did not render for the platform operator (HTTP ' . $response->getStatusCode()
            . '), so nothing below measured the page it is about.');

        return (string) preg_replace('/\s+/', ' ', str_replace(
            ["\u{2066}", "\u{2069}"],
            '',
            (string) $response->getContent()
        ));
    }

    private function makePlan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Plan ' . $this->uniqueFixtureRef(),
            'price' => 100,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 10,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => '',
            'trial' => 0,
            'trial_days' => 0,
        ], $attributes));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. Both screens state the separation, in both languages
     * ---------------------------------------------------------------------------------------------
     */

    #[Test]
    public function test_the_merchant_sales_screen_says_it_is_not_the_platforms_own_revenue(): void
    {
        $body = $this->body($this->operator('en'), self::ANALYTICS);

        $this->assertStringContainsString('Payments collected', $body,
            'premise: the cross-tenant merchant-sales screen really rendered, so the assertions '
            . 'below are about the page that carries the money this requirement separates');

        $this->assertStringContainsString('NOT Store Syria', $body,
            'the operator\'s merchant-sales screen does not say that its money is not the '
            . 'platform\'s own revenue. SAAS-007 is a separation and a separation stated on only '
            . 'one of the two screens is not stated.');

        $this->assertStringContainsString('MRR and ARR', $body,
            'the screen does not name the figures the platform\'s own revenue is reported as, so '
            . 'an operator cannot tell which of the two kinds of money they are looking at');

        $this->assertStringContainsString(route('platform.revenue'), $body,
            'the screen does not say WHERE the platform\'s own revenue is reported instead');
    }

    #[Test]
    public function test_the_platform_revenue_screen_says_it_is_not_merchant_sales(): void
    {
        $body = $this->body($this->operator('en'), self::REVENUE);

        $this->assertStringContainsString('NOT what shoppers pay merchants', $body,
            'the platform revenue screen stopped distinguishing itself from merchant sales');

        $this->assertStringContainsString(route('platform.analytics'), $body,
            'the platform revenue screen does not say where merchant sales are reported instead');
    }

    /**
     * AND BOTH SENTENCES REACH AN ARABIC OPERATOR.
     *
     * ASSERTED ON ARABIC TEXT AND NOT ON `dir="rtl"`: the direction comes from the layout, so an
     * Arabic page whose body printed nothing but English is still `rtl` — which is exactly what an
     * undeclared `__()` key produces. The English arms above and this one together separate "the
     * chrome flipped" from "the screen speaks Arabic".
     */
    #[Test]
    public function test_both_separations_are_stated_in_arabic(): void
    {
        $analytics = $this->body($this->operator('ar'), self::ANALYTICS);

        $this->assertStringContainsString('ليست إيراد Store Syria', $analytics,
            'the merchant-sales screen does not state the separation in Arabic, so the key is '
            . 'undeclared and the Arabic page carries the English sentence');

        $revenue = $this->body($this->operator('ar'), self::REVENUE);

        $this->assertStringContainsString('ليس ما يدفعه المشترون للتجار', $revenue,
            'the platform revenue screen does not state the separation in Arabic');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. Neither screen's figures hold the other's money
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * A MERCHANT'S PLAN PAYMENT TO STORE SYRIA MUST NOT APPEAR IN THE MERCHANT-SALES FIGURES.
     *
     * The converse of `PlatformRevenueScreenTest::test_a_merchants_sale_does_not_appear_on_the_
     * platform_revenue_screen`, which had no counterpart. 7,777 is chosen to be unmistakable: if
     * it reaches this page at all it is because something read `plan_orders`, which this screen
     * must never do.
     *
     * WITH A POSITIVE CONTROL, because an absence assertion on a page that failed to render its
     * money section would hold for the wrong reason: a real store sale of 4,321 is driven through
     * the same request and asserted PRESENT.
     */
    #[Test]
    public function test_a_plan_payment_to_the_platform_is_not_in_the_merchant_sales_figures(): void
    {
        $plan = $this->makePlan(['price' => 7777, 'duration' => 'Month']);
        [$merchant, $store] = $this->makeTenant();

        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = CarbonImmutable::now()->addMonth()->format('Y-m-d');
        $merchant->save();

        $order = new PlanOrder();
        $order->forceFill([
            'order_id' => 'PO-' . $this->uniqueFixtureRef(),
            'user_id' => $merchant->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'price' => 7777,
            'price_currency' => 'USD',
            'txn_id' => 'TXN-' . $this->uniqueFixtureRef(),
            'payment_type' => 'Stripe',
            'payment_status' => 'succeeded',
            'is_refund' => 0,
        ])->save();

        /* The positive control: a real shopper payment to this merchant, which this screen MUST
           report. Written the way PlatformRevenueScreenTest writes one, through the financial row
           the metric layer reads. */
        $storeOrder = $this->makeOrder($store, ['order_date' => CarbonImmutable::now()->subDay()]);

        DB::table('store_order_financials')->where('order_id', $storeOrder->id)->update([
            'payment_status' => 'paid',
            'currency_code' => 'USD',
            'paid_amount' => 4321.00,
            'remaining_amount' => 0.00,
            'paid_at' => CarbonImmutable::now()->subDay(),
        ]);

        $body = $this->body($this->operator('en'), self::ANALYTICS);

        $this->assertStringContainsString('4,321.00', $body,
            'premise: the merchant-sales screen did not report the shopper payment at all, so the '
            . 'absence asserted next would hold whatever the screen read');

        $this->assertStringNotContainsString('7,777.00', $body,
            'a merchant\'s PLAN payment — what they pay Store Syria — reached the operator\'s '
            . 'merchant-sales screen. Separating the two is the whole of SAAS-007.');
    }
}
