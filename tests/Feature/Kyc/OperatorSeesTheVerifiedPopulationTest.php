<?php

namespace Tests\Feature\Kyc;

use App\Models\KycDocument;
use App\Models\KycVerification;
use App\Services\Kyc\KycAuthority;
use App\Services\Kyc\KycRenewal;
use App\Services\Kyc\KycRoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Services\Kyc\KycDocumentStore;
use App\Services\Kyc\KycReview;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Kyc\AssertsKycScreens;
use Tests\Support\Kyc\MakesKycFixtures;

/**
 * `KYC-002`, THE OPERATOR'S HALF — WHO IS VERIFIED, WHAT HAS LAPSED, AND WHAT LAPSES NEXT.
 * =================================================================================================
 *
 * THE DEFECT THIS WAS WRITTEN AGAINST, measured before a line of the feature existed. The only
 * operator screen in the family reads `whereIn('status', [SUBMITTED, IN_REVIEW])`, so an approved
 * record left the screen and was never shown on any operator surface again — and when the nightly
 * sweep moved it to `expired` it did not come back, because `expired` is in neither of those two
 * statuses. A verification the platform relied on could stop being valid with nobody told, and the
 * operator had no reader for the platform at all: `KycRenewal::dueForRenewal()` is per store and is
 * called only from the merchant's own page.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ONE ASSERTION THAT MATTERS MOST, AND WHY IT IS AN AGREEMENT RATHER THAN A VALUE
 * -------------------------------------------------------------------------------------------------
 *
 * A screen built on the stored `status` says `approved` until a cron job gets round to the row.
 * `KycVerification::isCurrent()` reads the stored DATE, so the GATE already refuses that record.
 * `KycRoster` therefore computes the lapse itself — and a second expression of "is this still
 * valid" that drifted from the gate's would make the operator's screen and the product's behaviour
 * disagree, which is worse than having no screen at all.
 *
 * So `test_the_roster_and_the_gate_agree_on_every_boundary_day` drives the two against each other
 * on the day before expiry, the day of, and the day after, at grace 0 and at grace 2 — twelve
 * ordered comparisons — rather than asserting a count. A count passes while the two disagree; the
 * agreement cannot.
 *
 * AND THE SWEEP IS THE THIRD PARTY TO THAT AGREEMENT, asserted here too: a roster figure taken
 * BEFORE the sweep runs must equal the one taken after, because the sweep only writes down what the
 * dates already said. If they differ, one of the three arithmetics has moved.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT ELSE IS ASSERTED, AND WHY EACH IS NOT THE OTHERS
 * -------------------------------------------------------------------------------------------------
 *
 *  1. A PREMISE CASE ON THE DEFECT ITSELF. The queue still shows only what is waiting, so this
 *     reader is not a duplicate of it; and an approved record is absent from the queue and present
 *     in the roster. Without this, every case below would pass against a screen that simply listed
 *     everything twice.
 *  2. THE PLATFORM-WIDE READ IS REAL. Two stores under two merchants are both counted. The absence
 *     of a `store_id` predicate is deliberate and stated in `KycRoster`'s docblock; this case is
 *     what makes the statement true rather than aspirational.
 *  3. AUTHORITIES STAY APART (`KYC-003`). Three rows, never one figure, and every authority is
 *     present even when it holds nothing — so a cell the owner has not configured reads as a
 *     deliberate zero instead of as an absence.
 *  4. THE FILTER IS AN ALLOWLIST. `?authority=<nonsense>` is DROPPED rather than used as a
 *     predicate, which is the difference between a tenant check and comparing the caller's own two
 *     values. A `store_id` in the query string reaches nothing, because there is no parameter for
 *     it to reach.
 *  5. OPERATOR-FIRST AUTHORIZATION. A merchant — including the merchant whose own store is in the
 *     figures — is refused, and the refusal is keyed on the status rather than on the absence of a
 *     string, because an empty page and a refusal are not the same fact.
 *  6. THE STATUS VOCABULARY IS COMPLETE IN BOTH LOCALES, asserted against the two models'
 *     constants and not against the language file, so a status constant added later fails here
 *     instead of reaching an Arabic operator in English.
 *  7. THE PAGE SAYS A LAPSE COSTS NOTHING. That is the requirement being respected rather than
 *     ducked (`D-P6-46` is unanswered), and a screen that implied a consequence would be a business
 *     rule nobody approved.
 *
 * ROWS THAT MATTER ARE READ WITH `DB::table()`. Neither KYC model is `Cachable` and neither is in
 * `scoped_models`, so this is belt rather than braces — but "still approved" is exactly the
 * assertion that photographs a cache instead of a table.
 */
