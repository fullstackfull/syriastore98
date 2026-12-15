<?php

namespace Tests\Feature\Marketing;

use App\DataTables\CouponDataTable;
use App\Models\Coupon;
use App\Models\Store;
use App\Models\User;
use App\Support\Metrics\MetricCaveat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-001` (d) — THE REDEMPTION COUNT WHERE A MERCHANT WOULD LOOK FOR IT.
 * =================================================================================================
 *
 * The figure is {@see \App\Support\Metrics\CouponRedemptionsByCoupon} and is tested on its own.
 * This file is about the SURFACE: before it, the coupon list showed a coupon's name, code,
 * discount, limit, expiry and status — everything about what the coupon IS and nothing about
 * whether anybody used it. A merchant could read `coupon_limit` ("50") and had no way to learn that
 * 3 had been taken.
 *
 * NOT THROUGH THE RENDERED TABLE, for the reason `CouponListShowsItsStatusTest` records: the list
 * is a yajra DataTable whose body is fetched by JavaScript, so a page GET renders chrome and no
 * rows. The column's own closure is driven directly and the declared set is read from
 * `getColumns()`. The page GET is used for the one thing that IS in the HTML — the sentence saying
 * what the counts cover.
 *
 * THE COVERAGE SENTENCE IS NOT DECORATION AND HAS ITS OWN CASES. A count whose basis is not stated
 * is the thing `PHASE-05-METRIC-DEFINITIONS.md` exists to prevent: "4" means different things for a
 * store whose redemption record is complete and for one whose record starts in November. The
 * wording is `MetricCaveat`'s, so this screen and the analytics screen say the same sentence about
 * the same subject and a translator has one string.
 *
 * NO RATE IS ASSERTED ANYWHERE, because none is built: the traceability row withholds rate figures
 * until a denominator is defined. `test_the_list_states_no_rate()` pins that, so a later slice
 * cannot quietly divide the count by `coupon_limit` and call it a redemption rate.
 */
final class CouponListShowsRedemptionsTest extends SecurityTestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        [$merchant, $store] = $this->makeTenant();
        $this->store = $store;
        $this->merchant = User::find($merchant->id);
        $this->grantPermission($this->merchant, 'Manage Coupon');
        $this->actingAs($this->merchant);
    }

    /** `Coupon::$fillable` has no `store_id`, so it is assigned rather than mass-assigned. */
    private function coupon(Store $store): Coupon
    {
        $coupon = new Coupon();
        $coupon->coupon_name = 'C-' . $this->uniqueFixtureRef();
        $coupon->coupon_code = strtoupper($this->uniqueFixtureRef());
        $coupon->coupon_type = 'percentage';
        $coupon->discount_amount = 10.0;
        $coupon->coupon_limit = 50;
        $coupon->coupon_expiry_date = '2099-01-01';
        $coupon->status = 1;
        $coupon->store_id = $store->id;
        $coupon->save();
        (new Coupon)->flushCache();

        return $coupon;
    }

    /** A discounted order for `$store`, with one detail row per entry in `$couponIds`. */
    private function redemption(Store $store, ?string $date, array $couponIds): void
    {
        $order = $this->makeOrder($store, ['coupon_price' => 10.00, 'order_date' => $date]);

        foreach ($couponIds as $couponId) {
            DB::table('order_coupon_details')->insert([
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'coupon_id' => $couponId,
                'coupon_name' => 'X', 'coupon_code' => 'X',
                'coupon_discount_type' => 'percentage', 'coupon_discount_number' => 10,
                'coupon_discount_amount' => 10.00, 'coupon_final_amount' => 90.00,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** The cells the list would send to the browser, keyed by column name. */
    private function rowFor(Coupon $coupon): array
    {
        $request = Request::create('/', 'GET', []);
        app()->instance('request', $request);

        $table = new CouponDataTable();
        $rows = $table->dataTable($table->query(new Coupon()))->toJson()->getData(true)['data'];

        $match = collect($rows)->firstWhere('id', $coupon->id);

        $this->assertNotNull(
            $match,
            'premise: the coupon under test is not in the list this store is served, so nothing '
            . 'below measures a column'
        );

        return $match;
    }

    public function test_the_list_declares_a_redemptions_column(): void
    {
        $declared = collect((new CouponDataTable())->getColumns())
            ->map(fn ($column) => $column->name)
            ->all();

        $this->assertContains(
            'redemptions',
            $declared,
            'the coupon list shows what each coupon IS and nothing about whether it was used: a '
            . 'merchant can read the limit and cannot read how much of it has gone'
        );
    }

    public function test_a_redeemed_coupon_shows_how_many_orders_used_it(): void
    {
        $coupon = $this->coupon($this->store);

        $this->redemption($this->store, '2026-11-01', [(int) $coupon->id]);
        $this->redemption($this->store, '2026-11-02', [(int) $coupon->id]);

        $this->assertSame('2', (string) ($this->rowFor($coupon)['redemptions'] ?? ''));
    }

    public function test_an_unused_coupon_shows_zero_when_the_store_record_is_complete(): void
    {
        $used = $this->coupon($this->store);
        $unused = $this->coupon($this->store);

        $this->redemption($this->store, '2026-11-01', [(int) $used->id]);

        $this->assertSame('0', (string) ($this->rowFor($unused)['redemptions'] ?? ''));
    }

    public function test_the_count_is_this_stores_own(): void
    {
        $coupon = $this->coupon($this->store);

        [, $neighbour] = $this->makeTenant();

        $this->redemption($this->store, '2026-11-01', [(int) $coupon->id]);
        /* The neighbour's orders naming THIS store's coupon id: the shape a missing tenant
           predicate would add to the count. `order_coupon_details` has no `store_id` of its own,
           so the predicate can only come from the order. */
        $this->redemption($neighbour, '2026-11-02', [(int) $coupon->id]);
        $this->redemption($neighbour, '2026-11-03', [(int) $coupon->id]);

        $this->assertSame('1', (string) ($this->rowFor($coupon)['redemptions'] ?? ''));
    }

    public function test_a_store_with_nothing_countable_shows_not_available_and_never_zero(): void
    {
        $coupon = $this->coupon($this->store);

        // Undated discounted orders with no detail rows: there is no period to state.
        $this->redemption($this->store, null, []);
        $this->redemption($this->store, null, []);

        $cell = (string) ($this->rowFor($coupon)['redemptions'] ?? '');

        $this->assertSame(
            __('Not available'),
            $cell,
            'a 0 here would tell the merchant this coupon has never been used, which is not what '
            . 'the data says: the store has no redemption records to count at all'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The sentence that says what the number covers
     * ---------------------------------------------------------------------------------------------
     */

    private function screen(): string
    {
        $response = $this->actingAs($this->merchant)->get('/coupon');

        $this->assertSame(200, $response->status(), 'premise: the coupon list did not render');

        return (string) $response->getContent();
    }

    public function test_a_complete_record_says_the_counts_cover_every_recorded_order(): void
    {
        $coupon = $this->coupon($this->store);
        $this->redemption($this->store, '2026-11-01', [(int) $coupon->id]);

        $html = $this->screen();

        $this->assertStringContainsString(
            __('Redemptions count every order this store has on record with the coupon applied.'),
            $html
        );
        $this->assertStringNotContainsString(
            MetricCaveat::message(MetricCaveat::COUPON_REDEMPTION_COVERAGE),
            $html,
            'a complete record was given a caveat it does not need, and a merchant taught to '
            . 'ignore caveats is worse off than one who gets none'
        );
    }

    public function test_a_partly_recorded_store_is_told_where_the_counts_start(): void
    {
        $coupon = $this->coupon($this->store);
        $this->redemption($this->store, '2026-11-01', []);          // unrecorded
        $this->redemption($this->store, '2026-11-05', [(int) $coupon->id]);

        $html = $this->screen();

        $this->assertStringContainsString(
            MetricCaveat::message(MetricCaveat::COUPON_REDEMPTION_COVERAGE),
            $html,
            'the counts start on 2 November and the screen does not say so'
        );
        $this->assertStringContainsString(
            \App\Models\Utility::dateFormat('2026-11-02'),
            $html,
            'the caveat names a date that is not shown, so the merchant cannot act on it'
        );
    }

    public function test_an_uncountable_store_is_told_why_rather_than_shown_a_blank(): void
    {
        $this->coupon($this->store);
        $this->redemption($this->store, null, []);

        $this->assertStringContainsString(
            MetricCaveat::message(MetricCaveat::COUPON_REDEMPTION_UNRELIABLE),
            $this->screen()
        );
    }

    /**
     * BOTH LANGUAGES, THROUGH THE TRANSLATOR AND NOT AGAINST A LITERAL.
     *
     * A key present in `en.json` and missing from `ar.json` renders IDENTICALLY in both, which is
     * the one failure mode no source census can see — `CouponListShowsItsStatusTest` records the
     * same rule for the status badge. So the case refuses equal renderings rather than asserting a
     * string, and it checks the page's own direction, because the admin side follows the locale
     * (there is no SITE_RTL setting on this side).
     *
     * `ss-dt-num` CARRIES THE COLUMN'S ALIGNMENT AND IS LOGICAL (`text-align: end`, asserted in
     * `store-syria-ds.css`'s own comment: *"a physical side strands the money column on the wrong
     * side of every Arabic table"*), so the count mirrors with the page and nothing here needs a
     * direction exception.
     */
    public function test_the_coverage_sentence_is_bilingual_and_the_page_mirrors(): void
    {
        $coupon = $this->coupon($this->store);
        $this->redemption($this->store, '2026-11-01', [(int) $coupon->id]);

        $key = 'Redemptions count every order this store has on record with the coupon applied.';

        /*
         * THE PREMISE, AND THE FIRST DRAFT OF THIS CASE FAILED WITHOUT IT, against a translation
         * that was present all along: it called `__()` with no locale AFTER driving the request,
         * and the request's own `setlocate` middleware had already put the container's locale back.
         * `__($key, [], 'ar')` asks the translator directly and cannot be moved by a middleware.
         */
        $arabicSentence = __($key, [], 'ar');

        $this->assertNotSame(
            $key,
            $arabicSentence,
            'the coverage sentence has no `ar.json` entry, so an Arabic merchant reads English '
            . 'inside an RTL page -- and the key renders IDENTICALLY in both languages, which is '
            . 'the one failure mode no source census can see'
        );
        $this->assertNotSame(
            'Redemptions',
            __('Redemptions', [], 'ar'),
            'the column heading has no Arabic translation'
        );

        foreach (['en' => $key, 'ar' => $arabicSentence] as $language => $expected) {
            $this->merchant->language = $language;
            $this->merchant->save();
            (new User)->flushCache();

            $html = $this->actingAs(User::find($this->merchant->id))->get('/coupon');

            $this->assertSame(200, $html->status(), 'premise: the coupon list did not render');

            $body = (string) $html->getContent();

            $this->assertStringContainsString('lang="' . $language . '"', $body);
            $this->assertStringContainsString(
                $language === 'ar' ? 'dir="rtl"' : 'dir="ltr"',
                $body,
                'the coupon list did not render in the direction the merchant\'s language asks for'
            );
            $this->assertStringContainsString(
                $expected,
                $body,
                "the coverage sentence did not print in {$language}"
            );
        }
    }

    /**
     * THE SCOPE LINE, PINNED. The traceability row builds the COUNT and explicitly withholds the
     * RATE figures: they *"need a definition first and are recorded in the decision register, not
     * built"*. `coupon_limit` is on the same row of the same table, so the division is one edit
     * away and would be a figure nobody has defined.
     */
    public function test_the_list_states_no_rate(): void
    {
        $coupon = $this->coupon($this->store);
        $coupon->coupon_limit = 4;
        $coupon->save();
        (new Coupon)->flushCache();

        $this->redemption($this->store, '2026-11-01', [(int) $coupon->id]);

        $cell = (string) ($this->rowFor($coupon)['redemptions'] ?? '');

        $this->assertSame('1', $cell, 'the redemptions cell carries something other than the count');
        $this->assertStringNotContainsString('%', $cell);
        $this->assertStringNotContainsString('/', $cell, 'a "1 / 4" here is a rate nobody defined');
    }
}
