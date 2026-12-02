<?php

namespace Tests\Feature\Support;

use App\Http\Controllers\MerchantAnnouncementController;
use App\Models\Customer;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PHASE 06 `SUPPORT-002` — THE WEB HALF: THE MERCHANT'S DURABLE ANNOUNCEMENT LIST.
 * =================================================================================================
 *
 * `CTRL-003` already banners the LIVE announcement on every panel page. This screen is the thing a
 * banner cannot be: a merchant who was not signed in during the window has no other way to learn
 * what the platform said. So the ENDED ones are here, flagged, and the DRAFT and the
 * not-yet-started ones are not here at all.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL IS DRIVEN BY CALLING THE HANDLER DIRECTLY, AND THAT IS NOT BELT-AND-BRACES.
 *
 * CLAUDE.md records twice that a handler-level check behind an `abort()`ing middleware is INVISIBLE
 * to an HTTP test — `PlanController::planDisable` admitted a `Customer` typed `super admin` at HTTP
 * 200 behind a gate whose HTTP tests were green. The route's `auth` middleware would answer for a
 * `Customer` before the handler ran, so an HTTP probe here would prove nothing about the handler's
 * own `instanceof User` clause. `test_the_handler_itself_refuses_a_customer` calls the method.
 *
 * AND THE ASSERTION IS KEYED ON THE LANDED PATH, NOT THE STATUS. CLAUDE.md: a 302 from a gate and a
 * 302 from a missing row are the same status and opposite facts.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENCE IS ASSERTED BY TITLE, NEVER BY A COUNT. "the draft is not in the list" and "the list is
 * empty" look identical to an assertion that counts rows, and the second would pass against a
 * screen that renders nothing at all.
 */
class MerchantAnnouncementScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const TABLE = 'platform_maintenance_announcements';

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function announcement(array $overrides = []): void
    {
        DB::table(self::TABLE)->insert(array_merge([
            'title_en' => 'Scheduled maintenance',
            'title_ar' => 'صيانة مجدولة',
            'body_en' => 'The panel will be read-only.',
            'body_ar' => 'ستكون اللوحة للقراءة فقط.',
            'severity' => 'notice',
            'starts_at' => null,
            'ends_at' => null,
            'is_published' => 1,
            'created_by' => null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ], $overrides));
    }

    /** @return array{0: User, 1: Store} */
    private function merchantWithStore(string $language = 'en'): array
    {
        $merchant = $this->makeMerchant(['language' => $language]);
        $store    = $this->makeStore($merchant);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    public function test_a_merchant_reads_the_live_announcement_on_the_list(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->announcement(['title_en' => 'Maintenance tonight']);

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertStatus(200);
        $response->assertSee('Maintenance tonight', false);
        $response->assertSee('Happening now', false);
        $response->assertSee('ss-announcement-list-end', false);
    }

    public function test_an_arabic_merchant_reads_the_arabic_half_in_a_right_to_left_document(): void
    {
        [$merchant] = $this->merchantWithStore('ar');
        $this->announcement();

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertStatus(200);
        $response->assertSee('صيانة مجدولة', false);
        $response->assertSee('جارٍ الآن', false);
        $this->assertStringContainsString(
            'dir="rtl"',
            (string) $response->getContent(),
            'An Arabic principal was served a document with no RTL direction. Every surface this '
            . 'slice adds has to work in both directions.'
        );
    }

    public function test_an_english_merchant_reads_the_english_half_in_a_left_to_right_document(): void
    {
        [$merchant] = $this->merchantWithStore('en');
        $this->announcement();

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $body = (string) $response->getContent();

        $response->assertSee('Scheduled maintenance', false);
        $this->assertStringNotContainsString('dir="rtl"', $body);
        $this->assertStringContainsString('dir="ltr"', $body);
    }

    public function test_a_draft_is_not_on_the_screen(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->announcement(['is_published' => 0, 'title_en' => 'Half typed draft']);
        $this->announcement(['title_en' => 'Published notice']);

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertSee('Published notice', false);
        $response->assertDontSee('Half typed draft', false);
    }

    public function test_an_announcement_scheduled_for_next_week_is_not_on_the_screen(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->announcement([
            'title_en' => 'Next Thursday',
            'starts_at' => Carbon::now()->addDays(4),
            'ends_at' => Carbon::now()->addDays(5),
        ]);
        $this->announcement(['title_en' => 'Happening already']);

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertSee('Happening already', false);
        $response->assertDontSee('Next Thursday', false);
    }

    /**
     * THE ONE REASON THE SCREEN EXISTS BESIDE THE BANNER.
     */
    public function test_an_ended_announcement_is_kept_and_marked_ended(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->announcement([
            'title_en' => 'Last night',
            'starts_at' => Carbon::now()->subDays(2),
            'ends_at' => Carbon::now()->subDay(),
        ]);

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertSee('Last night', false);
        $response->assertSee('Ended', false);
        $response->assertDontSee('Happening now', false);
    }

    public function test_an_empty_platform_says_so_rather_than_rendering_an_empty_list(): void
    {
        [$merchant] = $this->merchantWithStore();

        $response = $this->actingAs($merchant)->get(route('merchant.announcements'));

        $response->assertStatus(200);
        $response->assertSee('No announcements yet', false);
    }

    /**
     * A HOSTILE TITLE ARRIVES ESCAPED, with a premise proving it arrived at all.
     *
     * `CTRL-003`'s write routes drop `xss` deliberately — its substring stripper would turn
     * "the javascript error on the checkout page" into "the  error on the checkout page" — so
     * Blade's escaping IS the control on this screen rather than a second line of defence.
     */
    public function test_operator_prose_is_escaped_and_not_rendered_as_markup(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->announcement(['title_en' => '<script>alert(1)</script>Outage']);

        $body = (string) $this->actingAs($merchant)
            ->get(route('merchant.announcements'))->getContent();

        /* THE PREMISE: the row really reached the screen. Without this, a screen that rendered
           nothing at all would pass the escaping assertion below. */
        $this->assertStringContainsString('Outage', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
    }

    /**
     * THE HANDLER'S OWN CLAUSE, CALLED DIRECTLY. See the class docblock.
     */
    public function test_the_handler_itself_refuses_a_customer(): void
    {
        [, $store] = $this->merchantWithStore();

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Probe',
            'email' => 'shopper' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
        ]);

        auth('customers')->login($customer);

        $response = app(MerchantAnnouncementController::class)->index();

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(
            route('login'),
            $response->getTargetUrl(),
            'The handler admitted a principal that is not a `User`. CLAUDE.md records a `Customer` '
            . 'typed `super admin` reaching a real handler at HTTP 200 behind a green route gate, '
            . 'which is why this calls the method rather than the route -- and the assertion is on '
            . 'the LANDED PATH, because a 302 from a gate and a 302 from a missing row are the '
            . 'same status and opposite facts.'
        );
    }

    /**
     * AND THE PREMISE OF THAT CASE: the same call with a real merchant returns a VIEW, so the
     * refusal above is the gate rather than the handler being broken for everybody.
     */
    public function test_the_same_handler_call_serves_a_merchant_a_view(): void
    {
        [$merchant] = $this->merchantWithStore();
        $this->actingAs($merchant);

        $response = app(MerchantAnnouncementController::class)->index();

        $this->assertInstanceOf(\Illuminate\Contracts\View\View::class, $response);
        $this->assertSame('announcements.index', $response->name());
    }

    // ---------------------------------------------------------------------------------------------
    // what the panel door COSTS, which is a different question from what it shows
    // ---------------------------------------------------------------------------------------------

    /**
     * `$total` published announcements, every `$everyoneEvery`-th one platform-wide.
     *
     * THE MIX IS THE WHOLE POINT, and a uniform fixture cannot measure this. With every row
     * platform-wide the scan fills its page on the first one and the cost is one query whatever the
     * page size is; with no row platform-wide no page size fills it and the cost is the ceiling
     * either way. Only a reader who is the audience for SOME of the history can show that the page
     * size decides how much of the table is read -- which is CLAUDE.md's rule that the cases that
     * bite are the ones where the two readings disagree.
     */
    private function aMixedPlatformHistory(int $total, int $everyoneEvery, int $foreignStoreId): void
    {
        $now  = Carbon::now();
        $rows = [];

        for ($i = 0; $i < $total; $i++) {
            $platformWide = ($i % $everyoneEvery) === 0;

            $rows[] = [
                'title_en' => ($platformWide ? 'Platform notice ' : 'Another tenant ') . $i,
                'title_ar' => 'إعلان ' . $i,
                'body_en' => 'Body.',
                'body_ar' => 'نص.',
                'severity' => 'notice',
                'audience_type' => $platformWide ? 'everyone' : 'store',
                'audience_key' => $platformWide ? '' : (string) $foreignStoreId,
                'starts_at' => null,
                'ends_at' => null,
                'is_published' => 1,
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($rows) === 200) {
                DB::table(self::TABLE)->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            DB::table(self::TABLE)->insert($rows);
        }
    }

    /**
     * How many times the announcement table is READ while `$run` executes.
     *
     * Matched on the table's own name in the statement rather than on a count of all queries: a
     * panel render runs scores of queries that have nothing to do with this feed, and a total would
     * move with any unrelated layout change. `sqlite_master` and `information_schema` are excluded
     * because `Schema::hasTable()` is a read of the CATALOGUE, not of the table.
     */
    private function announcementTableReads(callable $run): int
    {
        $reads = 0;

        DB::listen(function ($query) use (&$reads): void {
            $sql = strtolower($query->sql);

            if (! str_contains($sql, self::TABLE)) {
                return;
            }

            if (str_contains($sql, 'sqlite_master') || str_contains($sql, 'information_schema')) {
                return;
            }

            if (str_starts_with(ltrim($sql), 'select')) {
                $reads++;
            }
        });

        $run();

        return $reads;
    }

    /**
     * THE PANEL DOOR ASKS FOR A SCREENFUL, NOT FOR THE CAP.
     * =============================================================================================
     *
     * `index()` called `feed($locale)` with no page size, so `$wanted` defaulted to the CAP --
     * `MAX_LIMIT`, the largest number a caller is allowed to ask for. `rows()` returns early only
     * when `$wanted` rows have been KEPT, so asking for the cap means the scan keeps reading pages
     * until it has a hundred of this merchant's own or it runs out of table. On a platform whose
     * published history is longer than one page and whose announcements are not all platform-wide,
     * that is several queries and the whole published history read on EVERY visit to
     * `merchant-announcements` -- and past `MAX_SCAN` rows it is the scan ceiling, and its log line,
     * once per request per merchant.
     *
     * THE CAP AND THE PAGE SIZE ARE DIFFERENT QUESTIONS AND THE DOOR WAS ANSWERING THE WRONG ONE.
     * `MAX_LIMIT` exists so that a caller-supplied number cannot be trusted; it is a ceiling on what
     * a caller may ASK FOR, and the first form of this handler read it as what the screen SHOULD
     * ask for.
     *
     * WHAT IT COSTS, STATED RATHER THAN LEFT FOR THE OWNER QUESTION TO CARRY: the durable list now
     * ends at a screenful, with no pagination and no marker, which is the same silent truncation
     * `GAP-1300` closed for the audience case. It is recorded on `GAP-1301`, which already asks the
     * owner whether this list should paginate or whether published announcements should age out --
     * and today no merchant has a screenful of their own, because the table ships empty.
     *
     * THE PREMISE IS THAT THE FIXTURE CAN TELL THE TWO APART. A case asserting "one query" against
     * a history that fits in one page passes whatever the door asks for.
     */
    public function test_the_panel_door_asks_for_a_screenful_rather_than_the_whole_cap(): void
    {
        [$merchant] = $this->merchantWithStore();
        [, $theirStore] = [null, $this->makeStore($this->makeMerchant())];

        /* FOUR PAGES OF HISTORY, a quarter of it platform-wide. A reader filling a page of 100
           therefore needs all four; a reader filling a screenful needs one. */
        $this->aMixedPlatformHistory(400, 4, (int) $theirStore->id);

        $atTheCap = $this->announcementTableReads(
            fn () => \App\Support\Help\MerchantAnnouncements::feed('en', 100)
        );

        $this->assertGreaterThan(1, $atTheCap,
            'Premise: on this fixture a reader asking for the cap really does read more than one '
            . 'page (' . $atTheCap . '). Without that the assertion below holds whatever the door '
            . 'asks for, and the case measures nothing.');

        $atTheDoor = $this->announcementTableReads(
            fn () => $this->actingAs($merchant)->get(route('merchant.announcements'))->assertStatus(200)
        );

        /*
         * TWO, AND THE SECOND ONE IS NOT THIS SCREEN'S. The merchant layout renders
         * `<x-ss.maintenance-notice />` on every panel page, which is `CTRL-003`'s
         * `MaintenanceAnnouncements::live()` -- one query over the OPEN window, with no paging and
         * none needed, because the set of announcements that are live at one moment is naturally
         * small. So a visit here is the banner's one read plus this screen's one page. Measured
         * before the fix: FIVE, four of them this screen's.
         *
         * A THIRD READ WOULD BE RED, which is the point rather than brittleness: a new reader of
         * this table on a merchant surface is the question
         * `TargetedAnnouncementReachesOneReaderPerClientTest` exists to ask, and it should be asked
         * here too rather than arriving as a quietly slower page.
         */
        $this->assertSame(2, $atTheDoor,
            'A visit to merchant-announcements read the announcement table ' . $atTheDoor . ' times '
            . '(a reader asking for the cap reads ' . $atTheCap . ', and the layout banner is one '
            . 'read of its own on every panel page). The screen asked for the CAP rather than a '
            . 'page, so the scan walks the published history on every visit -- and past MAX_SCAN '
            . 'rows it reaches the ceiling, and logs that it did, once per request.');
    }

    /**
     * ONE PANEL RENDER RUNS BOTH READERS THAT RESOLVE A STORE, SO THE PER-RENDER FIGURE IS TWO.
     * =============================================================================================
     *
     * `AnnouncementAudience::readerContext()` and `WorkspacePreferences::storeId()` each carry the
     * sentence *"one cached model lookup per panel render"*, and each was true about ITSELF. The
     * merchant layout runs BOTH on every page — its own `@php` calls
     * `WorkspacePreferences::get(RAIL)` and it renders `<x-ss.maintenance-notice />`, whose `@php`
     * calls `MaintenanceAnnouncements::live()`, which calls `readerContext()` — so the cost a reader
     * of either docblock would take away was half of it. Corrected in both places 2026-12-02 by an
     * independent review; this case is what stops the correction from decaying, because a figure
     * about a WHOLE cannot be asserted by either part.
     *
     * TWO LOOKUPS AND NOT NECESSARILY TWO QUERIES, which is why this measures the CALL SITES and not
     * a query count. `User` is `Cachable`, so the second `User::find($sameId)` of one request is a
     * cache hit — memory under the suite's array store and a cache-TABLE read under production's
     * `database` store. A query census would read `1` and call the correction wrong.
     *
     * BOTH HALVES AT RUNTIME, not from the source alone: the banner's own markup proves the
     * component was really reached, and `data-ss-rail` proves the preference reader ran. A
     * source-level census would pass on a layout that mentioned both and rendered neither — and
     * CLAUDE.md records a layout `@yield`ing while a `$slot` view rendered NOTHING at HTTP 200,
     * which is exactly that failure.
     */
    public function test_one_panel_render_runs_both_store_resolving_readers(): void
    {
        [$merchant] = $this->merchantWithStore();

        /* LIVE, so the banner has something to draw. An empty banner renders nothing at all, and
           then its absence would be read as the component not running. */
        $this->announcement([
            'title_en' => 'Both readers ran',
            'starts_at' => Carbon::now()->subMinutes(5),
            'ends_at' => Carbon::now()->addHour(),
        ]);

        $body = (string) $this->actingAs($merchant)
            ->get(route('merchant.announcements'))
            ->assertStatus(200)
            ->getContent();

        $this->assertStringContainsString('ss-maintenance-notice', $body,
            'The layout banner did not render, so MaintenanceAnnouncements::live() -- and through it '
            . 'AnnouncementAudience::readerContext() -- did not run on this page. If that is now '
            . 'true by design, the per-render figure in both docblocks is one again and they say '
            . 'two.');

        $this->assertStringContainsString('data-ss-rail=', $body,
            'The layout did not render the rail preference, so WorkspacePreferences::get() did not '
            . 'run on this page. Same consequence in the other direction.');
    }
}