class OperatorSeesTheVerifiedPopulationTest extends SecurityTestCase
{
    use AssertsKycScreens;
    use MakesKycFixtures;
    use RefreshDatabase;

    // =============================================================================================
    // 1. the premise: the queue is still a work queue, so this reader is not a duplicate of it
    // =============================================================================================

    public function test_premise_an_approved_record_is_absent_from_the_queue_and_present_in_the_roster(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->save();

        $operator = $this->makePlatformAdmin();
        $response = $this->actingAs($operator)->get('/platform/verification');

        $response->assertStatus(200);
        $response->assertViewHas('records', fn ($records) => $records->isEmpty());

        $roster = $response->viewData('roster');

        $this->assertSame(
            1,
            $roster['per_authority'][KycAuthority::STORE_SYRIA]['current'],
            'the approved record is counted as verified now'
        );
        $this->assertStringContainsString(
            $store->name,
            $response->getContent(),
            'an approved store must be NAMED and not only counted: "is this merchant verified?" was '
            . 'the first of the three questions this screen had no answer for, and a figure does '
            . 'not answer it'
        );
    }

    // =============================================================================================
    // 2. THE CENTRAL CASE: the roster, the gate and the sweep agree on every boundary day
    // =============================================================================================

    #[DataProvider('graceWindows')]
    public function test_the_roster_and_the_gate_agree_on_every_boundary_day(int $grace): void
    {
        config(['kyc.expiry_grace_days' => $grace]);

        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-06-15';
        $record->save();

        /*
         * The day the grace window really ends, and one day each side of it. With grace 0 that is
         * the expiry date itself; with grace 2 it is two days later. Driving BOTH sides is what
         * makes this an agreement rather than a coincidence: a roster that called everything lapsed
         * would satisfy the "after" day alone.
         */
        $last = Carbon::parse('2026-06-15')->addDays($grace);

        foreach ([-1 => true, 0 => true, 1 => false] as $offset => $expectedCurrent) {
            $asOf = $last->copy()->addDays($offset)->setTime(10, 0);

            $gate = $record->fresh()->isCurrent($asOf);
            $roster = KycRoster::forOperator($asOf);

            $this->assertSame(
                $expectedCurrent,
                $gate,
                sprintf('the gate at grace %d, %s', $grace, $asOf->toDateString())
            );

            $this->assertSame(
                $gate ? 1 : 0,
                $roster['per_authority'][KycAuthority::STORE_SYRIA]['current'],
                sprintf(
                    'the roster and the gate DISAGREE at grace %d on %s: the gate says %s and the '
                    . 'roster counts %d as verified. One of the two arithmetics has moved, and the '
                    . 'operator screen now contradicts the product behaviour.',
                    $grace,
                    $asOf->toDateString(),
                    $gate ? 'current' : 'lapsed',
                    $roster['per_authority'][KycAuthority::STORE_SYRIA]['current']
                )
            );

            $this->assertSame($gate ? 0 : 1, $roster['sweep_is_behind']);
        }
    }

    /** @return array<string, array{0: int}> */
    public static function graceWindows(): array
    {
        return ['no grace' => [0], 'two days of grace' => [2]];
    }

