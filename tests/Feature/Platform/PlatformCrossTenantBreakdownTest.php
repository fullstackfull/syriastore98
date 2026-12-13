<?php

namespace Tests\Feature\Platform;

use App\Support\Metrics\MerchantAnalyticsFigures;
use App\Support\Metrics\PlatformAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shetabit\Visitor\Models\Visit;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-14` — THE FIVE CROSS-TENANT FIGURES THAT CLOSE THE MERCHANT/OPERATOR PARITY.
 * =================================================================================================
 *
 * `MerchantAndPlatformFigureParityTest` says every merchant figure group now has an operator
 * counterpart; this file says those counterparts are RIGHT. Five arrived on 2026-12-06 --
 * `channels`, `deviceChannels`, `campaigns`, `conversion` and `redemptions` -- and each one carried
 * a decision or a refuted premise rather than only code:
 *
 *   - `channels` / `deviceChannels`: `D-N41` asked what a row cap MEANS across tenants. Decided as
 *     one GLOBAL ranking with the remainder carried in an *All other* row, so the column still adds
 *     up to the page-view total and a crowded-out store is counted rather than silently absent.
 *   - `campaigns`: `D-N42` asked aggregated or attributed. Decided as aggregated by label WITH the
 *     number of stores behind each label, so the merge a shared tag causes is visible.
 *   - `conversion`: `D-N32` is NOT answered. The basis is the merchant screen's own, already
 *     shipped; what this had to solve is the denominator's per-store coverage.
 *   - `redemptions`: its declared data gate was the wrong fact, and the figure is built.
 *
 * WHAT A GREEN RUN HERE IS AND IS NOT. Each case drives `forPlatform()` or the screen and asserts a
 * figure, a label or a sentence. The mutations in `tests/Support/bin/mutate-p0514-cross-tenant.py`
 * are the evidence that the assertions bite: this project's recorded failure mode is a test that
 * passes for the wrong reason, and a cross-tenant aggregate is the easiest place for one -- every
 * ordinary fixture makes `$storeIds` the whole table, so a deleted store predicate changes nothing
 * a happy-path test can see.
 */
class PlatformCrossTenantBreakdownTest extends SecurityTestCase
{
    use RefreshDatabase;

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 12:00:00');
    }

    /** Figures are wrapped in bidi isolates for mixed-script rendering; compare without them. */
    private function plain(?string $text): string
    {
        return str_replace(["\u{2066}", "\u{2069}"], '', (string) $text);
    }

    private function logVisit(int $storeId, CarbonImmutable $when, ?string $device = null, ?string $referer = null, ?string $url = null): void
    {
        $visit = new Visit();
        $visit->timestamps = false;
        $visit->store_id = $storeId;
        $visit->device = $device;
        $visit->referer = $referer;
        $visit->url = $url;
        $visit->created_at = $when;
        $visit->updated_at = $when;
        $visit->save();
    }

    /** @return list<array<string, string>> */
    private function rowsOf(array $figures, string $key): array
    {
        return array_map(
            fn (array $row) => array_map(fn ($cell) => $this->plain((string) $cell), $row),
            $figures[$key]['rows']
        );
    }

    /** @return list<string> */
    private function labelsOf(array $figures, string $key): array
    {
        return array_column($this->rowsOf($figures, $key), 'label');
    }

    private function countFor(array $figures, string $key, string $label): ?string
    {
        foreach ($this->rowsOf($figures, $key) as $row) {
            if ($row['label'] === $label) {
                return $row['count'];
            }
        }

        return null;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * REFERRING PAGES -- the D-N41 decision, and the folding rules it inherits
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE PREMISE AND THE CROSS-TENANT CLAIM IN ONE CASE: two stores, one host each, and both
     * appear. A merchant figure would show one of them.
     */
    public function test_referring_pages_are_ranked_across_every_store(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop', 'https://search.example/q=hat');
        $this->logVisit((int) $b->id, $now->subDays(3), 'Mobile', 'https://social.example/feed');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        /*
         * THE SET AND NOT THE ORDER, because this case's claim is about SCOPE. Both hosts hold one
         * view, and no ranking rule decides between equals -- `arsort()` is not stable and the
         * order the engine returned is what survives a tie. Asserting the order here would pin an
         * outcome neither screen promises; the case below asserts the ranking, on counts that
         * differ.
         */
        $labels = $this->labelsOf($figures, 'channels');
        sort($labels);

        $this->assertSame(['search.example', 'social.example'], $labels,
            'the operator ranking must hold both tenants: a per-store figure would show one host');
    }

    /** Two URLs on one host are ONE row, which SQL cannot do on SQLite and PHP has to. */
    public function test_two_pages_on_one_host_are_one_row_ranked_by_their_combined_count(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        /*
         * THE FIXTURE IS BUILT SO THAT THE FOLDED ORDER DIFFERS FROM THE ENGINE'S, which is the
         * only shape that can hold the ranking. `search.example` arrives as THREE groups of two
         * (one per page) and `social.example` as ONE group of four, so the engine returns
         * `social` first; folded, `search` is six and outranks it. A fixture whose biggest
         * unfolded group belongs to the biggest folded host -- which a first draft of this case
         * had -- passes whether `arsort()` runs or not, and the mutation says so.
         */
        foreach (['one', 'two', 'three'] as $page) {
            $this->logVisit((int) $a->id, $now->subDays(2), null, 'https://search.example/'.$page);
            $this->logVisit((int) $b->id, $now->subDays(2), null, 'https://search.example/'.$page);
        }

        for ($i = 0; $i < 4; $i++) {
            $this->logVisit((int) $b->id, $now->subDays(2), null, 'https://social.example/feed');
        }

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame('6', $this->countFor($figures, 'channels', 'search.example'),
            'three pages on one host, across two stores, must be one row of six');

        $this->assertSame(['search.example', 'social.example'], $this->labelsOf($figures, 'channels'),
            'the ranking must be of the FOLDED counts: six beats four, even though the engine '
            .'returns the four-view group first because no unfolded group is larger than two');
    }

    /** An absent referring page is not "direct", and one that is not a URL is not a host. */
    public function test_an_absent_referer_and_an_unreadable_one_are_different_rows(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null);
        $this->logVisit((int) $a->id, $now->subDays(2), null, '');
        $this->logVisit((int) $a->id, $now->subDays(2), null, 'not a url at all');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $labels = $this->labelsOf($figures, 'channels');

        $this->assertContains(__('No referring page recorded'), $labels);
        $this->assertContains(__('Referring page could not be read'), $labels);
        $this->assertSame('2', $this->countFor($figures, 'channels', __('No referring page recorded')),
            'NULL and the empty string are ONE absence; SQL groups them apart');
        /*
         * AND IT SAYS WHY THE ABSENCE IS NOT "DIRECT". A first draft of this asserted that the
         * word `direct` is ABSENT from the hint, which the hint fails -- by containing the
         * sentence that makes the point: *"shown as not recorded, NOT as direct"*. The hint is
         * prose about the distinction, so the assertion has to be on the distinction being drawn.
         */
        $this->assertStringContainsString('NOT as direct', $figures['channels']['hint'],
            'an absent referer has several causes and none of them is "the visitor typed the '
            .'address"; a reader who is not told reads the row as direct traffic');
    }

    /**
     * THE `D-N41` DECISION, MEASURED: the tail is a ROW and the column adds up to the page views.
     *
     * 501 distinct referring pages is one more than the cap reads, so the remainder is exactly the
     * one view the ranking cannot name. The fixture is deliberately at the boundary: at 500 the cap
     * is "exactly full" and no remainder row may appear, which the next case asserts.
     */
    public function test_the_tail_beyond_the_cap_is_one_row_and_the_column_still_adds_up(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $rows = [];

        for ($i = 0; $i < 501; $i++) {
            $rows[] = [
                'store_id' => (int) $a->id,
                'referer' => 'https://host'.$i.'.example/page',
                'created_at' => $now->subDays(2),
                'updated_at' => $now->subDays(2),
            ];
        }

        DB::table(config('visitor.table_name'))->insert($rows);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $labels = $this->labelsOf($figures, 'channels');

        $this->assertCount(501, $labels,
            '500 named hosts and one remainder row: the cap reads 500 and the rest is one line');
        $this->assertSame(__('All other referring pages'), end($labels),
            'the remainder belongs at the end of the ranking, not in the middle of it');
        $this->assertSame('1', $this->countFor($figures, 'channels', __('All other referring pages')),
            'the remainder is the window\'s page views minus what the named rows hold');

        $total = 0;

        foreach ($this->rowsOf($figures, 'channels') as $row) {
            $total += (int) str_replace(',', '', $row['count']);
        }

        $this->assertSame(501, $total,
            'the whole point of the remainder row is that the column adds up to the page-view '
            .'figure; D-N41(b) would have produced a column that adds up to nothing');
        $this->assertSame('501', $this->plain((string) $figures['visits']['value']),
            'premise: the tile the column is reconciled against reads 501');
    }

    /** Exactly at the cap nothing is truncated, so no remainder row and no truncation sentence. */
    public function test_exactly_at_the_cap_there_is_no_remainder_row(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $rows = [];

        for ($i = 0; $i < 500; $i++) {
            $rows[] = [
                'store_id' => (int) $a->id,
                'referer' => 'https://host'.$i.'.example/page',
                'created_at' => $now->subDays(2),
                'updated_at' => $now->subDays(2),
            ];
        }

        DB::table(config('visitor.table_name'))->insert($rows);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertCount(500, $this->labelsOf($figures, 'channels'),
            'a list that is exactly full is not truncated, and telling a reader it was trains '
            .'them to ignore the sentence');
        $this->assertNotContains(__('All other referring pages'), $this->labelsOf($figures, 'channels'));
    }

    /** The ranking says it is a platform ranking: the crowding-out D-N41(a) allows is disclosed. */
    public function test_the_ranking_says_it_is_one_list_across_stores_and_not_one_per_store(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, 'https://search.example/q');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertStringContainsString('ONE ranking across every store', $figures['channels']['hint'],
            'D-N41(a)\'s cost is that one store can fill the list; a reader who is not told reads '
            .'the list as the platform\'s evenly-sampled top referrers');
    }

    /**
     * THE STORE PREDICATE EARNS ITS PLACE HERE, and nowhere else can show it. Against any ordinary
     * fixture `$storeIds` IS every store, so deleting the `whereIn` changes nothing -- except for a
     * visit row pointing at a store that no longer exists, which `StoreController::destroy()`
     * leaves behind.
     */
    public function test_a_visit_belonging_to_no_existing_store_is_in_no_breakdown(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop', 'https://search.example/q');
        $this->logVisit(99_999, $now->subDays(2), 'Orphan', 'https://orphan.example/q');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame(['search.example'], $this->labelsOf($figures, 'channels'),
            'an orphaned visit row must not reach the operator ranking');
        $this->assertNotContains('Orphan — orphan.example', $this->labelsOf($figures, 'deviceChannels'));
        $this->assertSame('1', $this->plain((string) $figures['visits']['value']),
            'premise: the page-view count the remainder reconciles against excludes it too');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE SAME FOLDING AS THE MERCHANT SCREEN -- asserted behaviourally, not by sharing code
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * ONE STORE IS THE ONE CASE WHERE THE TWO SCREENS MUST AGREE EXACTLY, and this is what stops
     * the two copies of the folding rules drifting.
     *
     * `PlatformAnalyticsFigures` holds its own `refererHostKey()`/`refererHostLabel()` rather than
     * calling the merchant class's, deliberately: that class is another lane's surface and a
     * cross-call would make its refactor this screen's regression. A shared helper would have made
     * one kind of divergence impossible; this assertion catches ANY divergence, including one
     * introduced by a rewrite of either side, which is the stronger guarantee of the two.
     */
    public function test_a_single_store_platform_folds_referers_exactly_as_the_merchant_screen_does(): void
    {
        $now = $this->now();
        [, $store] = $this->makeTenant();

        foreach ([null, '', 'not a url at all', 'HTTPS://Search.Example/Q=hat', 'https://search.example/other'] as $referer) {
            $this->logVisit((int) $store->id, $now->subDays(2), 'Desktop', $referer);
        }

        $merchant = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $now);
        $platform = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertNotEmpty($merchant['channels']['rows'], 'premise: the merchant panel has rows');

        $this->assertSame(
            $this->rowsOf($merchant, 'channels'),
            $this->rowsOf($platform, 'channels'),
            'on a one-store platform the two screens read the same visits, so every row -- the '
            .'lower-cased host, the ONE absence row for NULL and the empty string, and the '
            .'unreadable referer -- must be labelled and counted identically. A difference here is '
            .'the two copies of the folding rules drifting.'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * DEVICE BY REFERRING PAGE
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_cross_tab_pairs_each_device_with_each_host_across_stores(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Mobile', 'https://social.example/feed');
        $this->logVisit((int) $b->id, $now->subDays(2), 'Mobile', 'https://social.example/other');
        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop', 'https://social.example/feed');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $rows = $this->rowsOf($figures, 'deviceChannels');

        $this->assertSame('Mobile — social.example', $rows[0]['label'],
            'the pair with two views outranks the pair with one, and the composite label is built '
            .'in the producer so the file and the screen cannot name a pair differently');
        $this->assertSame('2', $rows[0]['count']);
        $this->assertSame('Mobile', $rows[0]['device']);
        $this->assertSame('social.example', $rows[0]['channel']);
        $this->assertSame('Desktop — social.example', $rows[1]['label']);
    }

    /** One absence on both axes is ONE pair, which SQL would emit as up to four rows. */
    public function test_an_absent_device_and_an_absent_referer_are_one_pair(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null);
        $this->logVisit((int) $a->id, $now->subDays(2), '', '');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $rows = $this->rowsOf($figures, 'deviceChannels');

        $this->assertCount(1, $rows,
            'NULL and the empty string on two columns can arrive as four SQL groups; they are one '
            .'pair, and this is the assertion that says the fold is in PHP');
        $this->assertSame('2', $rows[0]['count']);
        $this->assertSame(__('Device not recorded').' — '.__('No referring page recorded'), $rows[0]['label']);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * CAMPAIGN TRAFFIC -- the D-N42 decision
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE DECISION, MEASURED. One tag used by two stores is ONE row -- the merchant tile's shape --
     * and the Stores column says it is two, which is what makes the merge readable instead of
     * silent.
     */
    public function test_one_tag_used_by_two_stores_is_one_row_that_says_how_many_stores(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/?utm_source=newsletter&utm_campaign=spring');
        $this->logVisit((int) $b->id, $now->subDays(2), null, null, 'https://b.example/?utm_source=newsletter&utm_campaign=spring');
        $this->logVisit((int) $b->id, $now->subDays(3), null, null, 'https://b.example/shop?utm_source=newsletter&utm_campaign=spring');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $rows = $this->rowsOf($figures, 'campaigns');

        $this->assertCount(1, $rows, 'D-N42 is answered by aggregating the label, not by splitting it per store');
        $this->assertSame('spring — newsletter', $rows[0]['label']);
        $this->assertSame('3', $rows[0]['count'], 'three landings, two of them in one store');
        $this->assertSame('2', $rows[0]['stores'],
            'the store count is the whole disclosure: without it this row states a number that '
            .'belongs to no single campaign');
        $this->assertStringContainsString('Stores column', $figures['campaigns']['hint']);
    }

    /** A source with no campaign name keeps its own row; a campaign with no source is not a tag. */
    public function test_a_half_tagged_link_is_its_own_row_and_a_sourceless_tag_is_none(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/?utm_source=newsletter');
        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/?utm_campaign=spring');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame(['newsletter'], $this->labelsOf($figures, 'campaigns'),
            'a link tagged with a source alone is shown under its source; one naming a campaign '
            .'with no source would sit beside "spring — newsletter" and read as a third channel');
    }

    /**
     * THE PRE-FILTER IS A SUPERSET AND THE PARSER DECIDES. A URL containing the letters `utm` and
     * no tag is read by the SQL and dropped in PHP, which is the behaviour that lets the filter be
     * loose enough never to miss campaign traffic.
     */
    public function test_a_url_that_merely_contains_utm_is_read_and_dropped(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/products/autumn-outmoded-hat');
        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/?sutm_source=x');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame([], $figures['campaigns']['rows'],
            'neither URL carries a tag, and what counts as one is settled by parsing the query '
            .'string rather than by the LIKE pattern');
        $this->assertStringContainsString('no visit in this period arrived', strtolower($figures['campaigns']['hint']),
            'an empty panel that says nothing leaves a reader unable to tell "no tagged traffic" '
            .'from "this is broken"');
    }

    /** A visitor-authored label is bidi-isolated on the screen, because `e()` does not neutralise an override. */
    public function test_a_campaign_label_is_isolated_on_the_screen(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), null, null, 'https://a.example/?utm_source=news&utm_campaign=spring');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame("\u{2066}spring — news\u{2069}", $figures['campaigns']['rows'][0]['label'],
            'the label is whatever text a visitor put in a query string and reaches an admin '
            .'screen verbatim; a U+202E inside it survives HTML escaping and reorders the rows '
            .'after it unless the cell is an isolate');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * CONVERSION -- D-N32 is not answered, and the denominator's coverage is
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE RESTRICTION THAT MAKES A CROSS-TENANT RATE HONEST. Store B took an order and has never
     * logged a page view, so counting it would divide two stores' orders by one store's views.
     *
     * Two orders and two views in store A reads 100.00%; including B's order would read 150.00%,
     * which is the number this restriction exists to refuse.
     */
    public function test_a_store_with_no_page_views_is_in_neither_half_of_the_rate(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop');
        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop');

        $this->makeOrder($a, ['order_date' => $now->subDays(2)]);
        $this->makeOrder($a, ['order_date' => $now->subDays(2)]);
        $this->makeOrder($b, ['order_date' => $now->subDays(2)]);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame('100.00%', $this->plain((string) $figures['conversion']['value']),
            'the numerator is restricted to the stores whose page views are recorded; B\'s order '
            .'against A\'s views would read 150.00%');
        $this->assertStringContainsString('1', $this->plain($figures['conversion']['hint']),
            'the store left out is counted rather than silently dropped');
        $this->assertStringContainsStringIgnoringCase('never logged a page view', $figures['conversion']['hint']);
        $this->assertSame('3', $this->plain((string) $figures['orders']['value']),
            'premise: the Orders tile beside it still counts EVERY store, so the two tiles really '
            .'do read different populations and the rate says which');
    }

    /** No page views is no ratio, not nought per cent. */
    public function test_a_platform_with_no_page_views_gets_a_reason_rather_than_a_zero(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->makeOrder($a, ['order_date' => $now->subDays(2)]);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertNull($figures['conversion']['value'],
            'dividing by nothing is undefined; a printed 0% reads as a failure rather than as no data');
        $this->assertStringContainsStringIgnoringCase('nothing to divide by', $figures['conversion']['hint']);
    }

    /** The basis is stated as the merchant screen's own, so a reader can see what it is not. */
    public function test_the_rate_states_its_basis_and_that_it_is_not_a_funnel(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop');

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $hint = $figures['conversion']['hint'];

        $this->assertStringContainsStringIgnoringCase('the same basis as the merchant screen', $hint,
            'D-N32 is open on the basis, so the figure has to say which basis it is using and '
            .'that it is the one already shipped rather than a new one');
        $this->assertStringContainsStringIgnoringCase('not a funnel', $hint);
        $this->assertStringContainsStringIgnoringCase('point of sale', $hint,
            'the numerator counts orders the storefront never saw, which D-N32 records as the '
            .'thing the merchant tile does NOT say');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * COUPON DISCOUNTS -- the refuted data gate
     * ---------------------------------------------------------------------------------------------
     */

    /** @param array<string, mixed> $extra */
    private function discountedOrder($store, string $currency, float $amount, array $extra, bool $withRedemptionRow): void
    {
        $order = $this->makeOrder($store, array_merge([
            'coupon_price' => $amount,
            'currency_code' => $currency,
        ], $extra));

        if (! $withRedemptionRow) {
            return;
        }

        DB::table('order_coupon_details')->insert([
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'coupon_id' => 1,
            'coupon_name' => 'TEN', 'coupon_code' => 'TEN',
            'coupon_discount_type' => 'flat', 'coupon_discount_number' => $amount,
            'coupon_discount_amount' => $amount, 'coupon_final_amount' => 90.0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * THE FIGURE THE DECLARED DATA GATE SAID COULD NOT EXIST. Two tenants, two currencies, both
     * with complete redemption records: one row per currency, no sum, and each amount in its own
     * currency.
     */
    public function test_coupon_discounts_are_reported_per_currency_across_tenants(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->discountedOrder($a, 'USD', 100.0, ['order_date' => $now->subDays(2)], true);
        $this->discountedOrder($b, 'SYP', 250.0, ['order_date' => $now->subDays(2)], true);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $rows = $this->rowsOf($figures, 'redemptions');

        $this->assertCount(2, $rows,
            'a cross-tenant money figure is a set of per-currency amounts; `order_coupon_details` '
            .'has no `store_id` and never needed one -- the metric joins from `orders`');

        $amounts = array_column($rows, 'amount');

        $this->assertContains('100.00', $amounts);
        $this->assertContains('250.00', $amounts);
        $this->assertNotContains('350.00', $amounts,
            'summing two currencies needs the rate on each order\'s own date, and no such record '
            .'exists in this schema');
        $this->assertStringContainsStringIgnoringCase('not added together', $figures['redemptions']['hint']);
    }

    /**
     * ONE TENANT'S INCOMPLETE HISTORY WITHHOLDS THE WHOLE FIGURE, WITH THE REASON AND THE COUNT.
     *
     * Store B has a discounted order with no redemption row, so its records are complete only from
     * after it -- the window reaches back further, and a total mixing B with A would carry B's
     * unknown error without saying so.
     */
    public function test_one_store_with_unrecorded_redemptions_withholds_the_total_and_is_counted(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->discountedOrder($a, 'USD', 100.0, ['order_date' => $now->subDays(2)], true);
        $this->discountedOrder($b, 'USD', 70.0, ['order_date' => $now->subDays(2)], false);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertSame([], $figures['redemptions']['rows'],
            'a figure shown beside a sentence saying it cannot be trusted is read as a figure');
        $this->assertStringContainsStringIgnoringCase('not reconstructed', $figures['redemptions']['hint']);
        $this->assertStringContainsString('1', $this->plain($figures['redemptions']['hint']),
            '"not authoritative" is one verdict over every store; an operator cannot act on it '
            .'without knowing whether it is one tenant or all of them');
        $this->assertStringContainsStringIgnoringCase('not authoritative', $figures['redemptions']['hint'],
            'the metric\'s own blocking caveat travels with the withheld figure rather than being '
            .'replaced by a kinder sentence');
    }

    /**
     * THE PRECISION LIMIT IS THE METRIC'S AND IS CARRIED WHOLE. `coupon_discount_amount` is a
     * FLOAT, `CouponRedemption` attaches `FLOAT_PRECISION` unconditionally, and a rows block has no
     * carrier to derive its words from -- so the sentences come from `caveatMessages()` rather than
     * from a hand-written subset, which is the omission `CaveatedFigure` exists to prevent.
     */
    public function test_the_shown_figure_still_carries_the_metrics_precision_caveat(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->discountedOrder($a, 'USD', 100.0, ['order_date' => $now->subDays(2)], true);

        $figures = PlatformAnalyticsFigures::forPlatform($now);

        $this->assertNotEmpty($figures['redemptions']['rows'], 'premise: the figure is shown');
        $this->assertStringContainsStringIgnoringCase('limited precision', $figures['redemptions']['hint'],
            'the float-precision caveat is attached to every redemption figure by the metric, and '
            .'the merchant tile states it; a per-currency block must not lose it');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE EMPTY PLATFORM, AND THE SCREEN AND FILE THE FIGURES REACH
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * EVERY NEW PRODUCER HAS A NO-STORE BRANCH, which is the one omission that would ship red:
     * `MetricScope::stores([])` throws, and a breakdown with no `rows` key breaks `FigureCsv`.
     */
    public function test_a_platform_with_no_store_answers_in_shape_with_a_reason(): void
    {
        $figures = PlatformAnalyticsFigures::forPlatform($this->now());

        foreach (['channels', 'deviceChannels', 'campaigns', 'redemptions'] as $key) {
            $this->assertArrayHasKey('rows', $figures[$key], $key.' must keep the breakdown shape');
            $this->assertSame([], $figures[$key]['rows'], $key.' has nothing to show');
            $this->assertNotSame('', trim((string) $figures[$key]['hint']),
                $key.' shows nothing and says nothing, so a reader cannot tell it from a fault');
            $this->assertNotSame('', trim((string) $figures[$key]['period']),
                $key.' must state the period it covers even when it is empty');

            /*
             * AND THE REASON MUST BE THE RIGHT ONE, which is what makes the branch worth having at
             * all. `whereIn('store_id', [])` compiles to `0 = 1`, so a producer WITHOUT this
             * branch also returns no rows and a non-empty hint -- it just says "no visits were
             * recorded in this period", which tells an operator their platform is quiet when the
             * truth is that it has no tenants. A mutation deleting the branch survived every other
             * assertion in this case.
             */
            $this->assertStringContainsStringIgnoringCase('no store exists yet', (string) $figures[$key]['hint'],
                $key.' says there is no data without saying there is no STORE, so "no tenants" '
                .'reads as "no traffic"');
        }

        $this->assertNull($figures['conversion']['value']);
        $this->assertStringContainsStringIgnoringCase('no store exists yet', $figures['conversion']['hint']);
    }

    /**
     * The operator's screen renders all five, in both languages.
     *
     * `app()->setLocale()` DOES NOT SURVIVE THE REQUEST, AND THE ARABIC HALF OF THIS CASE NEVER
     * RAN (fixed 2026-12-13 while adding `OrderSettlementFiguresReachTheirSurfacesTest`).
     * `SetLocate` runs on every panel request and re-reads the locale from
     * `auth()->user()->language`, which for a freshly made operator is null, so it sets `en` before
     * the first Blade renders and `app()->getLocale()` reads `en` again afterwards -- measured. The
     * `ar` pass therefore requested an ENGLISH page, and `__('Campaign traffic')`, evaluated in the
     * test body at the same `en`, matched the English heading on it. Two wrongs cancelling: the
     * case was green, the second language was never tested, and nothing could have said so because
     * BOTH sides of the comparison went back to English together.
     *
     * So the locale is set where the middleware reads it, and the Arabic strings are LITERAL. A
     * `__()` call is useless as the expectation here for the same reason it was useless before:
     * `__()` returns its own key when nothing is declared, so an undeclared heading would be
     * compared against itself and pass on an English page.
     */
    public function test_the_operator_screen_renders_the_five_new_figures(): void
    {
        $now = $this->now();
        [, $a] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDays(2), 'Desktop', 'https://search.example/q', 'https://a.example/?utm_source=news&utm_campaign=spring');

        $operator = $this->makePlatformAdmin();

        $headings = [
            'en' => [
                'Referring pages',
                'Devices by referring page',
                'Campaign traffic',
                'Coupon discounts given',
                'Conversion',
            ],
            'ar' => [
                'صفحات الإحالة',
                'الأجهزة حسب الصفحة المُحيلة',
                'حركة الحملات',
                'خصومات الكوبونات الممنوحة',
                'معدل التحويل',
            ],
        ];

        foreach ($headings as $locale => $expected) {
            $operator->language = $locale;
            $operator->save();

            $body = $this->actingAs($operator->fresh())->get('/platform/analytics')->assertStatus(200)->getContent();

            foreach ($expected as $heading) {
                $this->assertStringContainsString($heading, $body,
                    "the {$locale} screen does not render the heading '{$heading}'");
            }
        }
    }

    /**
     * AND THE FILE CARRIES THEM, INCLUDING THE ONE VALUE `FigureCsv` HAD NO COLUMN FOR.
     *
     * `breakdownRows()` writes a label and a count. The campaign row's third value -- how many
     * stores used the tag -- is the `D-N42` disclosure, so a download without it would state a
     * number belonging to no single campaign with no way to tell which rows are merged. It travels
     * as the row's `detail`, appended to the label, composed in the producer so the file and the
     * screen cannot disagree.
     */
    public function test_the_download_carries_the_campaign_store_count(): void
    {
        $now = CarbonImmutable::now();
        [, $a] = $this->makeTenant();
        [, $b] = $this->makeTenant();

        $this->logVisit((int) $a->id, $now->subDay(), null, null, 'https://a.example/?utm_source=news&utm_campaign=spring');
        $this->logVisit((int) $b->id, $now->subDay(), null, null, 'https://b.example/?utm_source=news&utm_campaign=spring');

        $operator = $this->makePlatformAdmin();

        $csv = $this->actingAs($operator->fresh())->get('/platform/analytics/export')->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Campaign traffic').' — spring — news — '.__('used by :count store(s)', ['count' => '2']), $csv,
            'the file must carry the store count beside the label it qualifies');
        $this->assertStringContainsString(__('Referring pages'), $csv);
        $this->assertStringContainsString(__('Devices by referring page'), $csv);
        $this->assertStringContainsString(__('Coupon discounts given'), $csv);
        $this->assertStringContainsString(__('Conversion'), $csv);
        $this->assertStringNotContainsString("\u{2066}", $csv,
            'an isolate is invisible in a data file and defeats an exact-match filter');
    }
}
