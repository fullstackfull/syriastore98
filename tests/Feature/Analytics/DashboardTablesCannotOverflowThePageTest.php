<?php

namespace Tests\Feature\Analytics;

use App\Models\Customer;
use App\Support\Loyalty\LoyaltyLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Shetabit\Visitor\Models\Visit;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-17` — THE ONE HALF OF "RESPONSIVE" THAT CAN BE MEASURED WITHOUT A BROWSER.
 * =================================================================================================
 *
 * `P05-17` is *"responsive premium dashboards"*. Its sibling `P05-16` has the four-combination
 * capture of both Phase 05 dashboards — `/analytics` and `/platform/analytics`, AR/EN × light/dark,
 * zero contrast failures — but every one of those eight shots was taken at **viewport 1440×900**
 * (`evidence/p5-r8-four-combinations-2026-11-24/README.md` states the viewport in its first
 * sentence). So the *bilingual* and *contrast* halves of this requirement are measured and the
 * **narrow-viewport half is not**, and nothing in the suite holds it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS TEST CLAIMS, AND WHAT IT DOES NOT
 * -------------------------------------------------------------------------------------------------
 *
 * It claims ONE property: every data table these two screens render sits inside a horizontally
 * scrollable wrapper, so the table cannot force the PAGE to scroll sideways at phone width. That is
 * the single failure a rows-shaped figure causes on a narrow screen, and it is a property of the
 * markup, which is why it can be asserted here.
 *
 * **It is not a measurement of the rendered layout.** No width is computed, no media query is
 * evaluated and no viewport exists in a PHPUnit run. A narrow-viewport capture is still owed and is
 * still blocked by the environment — this file does not discharge it and must not be read as doing
 * so. What it does is stop the property silently decaying between captures, which is exactly what
 * happened to this pair of screens on the bilingual axis: seven `__()` keys were undeclared for
 * days and rendered English on the Arabic page until `AnalyticsMessagesAreDeclaredTest` was written.
 *
 * -------------------------------------------------------------------------------------------------
 * IT READS THE DOM, NOT THE SOURCE, AND THAT IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 * A source grep over a Blade file answers *"does the string `table-responsive` appear anywhere in
 * this file"* — which CLAUDE.md records as the shape that let a 44px mutation survive, because
 * another component in the same stylesheet carried the same rule. Worse here: a table emitted by a
 * component would be invisible to the grep entirely, and the wrapper could sit around the WRONG
 * table while a second one overflows. The ancestor relation is the property, so the ancestor
 * relation is what is asserted, on the real response body.
 *
 * `json_encode` escapes non-ASCII, so Arabic read out of a raw body finds nothing while the Arabic
 * sits there escaped — the trap `ReportExportsCarryTheScreensCaveatTest` records. Nothing here
 * matches on Arabic text, but the DOM is loaded with the UTF-8 prologue for the same reason.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIXTURE POPULATES EVERY BREAKDOWN, BECAUSE AN EMPTY ONE PRINTS NO TABLE AT ALL
 * -------------------------------------------------------------------------------------------------
 *
 * Both screens render `<p>Not available</p>` instead of a table when a breakdown has no rows. So a
 * bare fixture gives a page with ZERO tables, every assertion below passes over nothing, and the
 * test reads green while covering none of the surface. The premise therefore counts the tables it
 * found and names the floor: **four** on the merchant screen and **five** on the operator's.
 *
 * BOTH FLOORS WERE MEASURED AND BOTH WERE WRONG IN THE FIRST DRAFT, which is the whole argument for
 * printing them. The operator floor was reached only after the visit fixture was corrected (see
 * `logVisit()`), and the merchant floor was set at **two** from counting the `table-responsive`
 * blocks in `analytics/index.blade.php` — and that is a count of the WRONG THING. Those two blocks
 * are the *Scheduled exports* list and the five-breakdown LOOP; the loop emits one table per
 * populated breakdown from a single block, and the schedules list renders nothing without a saved
 * schedule. The real page carries four figure tables (devices, referring pages, orders by channel,
 * loyalty points; campaign traffic is empty in this fixture). A mutation caught it: removing the
 * wrapper from the first block SURVIVED, because that table never rendered. Keyed on markup
 * occurrences rather than on what the page emits — the census failure the project skill lists
 * first, inside a test written to hold a property of the page.
 */
final class DashboardTablesCannotOverflowThePageTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MERCHANT_URI = '/analytics';

    private const PLATFORM_URI = '/platform/analytics';

    /** The wrapper Bootstrap gives a table so it scrolls inside its own box. */
    private const WRAPPER = 'table-responsive';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    private function customerIn(int $storeId): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => $storeId,
        ]);
    }

    /**
     * A visit row whose own date is the point, so Eloquent must not stamp it with "now".
     *
     * BUILT FIELD BY FIELD, as `PlatformAnalyticsScreenTest::logVisit()` does, and a mass
     * `Visit::create()` is NOT equivalent -- measured here: the same six attributes passed to
     * `create()` produced a row the devices breakdown could not see at all, so the operator page
     * came back with FOUR tables instead of five and the premise below caught it. That is this
     * file's premise doing its job before any assertion of its own was reached.
     */
    private function logVisit(int $storeId, string $device = 'Desktop'): void
    {
        $when = CarbonImmutable::now()->subDays(2);

        $visit = new Visit();
        $visit->timestamps = false;
        $visit->store_id = $storeId;
        $visit->device = $device;
        $visit->url = 'https://example.test/shop';
        $visit->referer = 'https://search.example/?q=shoes';
        $visit->created_at = $when;
        $visit->updated_at = $when;
        $visit->save();
    }

    /** A paid order, so the money and channel breakdowns have rows. */
    private function paidOrder($store, string $currency = 'USD'): void
    {
        $order = $this->makeOrder($store, [
            'order_date' => CarbonImmutable::now()->subDays(2),
            'order_source' => 'storefront',
        ]);

        DB::table('store_order_financials')->where('order_id', $order->id)->update([
            'payment_status' => 'paid',
            'currency_code' => $currency,
            'paid_amount' => 120.00,
            'remaining_amount' => 0.00,
            'paid_at' => CarbonImmutable::now()->subDays(2),
        ]);
    }

    private function loyaltyMovement(int $storeId, int $customerId): void
    {
        Carbon::setTestNow(CarbonImmutable::now()->subDays(2));

        try {
            LoyaltyLedger::record(
                storeId: $storeId,
                customerId: $customerId,
                kind: LoyaltyLedger::EARN,
                delta: 12.0,
                balanceBefore: 0.0,
                balanceAfter: 12.0,
                source: 'fixture',
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Every `<table>` in the body, with whether it has a `table-responsive` ancestor.
     *
     * @return list<array{outer: string, wrapped: bool}>
     */
    private function tablesOf(string $html): array
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $found = [];

        foreach ($document->getElementsByTagName('table') as $table) {
            $wrapped = false;

            for ($node = $table->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
                $classes = preg_split('/\s+/', (string) $node->getAttribute('class')) ?: [];

                if (in_array(self::WRAPPER, $classes, true)) {
                    $wrapped = true;

                    break;
                }
            }

            $caption = $table->getElementsByTagName('caption');

            $found[] = [
                'outer' => trim($caption->length > 0 ? (string) $caption->item(0)->textContent : $table->getNodePath()),
                'wrapped' => $wrapped,
            ];
        }

        return $found;
    }

    public function test_every_table_on_the_merchant_dashboard_scrolls_inside_its_own_box(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->logVisit((int) $store->id);
        $this->paidOrder($store);
        $this->loyaltyMovement((int) $store->id, (int) $customer->id);

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        $tables = $this->tablesOf($html);

        $this->assertGreaterThanOrEqual(4, count($tables),
            'Premise failed: fewer than the four figure tables this screen emits with devices, '
            . 'referring pages, orders by channel and loyalty points populated. An empty breakdown '
            . 'renders "Not available" and no table at all, so this case would otherwise pass over '
            . 'a page with nothing to measure -- and a floor of two let a mutation survive.');

        foreach ($tables as $table) {
            $this->assertTrue($table['wrapped'], sprintf(
                'The table "%s" on %s has no .%s ancestor, so at phone width it widens the PAGE '
                . 'instead of scrolling inside its own box -- the one way a rows-shaped figure '
                . 'breaks a narrow layout. This is the source half of P05-17 only: no width is '
                . 'measured here and a narrow-viewport capture is still owed.',
                $table['outer'],
                self::MERCHANT_URI,
                self::WRAPPER
            ));
        }
    }

    public function test_every_table_on_the_operator_dashboard_scrolls_inside_its_own_box(): void
    {
        $operator = $this->makePlatformAdmin();

        [, $store] = $this->makeTenant();
        $customer = $this->customerIn((int) $store->id);

        $this->logVisit((int) $store->id);
        $this->paidOrder($store);
        $this->loyaltyMovement((int) $store->id, (int) $customer->id);

        $html = $this->actingAs($operator->fresh())->get(self::PLATFORM_URI)->assertStatus(200)->getContent();

        $tables = $this->tablesOf($html);

        $this->assertGreaterThanOrEqual(5, count($tables),
            'Premise failed: fewer than the five tables this screen emits with payments, profit, '
            . 'orders by channel, devices and loyalty points all populated. A breakdown with no '
            . 'rows renders "Not available" and no table, so a thin fixture makes this case '
            . 'measure a page that has nothing on it.');

        foreach ($tables as $table) {
            $this->assertTrue($table['wrapped'], sprintf(
                'The table "%s" on %s has no .%s ancestor. This screen is the one a single person '
                . 'reads, so a sideways page scroll here is not caught by anybody else.',
                $table['outer'],
                self::PLATFORM_URI,
                self::WRAPPER
            ));
        }
    }

    /**
     * THE INSTRUMENT IS PROVED AGAINST A KNOWN-BAD INPUT, in the same case rather than in a note.
     *
     * `assertTrue($wrapped)` over a list is satisfied by an empty list and by a reader that always
     * answers true, and both of those read as a pass. CLAUDE.md records a contrast harness
     * reporting four INERT readings because its walk never visited the element it was given. So the
     * reader is handed one wrapped table and one bare one and must say so.
     */
    public function test_the_reader_really_can_tell_a_wrapped_table_from_a_bare_one(): void
    {
        $tables = $this->tablesOf(
            '<html><body>'
            . '<div class="row"><div class="table-responsive"><table><caption>wrapped</caption>'
            . '<tbody><tr><td>1</td></tr></tbody></table></div></div>'
            . '<div class="row"><table><caption>bare</caption><tbody><tr><td>2</td></tr></tbody>'
            . '</table></div>'
            . '</body></html>'
        );

        $this->assertCount(2, $tables, 'the reader did not find both tables of the control');
        $this->assertSame(['wrapped' => true, 'bare' => false], [
            $tables[0]['outer'] => $tables[0]['wrapped'],
            $tables[1]['outer'] => $tables[1]['wrapped'],
        ], 'the reader cannot distinguish a wrapped table from a bare one, so a green run above '
            . 'proves nothing about either screen.');
    }
}