    public function test_the_roster_reads_the_same_before_and_after_the_sweep_has_run(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-06-15';
        $record->save();

        $asOf = Carbon::parse('2026-07-01 10:00');

        $before = KycRoster::forOperator($asOf);

        $this->assertSame(0, $before['per_authority'][KycAuthority::STORE_SYRIA]['current']);
        $this->assertSame(1, $before['sweep_is_behind'], 'the table still calls it approved');
        $this->assertSame(0, $before['per_authority'][KycAuthority::STORE_SYRIA]['expired']);

        KycRenewal::sweep($asOf);

        $this->assertSame(
            KycVerification::EXPIRED,
            DB::table('kyc_verifications')->where('id', $record->id)->value('status'),
            'the premise: the sweep really moved the row'
        );

        $after = KycRoster::forOperator($asOf);

        $this->assertSame(
            $before['per_authority'][KycAuthority::STORE_SYRIA]['current'],
            $after['per_authority'][KycAuthority::STORE_SYRIA]['current'],
            'the verified figure must not change when the sweep runs — the sweep only writes down '
            . 'what the dates already said, so a figure that moves means the screen was reading the '
            . 'stored status after all'
        );

        $this->assertSame(0, $after['sweep_is_behind'], 'nothing is left behind once it has run');
        $this->assertSame(1, $after['per_authority'][KycAuthority::STORE_SYRIA]['expired']);
    }

    // =============================================================================================
    // 3. the platform-wide read, and the separation of authorities
    // =============================================================================================

    public function test_the_roster_counts_every_store_on_the_platform(): void
    {
        foreach ([0, 1] as $i) {
            [$merchant, $store] = $this->kycMerchantWithStore();
            $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
            $record->status = KycVerification::APPROVED;
            $record->save();
        }

        $roster = KycRoster::forOperator();

        $this->assertSame(
            2,
            $roster['per_authority'][KycAuthority::STORE_SYRIA]['current'],
            'two stores under two different merchants are both counted. This reader is deliberately '
            . 'platform-wide and carries no store_id predicate; that is legitimate for the operator '
            . 'and for nobody else, which is why the gate is operator-first and asserted below.'
        );
    }

    public function test_every_authority_gets_its_own_row_and_none_is_conflated(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();

        $approved = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $approved->status = KycVerification::APPROVED;
        $approved->save();

        $roster = KycRoster::forOperator();

        $this->assertSame(
            KycAuthority::ALL,
            array_keys($roster['per_authority']),
            'every authority is present even when it holds nothing, so an unconfigured cell reads '
            . 'as a deliberate zero rather than as an absence'
        );

        $this->assertSame(1, $roster['per_authority'][KycAuthority::STORE_SYRIA]['current']);

        foreach ([KycAuthority::PAYMENT_PROVIDER, KycAuthority::GOVERNMENT_LICENCE] as $other) {
            $this->assertSame(
                0,
                $roster['per_authority'][$other]['current'],
                'an approved Store Syria verification must not read as a ' . $other . ' one'
            );
        }
    }

    public function test_the_authority_filter_is_an_allowlist_and_request_input_reaches_no_predicate(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->save();

        $unfiltered = KycRoster::forOperator();

        $this->assertSame(
            $unfiltered['per_authority'],
            KycRoster::forOperator(null, 'store_syria OR 1=1')['per_authority'],
            'an unrecognised authority is DROPPED, not used as a predicate'
        );

        $this->assertNull(KycRoster::forOperator(null, '../payment_provider')['authority']);

        $this->assertSame(
            [KycAuthority::PAYMENT_PROVIDER],
            array_keys(KycRoster::forOperator(null, KycAuthority::PAYMENT_PROVIDER)['per_authority']),
            'a recognised authority narrows the roster to itself'
        );

        $operator = $this->makePlatformAdmin();

        $withJunk = $this->actingAs($operator)
            ->get('/platform/verification?authority=nonsense&store_id=9999');

        $withJunk->assertStatus(200);
        $this->assertSame(
            $unfiltered['per_authority'],
            $withJunk->viewData('roster')['per_authority'],
            'a junk authority and a store_id in the query string change nothing on the rendered '
            . 'screen either. There is no store id parameter for the second to reach, deliberately.'
        );
    }

    // =============================================================================================
    // 4. authorization — operator-first, and the merchant whose own store is in the figures
    // =============================================================================================

    public function test_a_merchant_is_refused_even_though_their_own_store_is_in_the_figures(): void
    {
        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->save();

        $response = $this->actingAs($merchant->fresh())->get('/platform/verification');

        $response->assertStatus(403);
    }

    // =============================================================================================
    // 5. the screen itself, in both languages
    // =============================================================================================

    #[DataProvider('locales')]
    public function test_the_lapsed_record_is_on_the_screen_in_both_languages(string $locale): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 10:00'));

        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $record->status = KycVerification::APPROVED;
        $record->expires_on = '2026-06-15';
        $record->save();

        $operator = $this->makePlatformAdmin(['language' => $locale]);

        $html = $this->actingAs($operator)->get('/platform/verification')->getContent();

        $this->assertDirection($locale, $html);
        $this->assertNoRawTranslationKeys($html);

        $this->assertStringContainsString($store->name, $html, 'the lapsed store is not named');
        $this->assertStringContainsString('2026-06-15', $html, 'the expiry date is not shown');

        $expected = $locale === 'ar' ? 'لم تبقَ صالحة' : 'No longer valid';
        $this->assertStringContainsString(
            $expected,
            $html,
            'a record past its expiry must say so on the page, in the reader\'s language, whatever '
            . 'the stored status is'
        );

        /*
         * UPDATED 2026-12-06 WITH `D-29`, AND THE UPDATE IS THE POINT. This asserted the page said
         * a lapse costs NOTHING, which was true and is now false: the ruling is that a lapse pauses
         * WITHDRAWALS and nothing else. A test pinning a sentence that has stopped being true is
         * how a screen keeps telling an operator the opposite of what the product does, so the
         * assertion moved WITH the ruling — and it still names the two limits, because "withdrawals
         * are paused" without "the store keeps selling" is the misreading an operator would act on.
         */
        /*
         * Read the DECODED page for these two. The English sentence carries an apostrophe, and
         * Blade escapes it to `&#039;` — correctly, which is exactly why the needle must not depend
         * on the escaping: a test keyed on the raw bytes fails against a page that says the right
         * thing, and "fixing" it by trimming the needle to a fragment without the apostrophe would
         * stop asserting whose balance is paused.
         */
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $cost = $locale === 'ar' ? 'تُوقف عمليات السحب من رصيد ذلك المتجر' : 'withdrawals from that store\'s balance are paused';
        $this->assertStringContainsString(
            $cost,
            $text,
            'the page must say what a lapse COSTS. D-29 ruled it: withdrawals are paused until a '
            . 'current document is approved.'
        );

        $keepsSelling = $locale === 'ar' ? 'يستمر المتجر في البيع' : 'The store keeps selling';
        $this->assertStringContainsString(
            $keepsSelling,
            $text,
            'and it must say what a lapse does NOT cost. The ruling restricts withdrawals and '
            . 'nothing else, so a screen that named only the restriction would imply a suspension '
            . 'the product does not perform.'
        );
    }

    /** @return array<string, array{0: string}> */
    public static function locales(): array
    {
        return ['english' => ['en'], 'arabic' => ['ar']];
    }

    public function test_a_document_status_is_never_printed_raw_on_the_queue(): void
    {
        Storage::fake('kyc');
        $this->configureKycKinds(KycVerification::COMPANY, KycAuthority::STORE_SYRIA, ['commercial_register']);

        [$merchant, $store] = $this->kycMerchantWithStore();
        $record = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        KycDocumentStore::store($record, $this->kycPngUpload(), 'commercial_register', $merchant);
        KycReview::submit($record->fresh(), $merchant);

        $operator = $this->makePlatformAdmin(['language' => 'ar']);
        $html = $this->actingAs($operator)->get('/platform/verification')->getContent();

        $this->assertStringContainsString(
            'بانتظار المراجعة',
            $html,
            'the Arabic label for a document awaiting review is absent'
        );

        $this->assertStringNotContainsString(
            '>pending<',
            $html,
            'the machine status reached the page. An Arabic operator was reading English words out '
            . 'of the status column, which is the quietest kind of untranslated string because it '
            . 'looks like data rather than like a label.'
        );
    }

    // =============================================================================================
    // 6. the ratchet: the status vocabulary is complete, in both locales, from the CONSTANTS
    // =============================================================================================

    public function test_every_status_either_model_can_hold_has_a_label_in_both_locales(): void
    {
        $statuses = array_values(array_unique(array_merge(
            KycVerification::STATUSES,
            KycDocument::STATUSES
        )));

        $this->assertGreaterThanOrEqual(8, count($statuses), 'the premise: both vocabularies are read');

        foreach (['en', 'ar'] as $locale) {
            foreach ($statuses as $status) {
                $key = 'kyc.status.' . $status;

                $this->assertTrue(
                    Lang::has($key, $locale, false),
                    sprintf(
                        'no %s label for the status `%s`. KycRoster::statusLabel() falls back to the '
                        . 'MACHINE NAME, so this status would appear untranslated on the operator '
                        . 'screen. Asserted from the models\' own constants rather than from the '
                        . 'language file, so adding a status constant fails here.',
                        $locale,
                        $status
                    )
                );
            }
        }

        $this->assertSame(
            'unknown_status_value',
            KycRoster::statusLabel('unknown_status_value'),
            'the fallback is the machine name unchanged and NOT a humanised form: a humanised '
            . 'fallback is indistinguishable from a translation to an English reader, which is the '
            . 'trap resources/lang/en/kyc.php\'s own header records for document kinds'
        );
    }

    // =============================================================================================
    // 7. the lapsing list, and the document count
    // =============================================================================================

    public function test_the_notice_window_separates_what_lapses_soon_from_what_already_has(): void
    {
        config(['kyc.renewal_notice_days' => 30, 'kyc.expiry_grace_days' => 0]);

        [$merchant, $store] = $this->kycMerchantWithStore();

        $soon = $this->kycRecord($store, KycAuthority::STORE_SYRIA);
        $soon->status = KycVerification::APPROVED;
        $soon->expires_on = '2026-07-10';
        $soon->save();

        $gone = $this->kycRecord($store, KycAuthority::PAYMENT_PROVIDER);
        $gone->status = KycVerification::APPROVED;
        $gone->expires_on = '2026-06-15';
        $gone->save();

        $far = $this->kycRecord($store, KycAuthority::GOVERNMENT_LICENCE);
        $far->status = KycVerification::APPROVED;
        $far->expires_on = '2027-01-01';
        $far->save();

        $roster = KycRoster::forOperator(Carbon::parse('2026-07-01 10:00'));

        $this->assertSame(
            [(int) $soon->id],
            $roster['lapsing']->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'only the record inside the notice window lapses soon'
        );

        $this->assertSame(
            [(int) $gone->id],
            $roster['lapsed']->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'the one already past its expiry is lapsed, not lapsing'
        );

        $this->assertSame(
            1,
            $roster['per_authority'][KycAuthority::STORE_SYRIA]['current'],
            'a record inside the notice window is STILL VERIFIED. "Expiring soon" is a warning and '
            . 'not a withdrawal, and counting it as lapsed would tell the operator a merchant had '
            . 'stopped being verified a month early.'
        );
        $this->assertSame(
            0,
            $roster['per_authority'][KycAuthority::PAYMENT_PROVIDER]['current'],
            'the one past its expiry is not verified'
        );
        $this->assertSame(30, $roster['notice_days']);
    }
}
